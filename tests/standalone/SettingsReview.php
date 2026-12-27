<?php
// Offline view fixtures. No framework bootstrap, database or session.
declare(strict_types=1);

function lang(string $key): string
{
    global $messages;
    if (!str_starts_with($key, 'SettingsReview.')) return $key;
    return $messages[substr($key, strlen('SettingsReview.'))] ?? throw new RuntimeException($key);
}
function esc(string $value, string $context = 'html'): string { return htmlspecialchars($value, ENT_QUOTES); }
function base_url(string $path): string { return '/' . $path; }
function asset_version(string $path): string { return 'test'; }
function csrf_field(): string { return ''; }
function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function renderFixture(string $template, bool $settingsEdit, array $planRequest = []): string
{
    $settingsTab = 'subscription';
    $renderedClinicId = 42;
    $settings = ['clinic_name'=>'<Clinic>'];
    $settingsRecovery = ['planRequest'=>$planRequest, 'draft'=>['clinic_name'=>'Draft']];
    $plans = [['id'=>2,'name'=>'<Plus>']];
    $subscription = ['plan_id'=>1,'status'=>'active'];
    $subscription_plan = ['name'=>'Base'];
    ob_start();
    require __DIR__ . '/../../app/Views/settings/partials/' . $template . '.php';
    return ob_get_clean();
}
foreach (['en','ar'] as $locale) {
    $messages = require __DIR__ . "/../../app/Language/$locale/SettingsReview.php";
    $keys ??= array_keys($messages);
    verify(array_keys($messages) === $keys && !in_array('', $messages, true), 'Translation coverage');
    $profile = renderFixture('clinic', true);
    verify(str_contains($profile, 'data-saved="&lt;Clinic&gt;"') && str_contains($profile, 'value="Draft"'), 'Saved and draft identity');
    verify(!str_contains(renderFixture('clinic', false), 'type="submit"'), 'Read-only profile');
    verify(!str_contains(renderFixture('subscription', false), 'data-plan-request'), 'Read-only subscription');
    $request = renderFixture('subscription', true);
    verify(str_contains($request, 'data-saved="Base · #1"') && str_contains($request, '&lt;Plus&gt; · #2'), 'Plan identity');
    verify(str_contains($request, '<option value="">' . $messages['term']), 'No implicit term');
    $retry = renderFixture('subscription', true, ['plan_id'=>'2', 'duration'=>'yearly', 'reason'=>'"<Draft>']);
    verify(substr_count($retry, ' selected') === 2 && str_contains($retry, 'value="2" selected')
        && str_contains($retry, 'value="yearly" selected') && str_contains($retry, 'value="&quot;&lt;Draft&gt;"'), 'Restore approved choices and escape reason');
    $invalid = renderFixture('subscription', true, ['plan_id'=>'2x', 'duration'=>'weekly']);
    verify(!str_contains($invalid, ' selected') && !str_contains($invalid, 'weekly'), 'Only current options');
    $review = renderFixture('change_review', true);
    verify(str_contains($review, $messages['request']) && str_contains($review, '&lt;Clinic&gt;'), 'Clinic-scoped preview');
}
echo "Settings review fixtures passed (EN/AR)\n";
