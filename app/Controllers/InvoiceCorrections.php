<?php

namespace App\Controllers;

use App\Libraries\FormRetry;
use App\Services\InvoiceCorrectionService;
use App\Services\PermissionService;
use CodeIgniter\Exceptions\PageNotFoundException;

/** Stateful tenant web entrypoints; monetary policy and authorization remain service-owned. */
class InvoiceCorrections extends BaseController
{
    private ?PermissionService $permissions = null;

    private function permissions(): PermissionService
    {
        return $this->permissions ??= new PermissionService();
    }

    private function canWrite(int $actor): bool
    {
        $permissions = $this->permissions();
        return $permissions->hasPermission($actor, 'finance', 'edit')
            && $permissions->hasPermission($actor, 'finance', 'create');
    }

    private function context(bool $write = false, bool $approval = false): array
    {
        $config = config('InvoiceCorrections');
        if (!$config->enabled || $config->documentMode !== 'operational') {
            throw PageNotFoundException::forPageNotFound();
        }
        $permission = $this->permissions();
        $clinicId = (int) ($permission->resolveCurrentClinicId() ?? 0);
        $actor = (int) $this->ionAuth->getUserId();
        if ($clinicId < 1 || $actor < 1 || !$permission->allowsClinicWork($actor, $clinicId)
            || !$permission->hasPermission($actor, 'finance', 'view')
            || ($write && !$this->canWrite($actor))
            || ($approval && !$permission->hasPermission($actor, 'finance', 'approve_corrections'))) {
            throw PageNotFoundException::forPageNotFound();
        }
        $this->response->setHeader('Cache-Control', 'private, no-store, max-age=0');
        return [$clinicId, $actor];
    }

    /** Conceal foreign or missing web records before rendering financial state. */
    private function assertInvoiceVisible(int $clinicId, int $invoiceId): void
    {
        try { (new InvoiceCorrectionService())->assertInvoiceAvailable($clinicId, $invoiceId); }
        catch (\DomainException $error) { throw PageNotFoundException::forPageNotFound(); }
    }

    private function visibleDocument(int $clinicId, int $correctionId): array
    {
        try { return (new InvoiceCorrectionService())->getDocument($clinicId, $correctionId); }
        catch (\DomainException) { throw PageNotFoundException::forPageNotFound(); }
    }

    private function payload(array $keys): array
    {
        $payload = [];
        foreach ($keys as $key) {
            $value = $this->request->getPost($key);
            if ($value !== null && !is_string($value)) {
                throw new \InvalidArgumentException('Invalid scalar input.');
            }
            if ($value !== null && in_array($key, ['new_total', 'amount_original'], true)) {
                $value = str_replace('٫', '.', \App\Services\SettingsService::normalizeToLatinDigits(trim($value)));
            }
            $payload[$key] = $value ?? '';
        }
        return $payload;
    }

    private function mutationFailure(\Throwable $error, int $invoiceId, ?int $document = null, ?int $applicationId = null)
    {
        // Never expose SQL, financial snapshots or arbitrary exception HTML to users.
        log_message('error', 'Invoice correction rejected: {class}', ['class' => get_class($error)]);
        if ($document) {
            $path = "finance/corrections/$document";
            $draft = FormRetry::fields($this->request, $applicationId ? ['reason'] : ['amount_original', 'target_finance_id']);
            foreach ($draft as $field => $value) {
                $draft[$field] = mb_substr((string)$value, 0, $field === 'reason' ? 2000 : 20);
            }
            $token = FormRetry::issue(session(), $path, ['application'=>$applicationId, 'draft'=>$draft]);
            return redirect()->to(site_url("$path?retry=$token"));
        }
        // Keep transfer reasons out of the separate price correction form.
        if ($this->request->getPost('destination_patient') !== null || $this->request->getPost('transfer_intent') === '1') {
            $path = "finance/$invoiceId/corrections";
            $reason = $this->request->getPost('reason');
            $token = FormRetry::issue(session(), $path, [
                'reason'=>is_string($reason) ? mb_substr($reason, 0, 2000) : '',
                'destination_patient'=>\App\Services\ClinicSchedulingSettings::positiveInt($this->request->getPost('destination_patient'), PHP_INT_MAX),
            ]);
            return redirect()->to(site_url("$path?retry=$token"));
        }
        return redirect()->to(site_url('finance/' . $invoiceId . '/corrections'))
            ->withInput()->with('correction_error', lang($error instanceof \UnderflowException
                ? 'InvoiceCorrections.discountTooLarge' : 'InvoiceCorrections.rejected'));
    }

