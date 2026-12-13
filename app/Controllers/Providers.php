<?php

namespace App\Controllers;

use App\Models\ProviderPayoutModel;
use App\Models\SupplierModel;

class Providers extends BaseController
{
    protected SupplierModel $supplierModel;
    protected ProviderPayoutModel $providerPayoutModel;

    public function __construct()
    {
        $this->supplierModel = new SupplierModel();
        $this->providerPayoutModel = new ProviderPayoutModel();
    }

    private function checkAccess(): bool
    {
        return has_permission('inventory', 'view') || has_permission('finance', 'view');
    }

    public function index(): string
    {
        if (! $this->checkAccess()) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        return $this->view('providers/index', [
            'title' => lang('Provider.moduleTitle'),
            'pageTitle' => lang('Provider.pageTitle'),
        ]);
    }

    public function getData(): \CodeIgniter\HTTP\Response
    {
        $canViewInventory = has_permission('inventory', 'view');
        $canViewFinance = has_permission('finance', 'view');
        if (!$canViewInventory && !$canViewFinance) {
            return $this->response->setStatusCode(403)->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
            ]);
        }

        try {
            $clinicId = (int) session()->get('active_clinic_id');
            if ($clinicId <= 0) {
                return $this->response->setStatusCode(422)->setJSON([
                    'draw' => (int) $this->request->getPost('draw'),
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => [],
                ]);
            }

            $draw = (int) $this->request->getPost('draw');
            $start = (int) $this->request->getPost('start');
            $length = (int) ($this->request->getPost('length') ?? 100);
            $searchParam = $this->request->getPost('search');
            $search = is_array($searchParam) ? trim((string) ($searchParam['value'] ?? '')) : '';
            $typeFilter = trim((string) $this->request->getPost('type'));

            $length = max(1, min($length, 200));

            // Scope both totals and details before loading any directory records.
            $suppliers = $canViewInventory && $typeFilter !== 'clinical_provider';
            $providers = $canViewFinance && $typeFilter !== 'supplier';
            $supplierRows = $suppliers ? $this->supplierModel->getDirectoryDataByClinic($clinicId, $search, $canViewFinance) : [];
            $providerRows = $providers ? $this->providerPayoutModel->getDirectoryProvidersByClinic($clinicId) : [];
            $supplierTotal = $suppliers && $search !== ''
                ? $this->supplierModel->where('clinic_id', $clinicId)->countAllResults()
                : count($supplierRows);
            $total = $supplierTotal + count($providerRows);
            if ($search !== '') {
                $providerRows = array_filter($providerRows, static fn(array $row): bool =>
                    ProviderPayoutModel::matchesDirectorySearch($row, $search));
            }

            $merged = in_array($typeFilter, ['', 'supplier', 'clinical_provider'], true)
                ? $this->buildDirectoryRows($supplierRows, $providerRows) : [];
            usort($merged, fn($a, $b) => strcasecmp($a['name'], $b['name']));

            $recordsFiltered = count($merged);
            $pageData = array_slice($merged, $start, $length);

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $total,
                'recordsFiltered' => $recordsFiltered,
                'data' => $pageData,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Providers::getData error: ' . $e->getMessage());

            return $this->response->setJSON([
                'draw' => (int) $this->request->getPost('draw'),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
            ]);
        }
    }

    private function buildDirectoryRows(array $supplierRows, array $providerRows): array
    {
        $merged = [];

        foreach ($supplierRows as $s) {
            $contact = $this->bestContact($s['whatsapp'] ?? '', $s['phone'] ?? '', $s['email'] ?? '');
            $itemCount = (int) ($s['item_count'] ?? 0);
            $billCount = (int) ($s['bill_count'] ?? 0);
            $openBalance = isset($s['open_balance']) ? (float) $s['open_balance'] : null;

            $merged[] = [
                'id' => (int) $s['id'],
                'type' => 'supplier',
                'type_label' => lang('Provider.typeSupplier'),
                'name' => (string) ($s['name'] ?? ''),
                'contact' => $contact,
                'activity_count' => $itemCount + $billCount,
                'activity_label' => array_key_exists('bill_count', $s)
                    ? lang('Provider.supplierActivity', ['items' => $itemCount, 'bills' => $billCount])
                    : lang('Provider.itemActivity', ['items' => $itemCount]),
                'outstanding' => $openBalance,
                'outstanding_label' => !array_key_exists('open_balance', $s) ? '—'
                    : ($openBalance === null ? lang('Finance.historicalBalanceUnavailable') : number_format($openBalance, 2)),
                'status' => (int) ($s['is_active'] ?? 1) === 1 ? 'active' : 'inactive',
                'status_label' => (int) ($s['is_active'] ?? 1) === 1 ? lang('Provider.statusActive') : lang('Provider.statusInactive'),
                'last_activity' => ($s['last_activity'] ?? null) ?: ($s['created_at'] ?? ''),
                'link' => base_url('inventory/suppliers/' . (int) $s['id']),
                'link_label' => lang('Provider.viewSupplier'),
                'show_link' => true,
            ];
        }

        foreach ($providerRows as $p) {
            $userId = (int) ($p['provider_user_id'] ?? 0);
            $providerType = (string) ($p['provider_type'] ?? 'guest');
            $resolvedName = trim((string) ($p['first_name'] ?? '') . ' ' . (string) ($p['last_name'] ?? ''));
            $snapshot = trim((string) ($p['provider_name_snapshot'] ?? ''));
            if ($resolvedName === '') {
                $resolvedName = $snapshot !== '' ? $snapshot : ($userId > 0 ? 'User #' . $userId : lang('Provider.guestProvider'));
            }

            $outstanding = $p['provider_balance_total'];
            $hasDue = (bool) array_filter($p['currency_buckets'], static fn(array $b): bool => $b['provider_balance_total'] > 0);
            $isUserProvider = $userId > 0 && $providerType === 'user';

            $merged[] = [
                'id' => $userId > 0 ? $userId : 0,
                'type' => 'clinical_provider',
                'type_label' => $isUserProvider ? lang('Provider.typeClinicalProvider') : lang('Provider.typeGuestProvider'),
                'name' => $resolvedName,
                'contact' => $this->bestContact($p['phone'] ?? '', '', $p['email'] ?? ''),
                'activity_count' => (int) ($p['payout_count'] ?? 0),
                'activity_label' => lang('Provider.providerActivity', ['cases' => (int) ($p['payout_count'] ?? 0)]),
                'outstanding' => $outstanding,
                'outstanding_label' => \App\Services\ProviderCurrencySummary::format($p, 'provider_balance_total'),
                'status' => $hasDue ? 'balance_due' : 'settled',
                'status_label' => $hasDue ? lang('Provider.statusDue') : lang('Provider.statusSettled'),
                'last_activity' => $p['latest_payout_date'] ?? '',
                'link' => $isUserProvider ? base_url('users/' . $userId) : base_url('finance/payouts'),
                'link_label' => $isUserProvider ? lang('Provider.viewProvider') : lang('Provider.viewPayouts'),
                'show_link' => true,
            ];
        }

        return $merged;
    }

    private function bestContact(?string $whatsapp, ?string $phone, ?string $email): string
    {
        $whatsapp = trim((string) $whatsapp);
        $phone = trim((string) $phone);
        $email = trim((string) $email);

        if ($whatsapp !== '') {
            return $whatsapp;
        }

        if ($phone !== '') {
            return $phone;
        }

        return $email;
    }

    public function getStatistics(): \CodeIgniter\HTTP\Response
    {
        $canViewInventory = has_permission('inventory', 'view');
        $canViewFinance = has_permission('finance', 'view');
        if (!$canViewInventory && !$canViewFinance) {
            return $this->response->setStatusCode(403)->setJSON([]);
        }

        try {
            $clinicId = (int) session()->get('active_clinic_id');
            if ($clinicId <= 0) {
                return $this->response->setJSON([]);
            }

            $supplierStats = $canViewInventory ? $this->supplierModel->getDirectoryStatsByClinic($clinicId) : [];
            $providerStats = $canViewFinance ? $this->providerPayoutModel->getDirectoryProviderStats($clinicId) : [];

            return $this->response->setJSON([
                'total_suppliers' => $canViewInventory ? $supplierStats['total'] : 0,
                'active_suppliers' => $canViewInventory ? $supplierStats['active'] : 0,
                'total_providers' => $canViewFinance ? $providerStats['total'] : 0,
                'outstanding_balance' => $canViewFinance ? $providerStats['outstanding_balance'] : 0,
                'outstanding_label' => $canViewFinance ? \App\Services\ProviderCurrencySummary::format($providerStats, 'outstanding_balance') : '',
                'currency_buckets' => $canViewFinance ? $providerStats['currency_buckets'] : [],
                'total_combined' => ($canViewInventory ? $supplierStats['total'] : 0) + ($canViewFinance ? $providerStats['total'] : 0),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Providers::getStatistics error: ' . $e->getMessage());

            return $this->response->setJSON([
                'total_suppliers' => 0,
                'active_suppliers' => 0,
                'total_providers' => 0,
                'outstanding_balance' => 0,
                'total_combined' => 0,
            ]);
        }
    }
}
