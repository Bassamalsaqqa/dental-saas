<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Models\ControlPlaneInvoiceModel;
use App\Models\ControlPlaneInvoicePaymentModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/** Platform billing only. Every outcome belongs to the same invoice, payment rows and audit transaction. */
class PlatformInvoiceWriter
{
    private BaseConnection $db;
    private ControlPlaneInvoiceModel $invoices;
    private ControlPlaneInvoicePaymentModel $payments;

    public function __construct(
        private readonly ControlPlaneAuditService $audit,
        ?ControlPlaneInvoiceModel $invoices = null,
        ?ControlPlaneInvoicePaymentModel $payments = null,
    ) {
        $this->db = Database::connect();
        $this->invoices = $invoices ?? new ControlPlaneInvoiceModel($this->db);
        $this->payments = $payments ?? new ControlPlaneInvoicePaymentModel($this->db);
    }

    /** Hold the numbering lock until commit. This also serializes retries of a form across requests. */
    public function issue(string $key, array $post, ?string $issue, ?string $due): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) return ['error'=>'CheckList'];
        $input = PlatformInvoiceInput::invoice($post, $issue, $due);
        if ($input['errors']) return ['error'=>'Fields', 'fields'=>$input['errors']];
        $values = $input['values'];
        $totals = $this->invoices->calculateTotals($values['items'], $values['tax_percentage']);
        $items = json_encode($values['items'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (!$totals || strlen($items) > 65535) {
            return ['error'=>'Fields', 'fields'=>['invoice-lines'=>lang('Studio.platformLineCheck')]];
        }
        unset($values['items']);
        $values += $totals + ['items_json'=>$items];
        $db = $this->db;
        if ($db->transDepth !== 0 || $db->DBDriver !== 'MySQLi') return ['error'=>'Failed'];
        $lock = 'denta.invoice.' . substr(hash('sha256', $db->getDatabase()), 0, 32);
        $acquired = false;
        try {
            $acquired = (int) $db->query('SELECT GET_LOCK(?, 5) AS acquired', [$lock])->getRowArray()['acquired'] === 1;
            if (!$acquired) return ['error'=>'Failed'];
            return $this->write(null, $values['clinic_id'], function (int $actor) use ($key, $values): array {
                $identity = hash('sha256', $key);
                $used = $this->db->table('control_plane_audits')->where('event_type', 'invoice_create')
                    ->where('actor_user_id', $actor)->like('metadata_json', $identity)->countAllResults();
                if ($used) return ['error'=>'CheckList'];

                $invoiceId = (int) $this->invoices->insert($values + [
                    'invoice_number'=>$this->invoices->generateInvoiceNumber(), 'status'=>'sent', 'created_by'=>$actor,
                ]);
                if ($invoiceId < 1 || $this->db->affectedRows() !== 1) throw new \RuntimeException('Invoice insert');
                $this->record('invoice_create', '', $actor, [
                    'invoice_id'=>$invoiceId, 'clinic_id'=>$values['clinic_id'], 'request'=>$identity,
                ]);
                return ['result'=>'Created', 'invoice_id'=>$invoiceId, 'clinic_id'=>$values['clinic_id']];
            });
        } catch (\Throwable) {
            $db->close();
            return ['error'=>'Failed'];
        } finally {
            if ($acquired) {
                try {
                    if ((int) $db->query('SELECT RELEASE_LOCK(?) AS released', [$lock])->getRowArray()['released'] !== 1) {
                        $db->close();
                    }
                } catch (\Throwable) {
                    $db->close();
                }
            }
        }
    }

    public function receive(int $id, mixed $review, array $post): array
    {
        $input = PlatformInvoiceInput::payment($post);
        if ($input['errors']) return ['error'=>'Fields', 'fields'=>$input['errors']];
        $values = $input['values'];
        $key = $post['payment_request'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key) || !is_string($review)) return ['error'=>'Stale'];
        $request = hash('sha256', $key);
        return $this->write($id, null, function (int $actor, array $invoice, array $payments) use ($id, $review, $request, $values): array {
            // Equal terms in a second tab may be a different payment. Match only this submission.
            $prior = $this->priorReceipt($actor, $id, $review, $request, $values, $payments);
            if ($prior) return $prior;
            if (!hash_equals(PlatformInvoiceOverview::revision($invoice, $payments, $actor), $review)) return ['error'=>'Stale'];
            $position = PlatformInvoiceOverview::position($invoice, $payments);
            if (!$position['payable']) return ['error'=>'Stale'];
            $cents = PlatformInvoiceOverview::cents($values['amount']);
            if ($cents > $position['due']) return ['error'=>'Over'];

            $remaining = $position['due'] - $cents;
            $now = date('Y-m-d H:i:s');
            $payment = $values + [
                'invoice_id'=>$id, 'status'=>'completed', 'paid_at'=>$now, 'created_by'=>$actor,
            ];
            $paymentId = (int) $this->payments->insert($payment);
            if ($paymentId < 1 || $this->db->affectedRows() !== 1) throw new \RuntimeException('Payment insert');
            // A partial payment keeps the existing open/overdue status. Only the final receipt closes it.
            if (!$remaining && (!$this->invoices->update($id, ['status'=>'paid', 'paid_at'=>$now])
                || $this->db->affectedRows() !== 1)) throw new \RuntimeException('Invoice update');

            $this->record($remaining ? 'invoice_payment' : 'invoice_paid', "/$id/mark-paid", $actor, [
                'invoice_id'=>$id, 'clinic_id'=>(int) $invoice['clinic_id'], 'payment_id'=>$paymentId,
                'amount'=>$values['amount'], 'currency'=>$position['unit'], 'remaining_cents'=>$remaining,
                'review'=>$review, 'request'=>$request,
            ]);
            return ['result'=>$remaining ? 'PartRecorded' : 'Paid', 'payment_id'=>$paymentId];
        });
    }

    public function remove(int $id, mixed $review): array
    {
        return $this->write($id, null, function (int $actor, array $invoice, array $payments) use ($id, $review): array {
            if (!is_string($review) || !hash_equals(PlatformInvoiceOverview::revision($invoice, $payments, $actor), $review)
                || !PlatformInvoiceOverview::position($invoice, $payments)['deletable']) return ['error'=>'Stale'];
            if (!$this->invoices->delete($id) || $this->db->affectedRows() !== 1) throw new \RuntimeException('Invoice delete');
            $this->record('invoice_delete', "/$id/delete", $actor, [
                'invoice_id'=>$id, 'clinic_id'=>(int) $invoice['clinic_id'], 'status'=>$invoice['status'],
                'invoice_number'=>$invoice['invoice_number'],
            ]);
            return ['result'=>'Deleted'];
        });
    }

    private function lock(int $id): array
    {
        $invoice = $this->db->query('SELECT * FROM control_plane_invoices WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        if (!$invoice) return [null, []];
        $payments = $this->db->query(
            'SELECT * FROM control_plane_invoice_payments WHERE invoice_id = ? ORDER BY id FOR UPDATE', [$id]
        )->getResultArray();
        return [$invoice, $payments];
    }

    /** A stale view never writes. Only a surviving, matching audit and receipt can confirm the earlier result. */
    private function priorReceipt(int $actor, int $id, string $review, string $request, array $values, array $payments): ?array
    {
        $events = $this->db->table('control_plane_audits')->select('metadata_json')
            ->where('actor_user_id', $actor)->where('route', "/controlplane/invoices/$id/mark-paid")
            ->whereIn('event_type', ['invoice_payment','invoice_paid'])
            ->like('metadata_json', $request)->get()->getResultArray();
        if (!$events) return null;
        if (count($events) !== 1) return ['error'=>'Stale'];
        $rows = array_column($payments, null, 'id');
        foreach ($events as $event) {
            $data = json_decode($event['metadata_json'] ?? '', true);
            if (!is_array($data) || ($data['request'] ?? null) !== $request || ($data['review'] ?? null) !== $review || ($data['invoice_id'] ?? null) !== $id
                || !is_int($data['payment_id'] ?? null)) continue;
            $payment = $rows[$data['payment_id'] ?? ''] ?? null;
            if (!$payment || (int) $payment['created_by'] !== $actor || $payment['status'] !== 'completed'
                || ($data['amount'] ?? null) !== $values['amount']) break;
            foreach ($values as $key=>$value) {
                if ($payment[$key] !== $value) return ['error'=>'Stale'];
            }
            return ['result'=>'AlreadyRecorded', 'payment_id'=>(int) $payment['id']];
        }
        return ['error'=>'Stale'];
    }

    private function record(string $event, string $suffix, int $actor, array $metadata): void
    {
        $ok = $this->audit->logEvent($event, [
            'actor_user_id'=>$actor, 'route'=>'/controlplane/invoices' . $suffix,
            'method'=>'POST', 'metadata'=>$metadata,
        ], true);
        if (!$ok) throw new \RuntimeException('Invoice audit');
    }

    private function allowed(int $actor): bool
    {
        return ApiRuntimeContext::getUserId() === null && ApiRuntimeContext::getClinicId() === null
            && $actor > 0 && session('global_mode') === true && session('active_clinic_id') === null
            && session('impersonated_clinic_id') === null && (session('is_impersonating') ?? false) === false
            && session('active_clinic_membership_id') === null && session('active_clinic_role_id') === null
            && (new PermissionService($this->db))->isSuperAdmin($actor);
    }

    private function write(?int $id, ?int $clinic, callable $action): array
    {
        $db = $this->db;
        $owned = $committing = false;
        try {
            $actor = ControlPlaneSubscriptionService::positiveId(session('user_id'));
            if (!$actor || $db->transDepth !== 0 || !$db->transStatus()
                || $this->invoices->db !== $db || $this->payments->db !== $db
                || $this->audit->getAuditModel()->db !== $db) return ['error'=>'Failed'];

            // Read only the mutex identity before beginning the transaction. Recheck it on the locked row.
            if ($id !== null) {
                $target = $db->table('control_plane_invoices')->select('clinic_id')->where('id', $id)->get()->getRowArray();
                $clinic = ControlPlaneSubscriptionService::positiveId($target['clinic_id'] ?? null);
                if (!$clinic) return ['error'=>'Stale'];
            }
            if (!$db->transBegin()) return ['error'=>'Failed'];
            $owned = true;
            $exists = $db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic])->getRowArray();
            [$invoice, $payments] = $id === null ? [null, []] : $this->lock($id);
            if (!$exists || ($id !== null && (int) ($invoice['clinic_id'] ?? 0) !== $clinic)) {
                $result = $id === null
                    ? ['error'=>'Fields', 'fields'=>['clinic_id'=>lang('Studio.platformClinicCheck')]]
                    : ['error'=>'Stale'];
            } else {
                SchedulingAuthorityLocks::acquire($db, $clinic, [$actor], platform: true);
                if (!$this->allowed($actor)) throw new \RuntimeException('Invoice authority');
                $result = $action($actor, $invoice, $payments);
            }
            if (isset($result['error']) || ($result['result'] ?? '') === 'AlreadyRecorded') {
                if (!$db->transRollback()) throw new \RuntimeException('Invoice rollback');
                return $result;
            }
            if ($db->transDepth !== 1 || !$db->transStatus()) throw new \RuntimeException('Invoice transaction');
            $committing = true;
            if (!$this->commit()) throw new \RuntimeException('Invoice commit');
            return $result;
        } catch (\Throwable $error) {
            if ($owned && $db->transDepth > 0) {
                try {
                    if (!$db->transRollback() || $db->transDepth !== 0) $db->close();
                } catch (\Throwable) {
                    $db->close();
                }
            }
            log_message('error', $committing ? 'PLATFORM_INVOICE_UNCONFIRMED' : 'PLATFORM_INVOICE_FAILED');
            return ['error'=>$committing ? 'Unconfirmed' : 'Failed'];
        }
    }

    protected function commit(): bool
    {
        return $this->db->transCommit();
    }
}