    private function displayPrices(int $clinic, int $invoice, array $prices): array
    {
        if (!$prices) return [];
        $sources = (new \App\Services\MoneyTrailService())->invoiceLines($clinic, $invoice);
        return \App\Services\InvoiceLinePrices::forDisplay($prices, $sources);
    }

    public function index(int $invoiceId)
    {
        [$clinicId, $actor] = $this->context();
        $this->assertInvoiceVisible($clinicId, $invoiceId);
        $service = new InvoiceCorrectionService();
        $position = $service->position($clinicId, $invoiceId);
        $bookedUnit = (new \App\Services\FinanceBookedCurrency(db_connect()))->documentUnit($clinicId, $invoiceId);
        $write = $this->canWrite($actor);
        $options = $write ? $service->replacementOptions($clinicId, $position) : [];
        $transferDraft = $write ? FormRetry::take(session(), "finance/$invoiceId/corrections", $this->request->getGet('retry')) : null;
        $transfer = $write ? $service->transferForm($position, $actor, $transferDraft['destination_patient'] ?? null) : [];
        return $this->view('finance/corrections/index', $options + [
            'sourceReview' => (new \App\Services\MoneyTrailService())->correctionReview($position['original']),
            'requestedCharge' => $this->request->getGet('charge'),
            'priceLines' => $write ? $this->displayPrices($clinicId, $invoiceId, $service->priceLines($position, $bookedUnit)) : [],
            'languageRetry' => $transferDraft['languageRetry'] ?? null,
            'transferDraft' => $transferDraft,
            'transferAmount' => $transfer['amount'] ?? null,
            'transferDestination' => $transfer['destination'] ?? null,
            'sources' => $write ? (new \App\Services\MoneyTrailService())->correctionSources(
                $position['original'], $this->permissions()->hasPermission($actor, 'treatments', 'view'),
                $this->permissions()->hasPermission($actor, 'examinations', 'view')
            ) : [],
            'title' => lang('InvoiceCorrections.title'),
            'invoice' => $position['original'], 'position' => $position,
            'bookedUnit' => $bookedUnit,
            'canPrice' => InvoiceCorrectionService::canPriceInBookedUnit($position['original'], $bookedUnit),
            'corrections' => $position['corrections'],
            'idempotencyKey' => bin2hex(random_bytes(24)),
            'mayChangePrice' => $write && $service->mayChangePrice($position['original'], $actor),
            'canWrite' => $write,
        ]);
    }

    public function preview(int $invoiceId)
    {
        [$clinicId, $actor] = $this->context(true);
        try {
            $payload = $this->payload(['destination_patient', 'price_line', 'amount_original', 'reason', 'idempotency_key']);
            if ($this->request->getPost('transfer_intent') === '1' && $payload['destination_patient'] === '') {
                throw new \InvalidArgumentException('Missing transfer destination.');
            }
            if ($this->request->getPost('new_total') !== null) {
                $payload += $this->payload(['new_total','reviewed_total']);
            }
            if (!\App\Services\FinanceWebMoney::valid($payload['new_total'] ?? $payload['amount_original'])) {
                throw new \InvalidArgumentException('Invalid price precision.');
            }
            $preview = (new InvoiceCorrectionService())->preview($clinicId, $invoiceId, $actor, $payload);
            if ($payload['price_line'] === 'invoice') $payload['price_line'] = '';
            $payload['amount_original'] = $preview['amount_original'];
            $payload['increase'] = $preview['increase'];
            return $this->previewPage($preview, $payload, $actor);
        } catch (\Throwable $error) {
            return $this->mutationFailure($error, $invoiceId);
        }
    }

