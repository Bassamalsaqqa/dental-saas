<?php

declare(strict_types=1);

use App\Config\Permissions;
use App\Services\MembershipReview;
use App\Services\PermissionService;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../../app/Config/Permissions.php';
require __DIR__.'/../../app/Services/PermissionService.php';
require __DIR__.'/../../app/Services/MembershipReview.php';
require __DIR__.'/../../app/Services/ProviderDirectoryService.php';

function lang(string $key): string
{
    global $labels, $ui;
    if (str_starts_with($key, 'UI.')) return $ui[substr($key, 3)];
    return $labels[substr($key, 9)] ?? $key;
}

function base_url(string $path): string { return '/'.$path; }
function asset_version(string $path): string { return 'test'; }
function site_url(string $path): string { return '/'.$path; }
function session(string $key): mixed { return null; }
function csrf_field(): string { return ''; }
function view(string $name): string { return ''; }
function old(string $name, mixed $default, bool $escape): mixed { return $default; }

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function grants(array $actions): array
{
    $rows = [];
    foreach ($actions as $key) $rows[$key] = ['action'=>$key];
    return ['finance'=>$rows];
}

$cashier = grants(Permissions::clinicDuties()['cashierDuty']['finance']);
$doctorGrants = grants(['view','export']);
$base = PermissionService::combineGrants(true, $doctorGrants, []);
check(array_keys($base['finance']) === ['export','patient_balance'], 'historical doctor');
foreach ([[grants(['create'])], [grants(['read']), grants(['update'])]] as $split) {
    check(PermissionService::combineGrants(true, $doctorGrants, $split) === $base, 'no manufactured ledger');
}
$combined = PermissionService::combineGrants(true, $doctorGrants, [$cashier]);
check($combined === ['finance'=>$base['finance'] + $cashier['finance']], 'complete cashier with independent balance');
check(PermissionService::combineGrants(true, $cashier, []) === $cashier, 'custom dentist cashier');
check(PermissionService::teamFinance(true, $cashier['finance']) === [], 'dentist payroll denied');
check(PermissionService::teamFinance(false, []) === [], 'reception payroll denied');
check(PermissionService::teamFinance(false, $cashier['finance']) === $cashier['finance'], 'primary cashier preserved');
check(!PermissionService::supplementary(['slug'=>'cashier','is_active'=>1], grants(['view','reports'])), 'reports excluded');
foreach (['en','ar'] as $locale) {
    $labels = require __DIR__."/../../app/Language/$locale/UserRole.php";
    $ui = require __DIR__."/../../app/Language/$locale/UI.php";
    ob_start();
    require __DIR__.'/../../app/Views/control_plane/admin_review.php';
    $config = json_decode(explode('</script>', explode('>', ob_get_clean(), 2)[1])[0], true, flags: JSON_THROW_ON_ERROR);
    $effects = $locale === 'en'
        ? ['promotion'=>'additional duties in this clinic will be removed', 'repair'=>'removes any additional duties',
            'demote_to_staff'=>'only if the role changes to Staff', 'deactivate_membership'=>'only if the membership changes from active to inactive',
            'keep_role'=>'Keep the existing role, status and additional duties']
        : ['promotion'=>'ستُزال أي مهام إضافية', 'repair'=>'إزالة أي مهام إضافية',
            'demote_to_staff'=>'إلا إذا تغيّر الدور إلى موظف', 'deactivate_membership'=>'إلا إذا تغيّرت العضوية من نشطة إلى غير نشطة',
            'keep_role'=>'يبقى الدور وحالة العضوية والمهام الإضافية كما هي'];
    foreach ($effects as $action=>$effect) check(str_contains($config[$action], $effect), "$locale $action duty disclosure");
    $summary = MembershipReview::labels($combined);
    check(!isset($summary['team.view']) && $summary['finance.view'] === $labels['ledgerDuty'], 'ordinary cashier ledger');
    $viewOnly = MembershipReview::labels($combined, grants(['view'])['finance']);
    check(isset($viewOnly['team.view']) && !isset($viewOnly['team.edit']) && !isset($viewOnly['team.create']), 'no supplemental payroll writes');
    $reports = grants(['reports']);
    check(MembershipReview::labels($reports, PermissionService::teamFinance(true, $reports['finance']))
        === ['finance.reports'=>$labels['earningsDuty']], 'report only doctor');
    $primary = MembershipReview::labels($combined, $cashier['finance']);
    check(isset($primary['team.edit'], $primary['team.view'], $primary['team.create']), 'primary compensation actions');
    $aliases = MembershipReview::labels(['inventory'=>grants(['read','update'])['finance']]);
    foreach (['read'=>'view','update'=>'edit'] as $key=>$alias) {
        check(str_ends_with($aliases['inventory.'.$key], $labels['permissionAction.'.$alias]), 'translated alias');
    }
    $selected = 1;
    $checked = [1,2];
    $multipleRoles = true;
    $choices = [1=>['extra'=>true, 'doctor'=>false, 'access'=>$primary, 'forStaff'=>['bad'=>'duplicate']],
        2=>['extra'=>true, 'forStaff'=>['inventory.read'=>$aliases['inventory.read']]]];
    $names = [1=>'A',2=>'<Stock>'];
    ob_start();
    require __DIR__.'/../../app/Views/users/partials/role_access.php';
    $html = ob_get_clean();
    check(!str_contains($html, 'value="1" checked') && str_contains($html, 'value="2" checked')
        && str_contains($html, '&lt;Stock&gt;'), 'primary excluded and checked label escaped');
    check(!str_contains(explode('data-access-summary', $html)[1], 'duplicate'), 'primary counted once');
    $multipleRoles = false;
    $canCreateRole = true;
    ob_start();
    require __DIR__.'/../../app/Views/users/partials/role_access.php';
    $single = ob_get_clean();
    check(str_contains($single, $labels['primaryOnly']) && str_contains($single, '/roles/create')
        && !str_contains($single, 'name="additional_roles[]"') && !str_contains($single, 'name="roles_complete"'),
        'Legacy storage keeps one primary role and offers a reviewed role');
    $multipleRoles = true;
    $canCreateRole = false;
    $loginPaused = true;
    ob_start();
    require __DIR__.'/../../app/Views/users/partials/role_access.php';
    $html = ob_get_clean();
    check(str_contains($html, $labels['pausedPrimary']) && !str_contains($html, $labels['pausedDuties']) && !str_contains($html, 'name="additional_roles[]"')
        && !str_contains($html, 'name="roles_complete"'), 'paused login cannot submit or silently clear duties');
    $checked = [];
    ob_start();
    require __DIR__.'/../../app/Views/users/partials/role_access.php';
    check(str_contains(ob_get_clean(), $labels['pausedDuties']), 'no saved duties block a primary change');
    $manageLogin = true;
    $loginRole = 'Doctor';
    $roleNames = $names;
    $duties = '';
    $person = (object)['id'=>9, 'email'=>'test@example.test', 'active'=>0, 'additional_roles'=>[2],
        'first_name'=>'Test', 'last_name'=>'Doctor', 'phone'=>'', 'activation_revision'=>'reviewed'];
    foreach ([[2], []] as $savedRoles) {
        $person->additional_roles = $savedRoles;
        ob_start();
        require __DIR__.'/../../app/Views/users/partials/doctor_profile.php';
        $profile = ob_get_clean();
        check(str_contains($profile, 'value="resume"') && str_contains($profile, 'value="reviewed"'), 'reviewed resume');
        check(str_contains($profile, 'name="clear_paused_duties" value="1" required') === (bool)$savedRoles, 'review legacy duties only');
        if ($savedRoles) check(str_contains($profile, '&lt;Stock&gt;') && str_contains($profile, $labels['resumePrimaryOnly']), 'named duty removal');
    }
    $loginPaused = false;
    foreach ([true, false] as $primaryEligible) {
        $choices = [1=>['extra'=>$primaryEligible, 'doctor'=>false, 'access'=>$primary]];
        $checked = [];
        $canCreateRole = false;
        ob_start();
        require __DIR__.'/../../app/Views/users/partials/role_access.php';
        $html = ob_get_clean();
        check(str_contains($html, 'data-extra-help hidden') && !str_contains($html, 'data-extra-empty hidden')
            && str_contains($html, $labels['askForDuties']) && !str_contains($html, $labels['noAdditionalRoles']), 'restricted empty choices');
    }
}
function esc(string $text, string $context = 'html'): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}
class ReadOnlyClinic
{
    public static function readOnly(): bool { return true; }
}
class_alias(ReadOnlyClinic::class, 'App\Filters\SubscriptionFilter');
$archive = PermissionService::combineGrants(true, $doctorGrants, [$cashier]);
check(array_keys($archive['finance']) === ['export','patient_balance','view'], 'archive excludes cashier writes');
check(array_keys(MembershipReview::labels($combined)) === ['finance.export','finance.patient_balance','finance.view'], 'archive preview');
echo "Clinic duty access and EN/AR preview passed.\n";
