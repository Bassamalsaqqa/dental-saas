<?php

namespace App\Services;

use App\Libraries\FormRetry;
use App\Libraries\PatientHistoryReturn;
use App\Libraries\StudioContext;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;

/** Temporary presentation fields only. Never transfer a settlement identity or post money. */
final class ReceiptDraft
{
    public const FIELDS = ['patient_id', 'amount_original', 'currency', 'exchange_rate', 'payment_method',
        'paid_date', 'transaction_date', 'service_type', 'description', 'service_details', 'notes',
        'examination_id', 'discount_amount', 'tax_percentage'];

    public function __construct(private BaseConnection $db)
    {
    }

    public function issue(int $clinic, object $request, object $session): array
    {
        $draft = FormRetry::fields($request, self::FIELDS);
        foreach (['amount_original', 'exchange_rate', 'discount_amount', 'tax_percentage'] as $field) {
            if (isset($draft[$field])) {
                $draft[$field] = str_replace('٫', '.', SettingsService::normalizeToLatinDigits((string) $draft[$field]));
            }
        }
        $invoice = $request->getPost('invoice_id');
        $patient = $draft['patient_id'] ?? '';
        if ($clinic < 1 || $clinic !== (int) $session->get('active_clinic_id')
            || $request->getPost('rendered_context') !== StudioContext::marker($session)
            || $request->getPost('transaction_type') !== 'payment'
            || !is_string($invoice) || (string) (int) $invoice !== $invoice || (int) $invoice < 1
            || (string) (int) $patient !== $patient || (int) $patient < 1
            || !($record = self::invoice($this->db, $clinic, $invoice, $patient))) {
            throw PageNotFoundException::forPageNotFound();
        }
        $base = (new FinanceBookedCurrency($this->db))->reportingUnit($clinic);
        $return = $request->getPost('return_to');
        if (!$base || $base !== $request->getPost('base_currency') || !is_string($return) || strlen($return) > 2048
            || strlen(json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 32768) {
            throw PageNotFoundException::forPageNotFound();
        }
        // Only the standalone return consumes the retry. Invoice reads never extend its life.
        $token = FormRetry::issue($session, 'finance/create', [
            'draft' => $draft + ['transaction_type' => 'payment', 'source_modal' => 'finance_create'],
            'base' => $base, 'return_to' => $return, 'receipt_return' => true,
            'invoice' => (int) $invoice, 'invoice_version' => FinanceSettlementRequestService::parentVersion($record),
        ]);
        $response = ['token' => $token, 'csrf_token' => csrf_hash()];
        if (PatientHistoryReturn::isDestination((int) $patient, $return)) {
            $response['return_to'] = $return;
        }
        return $response;
    }

    private static function invoice(BaseConnection $db, int $clinic, string $invoice, string $patient): ?array
    {
        return $db->table('finances')->where(['clinic_id' => $clinic, 'id' => $invoice,
            'patient_id' => $patient, 'transaction_type' => 'invoice'])->get(1)->getRowArray();
    }

    public static function validReturn(BaseConnection $db, int $clinic, array $retry): bool
    {
        if (empty($retry['invoice']) || empty($retry['draft']['patient_id']) || empty($retry['invoice_version'])) {
            return false;
        }
        $record = self::invoice($db, $clinic, (string) $retry['invoice'], $retry['draft']['patient_id']);
        return $record && $retry['invoice_version'] === FinanceSettlementRequestService::parentVersion($record);
    }

    public static function take(object $session, array $finance, mixed $token): array
    {
        if (($finance['transaction_type'] ?? '') !== 'invoice'
            || (int) $finance['clinic_id'] !== (int) $session->get('active_clinic_id')
            || !is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
            throw PageNotFoundException::forPageNotFound();
        }
        $key = ReceiptDraftRetry::key($session, $token);
        $entry = $session->getTempdata($key);
        $expired = ['expired' => true, 'back' => site_url('finance/create?transaction_type=payment')];
        if (!$entry || $entry['until'] <= time()) {
            return $expired;
        }
        if ($entry['path'] !== 'finance/create' || empty($entry['receipt_return'])
            || ($entry['invoice'] ?? null) !== (int) $finance['id']) {
            throw PageNotFoundException::forPageNotFound();
        }
        $draft = $entry['draft'];
        if (empty($draft['patient_id']) || (int) $draft['patient_id'] !== (int) $finance['patient_id']
            || $entry['invoice_version'] !== FinanceSettlementRequestService::parentVersion($finance)) {
            $session->removeTempdata($key);
            return $expired;
        }
        return ['base' => $entry['base'], 'invoice_version' => $entry['invoice_version'],
            'back' => site_url('finance/create?receipt_return=1&retry=' . $token),
            'draft' => array_intersect_key($draft, array_flip([
                'amount_original', 'currency', 'exchange_rate', 'payment_method', 'paid_date', 'notes',
            ]))];
    }
}

/** Use the same actor, membership and impersonation scope as FormRetry::take. */
final class ReceiptDraftRetry extends FormRetry
{
    public static function key(object $session, string $token): string
    {
        return parent::prefix($session) . $token;
    }
}