    private function previewPage(array $preview, array $payload, int $actor)
    {
        if (!empty($preview['line_price'])) {
            $invoice = $preview['invoice'];
            [$preview['line_price']] = $this->displayPrices((int)$invoice['clinic_id'], (int)$invoice['id'], [$preview['line_price']]);
        }
        if (!$this->permissions()->maySeeTeamEarnings($actor)) {
            unset($preview['provider_impact']);
        }
        return $this->view('finance/corrections/preview', [
            'title' => lang('InvoiceCorrections.preview'), 'preview' => $preview, 'payload' => $payload,
            'canApprove' => $this->permissions()->hasPermission($actor, 'finance', 'approve_corrections'),
        ]);
    }

    public function approve(int $invoiceId)
    {
        [$clinicId, $actor] = $this->context(true, true);
        try {
            $payload = $this->payload(['destination_patient', 'price_line', 'increase', 'amount_original', 'reason', 'idempotency_key', 'source_hash']);
            if ($this->request->getPost('confirm') !== '1') {
                throw new \InvalidArgumentException('Explicit approval confirmation required.');
            }
            $service = new InvoiceCorrectionService();
            $approval = $service->approve($clinicId, $invoiceId, $actor, $payload);
            $preview = $service->preview($clinicId, $invoiceId, $actor, $payload);
            $payload['approval_id'] = (string) $approval['approval_id'];
            $payload['source_hash'] = (string) $approval['source_hash'];
            // A state change between approval and preview cannot be represented as an approved preview.
            if (!hash_equals($payload['source_hash'], (string) $preview['source_hash'])) {
                throw new \RuntimeException('Approval is stale.');
            }
            $payload['amount_original'] = $preview['amount_original'];
            $payload['increase'] = $preview['increase'];
            return $this->previewPage($preview, $payload, $actor);
        } catch (\Throwable $error) {
            return $this->mutationFailure($error, $invoiceId);
        }
    }

    public function issue(int $invoiceId)
    {
        [$clinicId, $actor] = $this->context(true);
        try {
            $payload = $this->payload(['destination_patient', 'price_line', 'increase', 'amount_original', 'reason', 'idempotency_key', 'source_hash', 'approval_id']);
            if ($this->request->getPost('confirm') !== '1') {
                throw new \InvalidArgumentException('Explicit issuance confirmation required.');
            }
            $result = (new InvoiceCorrectionService())->issue($clinicId, $invoiceId, $actor, $payload);
            if (!empty($result['replacement_finance_id'])) {
                return redirect()->to(site_url('finance/' . (int)$result['replacement_finance_id']))
                    ->with('success', lang('InvoiceCorrections.moved'));
            }
            if (!empty($result['review_required'])) {
                return redirect()->to(site_url('finance/'.$invoiceId))->with('success', lang('InvoiceCorrections.issued'));
            }
            return redirect()->to(site_url('finance/corrections/' . (int) $result['id']))
                ->with('correction_success', lang('InvoiceCorrections.issued'));
        } catch (\Throwable $error) {
            return $this->mutationFailure($error, $invoiceId);
        }
    }

