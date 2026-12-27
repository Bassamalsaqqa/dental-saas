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

    private function teamFinance(): bool
    {
        return has_permission('finance', 'view')
            && (new \App\Services\PermissionService())->maySeeTeamEarnings((int)session('user_id'));
    }

    private function checkAccess(): bool
    {
        return has_permission('inventory', 'view') || $this->teamFinance();
    }

    public function index(): string
    {
        if (! $this->checkAccess()) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        return $this->view('providers/index', [
            'title' => lang('Provider.moduleTitle'),
            'teamFinance' => $this->teamFinance(),
            'pageTitle' => lang('Provider.pageTitle'),
        ]);
    }

    public function getData(): \CodeIgniter\HTTP\Response
    {
        $canViewInventory = has_permission('inventory', 'view');
        $canViewFinance = $this->teamFinance();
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
            $typeFilter = $this->request->getPost('type') ?? '';
            if (!is_string($typeFilter) || !in_array(trim($typeFilter), ['', 'supplier', 'clinical_provider'], true)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'error' => lang('Studio.listFailed'),
                ]);
            }
            $typeFilter = trim($typeFilter);

            $length = max(1, min($length, 200));

            // Scope both totals and details before loading any directory records.
            $suppliers = $canViewInventory && $typeFilter !== 'clinical_provider';
            $providers = $canViewFinance && $typeFilter !== 'supplier';
            $supplierRows = $suppliers ? $this->supplierModel->getDirectoryDataByClinic($clinicId, $search, $canViewFinance) : [];
            $groups = $providers ? $this->providerPayoutModel->getDirectoryAllocationGroups($clinicId) : [];
            $supplierTotal = $suppliers && $search !== ''
                ? $this->supplierModel->where('clinic_id', $clinicId)->countAllResults()
                : count($supplierRows);
            $total = $supplierTotal + count($groups);
            // Integer supplier offsets and prefixed clinical keys cannot collide.
            // Stable sorting retains supplier-first ties and the original source order.
            $names = [];
            foreach ($supplierRows as $offset => $supplier) {
                $names[$offset] = (string) ($supplier['name'] ?? '');
            }
            foreach ($groups as $key => $allocations) {
                $identity = $allocations[0];
                if (str_starts_with($key, 'guest:')) {
                    // Only the recorded name identifies a guest, even on inconsistent old rows.
                    $identity = ['provider_user_id' => null, 'first_name' => '', 'last_name' => '',
                        'phone' => '', 'email' => ''] + $identity;
                }
                if (ProviderPayoutModel::matchesDirectorySearch($identity, $search)) {
                    $names[$key] = $this->providerName($identity);
                }
            }
            uasort($names, 'strcasecmp');
            $recordsFiltered = count($names);
            $pageData = [];
            $page = array_slice($names, $start, $length, true);
            $staff = [];
            foreach ($page as $key => $name) {
                if (is_string($key) && str_starts_with($key, 'user:')) {
                    $staff[] = (int) $groups[$key][0]['provider_user_id'];
                }
            }
            // Match Users::show / findByClinic without filtering historical payouts.
            $profiles = [];
            if ($staff && has_permission('users', 'view')) {
                $profiles = array_fill_keys((new \App\Models\UserModel())
                    ->join('clinic_users', 'clinic_users.user_id = users.id')
                    ->where('clinic_users.clinic_id', $clinicId)
                    ->whereIn('users.id', $staff)->findColumn('user_id') ?? [], true);
            }
            foreach ($page as $key => $name) {
                $pageData[] = is_int($key)
                    ? $this->supplierRow($supplierRows[$key])
                    : $this->providerRow(ProviderPayoutModel::summarizeDirectoryGroup($key, $groups[$key]), $name, $profiles);
            }

            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $total,
                'recordsFiltered' => $recordsFiltered,
                'data' => $pageData,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'PROVIDER_LIST_FAILED');

            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'error' => lang('Studio.listFailed'),
            ]);
        }
    }

    private function supplierRow(array $s): array
    {
        $contact = $this->bestContact($s['whatsapp'] ?? '', $s['phone'] ?? '', $s['email'] ?? '');
        $itemCount = (int) ($s['item_count'] ?? 0);
        $billCount = (int) ($s['bill_count'] ?? 0);
        $openBalance = isset($s['open_balance']) ? (float) $s['open_balance'] : null;

        return [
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

    private function providerName(array $p): string
    {
        $userId = (int) ($p['provider_user_id'] ?? 0);
        $resolvedName = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
        $snapshot = trim((string) ($p['provider_name_snapshot'] ?? ''));
        if ($resolvedName === '') {
            $resolvedName = $snapshot !== '' ? $snapshot : ($userId > 0 ? lang('Provider.userProvider') . ' #' . $userId : lang('Provider.guestProvider'));
        }
        return $resolvedName;
    }

    private function providerRow(array $p, string $resolvedName, array $profiles): array
    {
        $userId = (int) ($p['provider_user_id'] ?? 0);
        $providerType = (string) ($p['provider_type'] ?? 'guest');
        $outstanding = $p['provider_balance_total'];
        $hasDue = (bool) array_filter($p['currency_buckets'], static fn(array $b): bool => $b['provider_balance_total'] > 0);
        $isUserProvider = $userId > 0 && $providerType === 'user';
        $canOpenProfile = isset($profiles[$userId]);

        return [
            'id' => $isUserProvider ? $userId : 0,
            'type' => 'clinical_provider',
            'type_label' => $isUserProvider ? lang('Provider.typeClinicalProvider') : lang('Provider.typeGuestProvider'),
            'name' => $resolvedName,
            'contact' => $isUserProvider ? $this->bestContact($p['phone'] ?? '', '', $p['email'] ?? '') : '',
            'activity_count' => (int) ($p['payout_count'] ?? 0),
            'activity_label' => lang('Provider.providerActivity', ['cases' => (int) ($p['payout_count'] ?? 0)]),
            'outstanding' => $outstanding,
            'outstanding_label' => \App\Services\ProviderCurrencySummary::format($p, 'provider_balance_total'),
            'status' => $hasDue ? 'balance_due' : 'settled',
            'status_label' => $hasDue ? lang('Provider.statusDue') : lang('Provider.statusSettled'),
            'last_activity' => $p['latest_payout_date'] ?? '',
            'link' => $isUserProvider ? ($canOpenProfile ? base_url('users/' . $userId) : null) : base_url('finance/payouts'),
            'link_label' => $isUserProvider ? lang('Provider.viewProvider') : lang('Provider.viewPayouts'),
            'show_link' => !$isUserProvider || $canOpenProfile,
        ];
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
        $canViewFinance = $this->teamFinance();
        if (!$canViewInventory && !$canViewFinance) {
            return $this->response->setStatusCode(403)->setJSON([]);
        }

        try {
            $clinicId = (int) session()->get('active_clinic_id');
            if ($clinicId <= 0) {
                return $this->response->setStatusCode(422)->setJSON([]);
            }

            $supplierStats = $canViewInventory ? $this->supplierModel->getDirectoryStatsByClinic($clinicId) : [];
            $providerStats = $canViewFinance ? $this->providerPayoutModel->getDirectoryProviderStats($clinicId) : [];

            $outstandingLabel = '';
            if ($canViewFinance) {
                $outstandingLabel = $providerStats['total'] === 0 && $providerStats['currency_buckets'] === []
                    ? lang('Provider.noPayouts')
                    : \App\Services\ProviderCurrencySummary::format($providerStats, 'outstanding_balance');
            }

            return $this->response->setJSON([
                'total_suppliers' => $canViewInventory ? $supplierStats['total'] : 0,
                'active_suppliers' => $canViewInventory ? $supplierStats['active'] : 0,
                'total_providers' => $canViewFinance ? $providerStats['total'] : 0,
                'outstanding_balance' => $canViewFinance ? $providerStats['outstanding_balance'] : 0,
                'outstanding_label' => $outstandingLabel,
                'currency_buckets' => $canViewFinance ? $providerStats['currency_buckets'] : [],
                'total_combined' => ($canViewInventory ? $supplierStats['total'] : 0) + ($canViewFinance ? $providerStats['total'] : 0),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'PROVIDER_STATS_FAILED');

            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'error' => lang('Studio.partnerStatsFailed'),
            ]);
        }
    }
}
