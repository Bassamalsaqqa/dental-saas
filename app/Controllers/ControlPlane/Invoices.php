<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Libraries\PlatformPage;
use App\Libraries\PlatformFormResult;
use App\Services\PlatformInvoiceOverview;
use App\Services\PlatformInvoiceWriter;
use App\Models\ClinicModel;
use App\Models\ControlPlaneInvoiceModel;
use App\Models\ControlPlaneInvoicePaymentModel;
use App\Services\ControlPlaneAuditService;

class Invoices extends BaseController
{
    protected ControlPlaneInvoiceModel $invoiceModel;
    protected ControlPlaneInvoicePaymentModel $paymentModel;
    protected ClinicModel $clinicModel;
    protected ControlPlaneAuditService $auditService;
    private PlatformInvoiceWriter $writer;

    public function __construct()
    {
        $this->invoiceModel = new ControlPlaneInvoiceModel();
        $this->paymentModel = new ControlPlaneInvoicePaymentModel();
        $this->clinicModel = new ClinicModel();
        $this->auditService = new ControlPlaneAuditService();
        $this->writer = new PlatformInvoiceWriter($this->auditService, $this->invoiceModel, $this->paymentModel);
    }

    private function filterInput(): array
    {
        $query = $this->request->getGet();
        $filters = [];
        $billingError = null;
        $status = PlatformPage::option($query['status'] ?? '', ['draft','sent','paid','overdue','void','cancelled']);
        $clinicId = \App\Services\ControlPlaneSubscriptionService::positiveId($query['clinic_id'] ?? '');
        if ($status) $filters['status'] = $status;
        if ($clinicId) $filters['clinic_id'] = $clinicId;
        if (($query['status'] ?? '') !== '' && !$status || ($query['clinic_id'] ?? '') !== '' && !$clinicId) {
            $billingError = lang('Studio.platformCheckFilters');
        }
        foreach (['from','to'] as $field) {
            if (($query[$field] ?? '') === '') continue;
            $date = $this->strictDateOnly($query[$field]);
            if ($date) $filters[$field] = $date;
            else $billingError = lang('Studio.platformCheckFilters');
        }
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            $billingError = lang('Studio.platformCheckFilters');
        }
        return [$filters, $billingError];
    }

    public function index()
    {
        [$filters, $billingError] = $this->filterInput();
        $clinics = $this->clinicModel->select('id, name')->orderBy('name')->findAll();
        $invoices = $invoiceStats = [];
        if (!$billingError) {
            try {
                [$invoices, $invoiceStats] = PlatformInvoiceOverview::summarize(
                    $this->invoiceModel->getInvoicesWithClinic($filters), date('Y-m')
                );
            } catch (\Throwable $error) {
                log_message('error', 'PLATFORM_INVOICE_LIST_FAILED {type}', ['type'=>get_class($error)]);
                $billingError = lang('UI.billingDataUnavailable');
            }
        }

        $this->auditService->logEvent('invoice_index', ['route' => '/controlplane/invoices']);

        return $this->invoicePage('invoices', 'index', [
            'title' => lang('UI.cpInvoices'),
            'invoices' => $invoices,
            'clinics' => $clinics,
            'filters' => $filters,
            'invoiceStats' => $invoiceStats,
            'billingError' => $billingError,
            'invoiceKey' => $this->formKey(),
        ]);
    }

    public function create()
    {
        $clinics = $this->clinicModel->select('id, name')->orderBy('name')->findAll();
        $this->auditService->logEvent('invoice_create_view', ['route' => '/controlplane/invoices/create']);

        return $this->invoicePage('invoices/create', 'create', [
            'title' => lang('Studio.platformInvoiceCreate'),
            'selectedClinic' => \App\Services\ControlPlaneSubscriptionService::positiveId($this->request->getGet('clinic_id')),
            'clinics' => $clinics,
            'invoiceKey' => $this->formKey(),
        ]);
    }

    /** Bind the existing modal and page to different attempts, even in two open tabs. */
    private function formKey(): string
    {
        $forms = (array) session('platform_invoice_forms');
        $key = bin2hex(random_bytes(16));
        $forms[$key] = (int) session('user_id');
        session()->set('platform_invoice_forms', array_slice($forms, -32, null, true));
        return $key;
    }

    /** Responses belong to one operator, one submitted form and one redirect target. */
    private function result(string $route, array $feedback, array $filters = [], string $anchor = '')
    {
        $filters['result'] = PlatformFormResult::issue(session(), $route, $feedback);
        return redirect()->to(base_url(PlatformPage::path($route, $filters)) . $anchor);
    }

    private function invoicePage(string $route, string $view, array $data)
    {
        try {
            $feedback = PlatformFormResult::take(session(), $route, $this->request->getGet('result')) ?? [];
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            // A refresh or an old bookmark still opens the authorized record, without repeating confirmation.
            $feedback = ['problem'=>$view === 'view' ? 'ResultGone' : 'CheckList'];
        }

        $attempt = $feedback['attempt'] ?? null;
        if ($attempt && $attempt['review'] !== ($data['review'] ?? null)) {
            $attempt = null;
            $feedback['problem'] = 'Stale';
        }
        $receipt = $feedback['payment_id'] ?? null;
        if ($receipt && !in_array((int) $receipt, array_map('intval', array_column($data['payments'], 'id')), true)) {
            unset($feedback['result']);
            $feedback['problem'] = 'CheckHistory';
        }
        $feedback['error'] = isset($feedback['problem']) ? lang('Studio.platform'.$feedback['problem']) : null;
        return PlatformFormResult::render(session(), $feedback, fn() => $this->view('control_plane/invoices/'.$view, $data + [
            'attempt'=>$attempt,
            'platformOutcome'=>[
                'success'=>isset($feedback['result']) && !$receipt ? lang('Studio.platform'.$feedback['result']) : null,
                'token'=>$feedback['languageRetry'] ?? null,
            ],
            'receiptResult'=>isset($feedback['result']) && $receipt ? $feedback : null,
        ]));
    }

    public function store()
    {
        $post = $this->request->getPost();
        $forms = (array) session('platform_invoice_forms');
        $key = $post['invoice_form_key'] ?? null;
        if (!is_string($key) || ($forms[$key] ?? null) !== (int) session('user_id')) {
            return $this->result('invoices', ['problem'=>'CheckList']);
        }
        $result = $this->writer->issue($key, $post,
            $this->strictDateOnly($post['issue_date'] ?? null), $this->strictDateOnly($post['due_date'] ?? null));
        unset($forms[$key]);
        session()->set('platform_invoice_forms', $forms);
        if (isset($result['invoice_id'])) {
            return $this->result('invoices/' . $result['invoice_id'], ['result'=>'Created'], ['clinic_id'=>$result['clinic_id']]);
        }
        if (in_array($result['error'], ['CheckList', 'Unconfirmed'], true)) {
            return $this->result('invoices', ['problem'=>'CheckList']);
        }
        $draft = [];
        foreach (['source_modal','line_items_json','clinic_id','issue_date','due_date','tax_percentage',
            'currency','notes','private_notes'] as $key) {
            if (is_string($post[$key] ?? null) && strlen($post[$key]) <= 65535) $draft[$key] = $post[$key];
        }
        $modal = ($draft['source_modal'] ?? '') === 'studio_platform_invoice_create';
        return $this->result($modal ? 'invoices' : 'invoices/create', [
            'draft'=>$draft, 'errors'=>$result['fields'] ?? [], 'problem'=>isset($result['fields']) ? null : 'Failed',
        ], ['clinic_id'=>\App\Services\ControlPlaneSubscriptionService::positiveId($draft['clinic_id'] ?? null) ?: null]);
    }

    public function show(int $id)
    {
        [$filters] = $this->filterInput();
        $document = $this->invoiceModel->document($id);
        if (!$document) {
            if ($this->request->getGet('result') !== null) {
                return $this->result('invoices', ['problem'=>'InvoiceMissing'], $filters);
            }
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        [$invoice, $payments] = $document;
        $clinic = $this->clinicModel->find($invoice['clinic_id']);
        $review = PlatformInvoiceOverview::revision($invoice, $payments, (int) session('user_id'));
        return $this->invoicePage('invoices/'.$id, 'view', [
            'title' => lang('UI.cpInvoices') . ' · ' . $invoice['invoice_number'],
            'invoice' => $invoice, 'clinic' => $clinic, 'payments' => $payments, 'filters'=>$filters,
            'position'=>PlatformInvoiceOverview::position($invoice, $payments),
            'review'=>$review,
        ]);
    }

    /** Keep the published POST route. It closes the invoice only at a zero remaining balance. */
    public function markPaid(int $id)
    {
        $post = $this->request->getPost();
        $review = $post['invoice_review'] ?? null;
        $result = $this->writer->receive($id, $review, $post);
        [$filters] = $this->filterInput();
        $path = 'invoices/'.$id;
        if (isset($result['payment_id'])) {
            return $this->result($path, $result, $filters, '#platform-payment-'.$result['payment_id']);
        }
        if ($result['error'] === 'Stale' && !$this->invoiceModel->find($id)) {
            return $this->result('invoices', ['problem'=>'InvoiceMissing'], $filters);
        }
        if (in_array($result['error'], ['Over','Fields','Failed'], true) && is_string($review)) {
            $values = [];
            foreach (['payment_amount','payment_method','transaction_reference','payment_notes'] as $key) {
                if (is_string($post[$key] ?? null) && strlen($post[$key]) <= 65535) $values[$key] = $post[$key];
            }
            if ($result['error'] === 'Over') $result['fields']['payment-amount'] = lang('Studio.platformOver');
            $attempt = ['review'=>$review, 'values'=>$values] + $result;
            return $this->result($path, ['attempt'=>$attempt], $filters, '#payment-errors');
        }
        return $this->result($path, ['problem'=>$result['error']], $filters, '#invoice-payments');
    }

    public function email(int $id)
    {
        if (!$this->invoiceModel->find($id)) throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        $ok = $this->auditService->logEvent('invoice_email', [
            'route' => '/controlplane/invoices/' . $id . '/email', 'metadata' => ['invoice_id'=>$id],
        ]);
        [$filters] = $this->filterInput();
        return $this->result('invoices/'.$id, $ok ? ['result'=>'Logged'] : ['problem'=>'Failed'], $filters);
    }

    public function delete(int $id)
    {
        [$filters] = $this->filterInput();
        if ($this->request->getPost('delete_confirmation') !== 'DELETE') {
            return $this->result('invoices/'.$id, ['problem'=>'TypeDelete'], $filters);
        }
        $result = $this->writer->remove($id, $this->request->getPost('invoice_review'));
        return $this->result('invoices', isset($result['result']) ? ['result'=>'Deleted'] : ['problem'=>'CheckDeletion'], $filters);
    }
}