    public function show(int $correctionId)
    {
        [$clinicId, $actor] = $this->context();
        $document = $this->visibleDocument($clinicId, $correctionId);
        $write = $this->canWrite($actor);
        $service = new InvoiceCorrectionService();
        $controls = $service->creditControls($clinicId, $document, $write);
        if (!empty($document['snapshot']['line_price'])) {
            [$document['snapshot']['line_price']] = $this->displayPrices($clinicId,
                (int)$document['correction']['finance_id'], [$document['snapshot']['line_price']]);
        }
        $retry = $write ? FormRetry::take(session(), "finance/corrections/$correctionId", $this->request->getGet('retry')) : null;
        return $this->view('finance/corrections/document', $controls + [
            'retry' => $retry,
            'languageRetry' => $retry['languageRetry'] ?? null,
            'title' => lang('InvoiceCorrections.document'), 'document' => $document,
            'idempotencyKey' => bin2hex(random_bytes(24)),
            'canWrite' => $write,
        ]);
    }

    public function allocate(int $correctionId)
    {
        [$clinicId, $actor] = $this->context(true);
        $service = new InvoiceCorrectionService();
        try { $invoiceId = $service->documentInvoiceId($clinicId, $correctionId); }
        catch (\DomainException) { throw PageNotFoundException::forPageNotFound(); }
        $this->assertInvoiceVisible($clinicId, $invoiceId);
        try {
            $payload = $this->payload(['target_finance_id', 'amount_original', 'idempotency_key', 'source_hash']);
            if ($this->request->getPost('confirm') !== '1') {
                throw new \InvalidArgumentException('Explicit allocation confirmation required.');
            }
            $service->allocate($clinicId, $correctionId, $actor, $payload);
            FormRetry::discard(session(), "finance/corrections/$correctionId");
            return redirect()->to(site_url('finance/corrections/' . $correctionId))
                ->with('correction_success', lang('InvoiceCorrections.allocated'));
        } catch (\Throwable $error) {
            return $this->mutationFailure($error, $invoiceId, $correctionId);
        }
    }

    public function linkReplacement(int $invoiceId)
    {
        [$clinicId, $actor] = $this->context(true);
        $correctionId = null;
        try {
            $service = new InvoiceCorrectionService();
            $resume = $this->request->getPost('resume_credit');
            if (is_string($resume) && ctype_digit($resume) && $service->documentInvoiceId($clinicId, (int)$resume) === $invoiceId) {
                $correctionId = (int)$resume;
            }
            $payload = $this->payload(['target_finance_id']);
            if (!ctype_digit($payload['target_finance_id']) || $this->request->getPost('confirm') !== '1') {
                throw new \InvalidArgumentException('Explicit valid replacement required.');
            }
            $back = $correctionId ? "finance/corrections/$correctionId" : "finance/$invoiceId/corrections";
            $service->linkReplacement($clinicId, $invoiceId, (int) $payload['target_finance_id'], $actor, true);
            if ($correctionId) FormRetry::discard(session(), $back);
            return redirect()->to(site_url($back))
                ->with('correction_success', lang('InvoiceCorrections.linked'));
        } catch (\Throwable $error) {
            return $this->mutationFailure($error, $invoiceId, $correctionId);
        }
    }
    public function returnApplication(int $correctionId, int $applicationId)
    {
        [$clinicId, $actor] = $this->context(true);
        $service = new InvoiceCorrectionService();
        $document = $this->visibleDocument($clinicId, $correctionId);
        try {
            $matches = array_filter($document['applications'], static fn(array $row): bool => (int) $row['id'] === $applicationId);
            if (count($matches) !== 1 || $this->request->getPost('confirm') !== '1') { throw new \InvalidArgumentException('Explicit linked application return required.'); }
            $payload = $this->payload(['reason', 'idempotency_key']);
            $service->reverseApplication($clinicId, $applicationId, $actor, $payload);
            FormRetry::discard(session(), "finance/corrections/$correctionId");
            return redirect()->to(site_url('finance/corrections/' . $correctionId))->with('correction_success', lang('InvoiceCorrections.returned'));
        } catch (\Throwable $error) { return $this->mutationFailure($error, (int) $document['correction']['finance_id'], $correctionId, $applicationId); }
    }

}
