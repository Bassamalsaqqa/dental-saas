<?php

namespace Tests\Unit;

use App\Services\PlatformPlanEditor;
use CodeIgniter\Test\CIUnitTestCase;

/** Exercise the submitted controls without connecting to a database. */
final class ControlPlanePlansTest extends CIUnitTestCase
{
    private const PLAN = [
        'id'=>41, 'name'=>'فريق "A"', 'status'=>'inactive',
        'limits_json'=>'{"patients_active_max":0,"exports":-1,"notifications_whatsapp":34,"extra":{}}',
        'features_json'=>'{"reports":true,"notifications":{"sms":{"enabled":true},"whatsapp":{"enabled":false,"tags":["v2"]}},"future":{}}',
    ];

    private function post(?array $plan): array
    {
        $html = view('control_plane/partials/studio_plan_fields', ['plan'=>$plan]);
        $document = new \DOMDocument();
        $document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        $fields = [];
        foreach ($xpath->query('//*[@name]') as $field) {
            if ($field->getAttribute('type') === 'checkbox' && !$field->hasAttribute('checked')) continue;
            $value = match ($field->tagName) {
                'textarea'=>$field->textContent,
                'select'=>$xpath->evaluate('string(option[@selected]/@value)', $field),
                default=>$field->getAttribute('value'),
            };
            $fields[] = urlencode($field->getAttribute('name')) . '=' . urlencode($value);
        }
        parse_str(implode('&', $fields), $post);
        return $post;
    }

    public function testDirectoryAndOnboardingRepresentActualLimits(): void
    {
        $summary = PlatformPlanEditor::summary(['limits_json'=>'{"duration":"lifetime","users_max":-1.0,"storage_gb":0}']);
        self::assertSame(lang('Studio.lifetime'), $summary['term']);
        self::assertSame(lang('Studio.planNotSet'), $summary['limits']['planPatients']);
        self::assertSame(lang('Studio.planSeatLegacy'), $summary['limits']['planSeats']);
        self::assertSame(lang('Studio.unlimited'), $summary['limits']['planStorage']);
        $summary = PlatformPlanEditor::summary(self::PLAN);
        self::assertSame('0', $summary['limits']['planPatients']);
        self::assertSame(lang('Studio.planNotSet'), $summary['limits']['planStorage']);
    }

    public function testRenamingKeepsEveryBitOfBothMaps(): void
    {
        $post = $this->post(self::PLAN);
        self::assertSame(self::PLAN['name'], $post['name']);
        self::assertSame('', $post['user_seats']);
        self::assertSame('0', $post['patient_limit']);
        self::assertSame('-1', $post['export_quota']);
        self::assertSame('0', $post['features']['finance_reports']['enabled']);
        $post['name'] = 'New';
        $saved = PlatformPlanEditor::submission($post, self::PLAN);
        self::assertSame([], $saved['errors']);
        self::assertSame(['name'=>'New','status'=>'inactive'], $saved['changes']);
    }

    public function testBrowserLineBreaksCannotTurnAFloatingPointCapIntoAnUnlimitedSeatGrant(): void
    {
        $plan = self::PLAN;
        $plan['limits_json'] = '{"description":"السطر الأول\nوالثاني","users_max":-1.0,"storage_gb":0,"attachments_max_file_mb":0}';
        $post = $this->post($plan);
        $post['description'] = str_replace("\n", "\r\n", $post['description']);
        $post['name'] = 'New';
        $saved = PlatformPlanEditor::submission($post, $plan);
        self::assertSame(['name'=>'New','status'=>'inactive'], $saved['changes']);
        $post['trial_days'] = '4';
        $saved = PlatformPlanEditor::submission($post, $plan);
        self::assertSame(-1.0, json_decode($saved['changes']['limits_json'])->users_max);
    }

    public function testMessagingGrantAndStoredQuotaStaySeparate(): void
    {
        foreach ([null, 0, 100, -1] as $allowance) {
            $plan = self::PLAN;
            $plan['features_json'] = '{"notifications":{"whatsapp":{"enabled":1}}}';
            $plan['limits_json'] = json_encode(['notifications_whatsapp'=>$allowance]);
            $state = PlatformPlanEditor::form($plan);
            self::assertFalse($state['flags']['whatsapp']['checked']);
            self::assertSame($allowance, $state['whatsappLimit']);
            self::assertArrayNotHasKey('features_json', PlatformPlanEditor::submission($this->post($plan), $plan)['changes']);
        }
    }

    public function testOnlyNamedVisibleFieldsCanChange(): void
    {
        $post = $this->post(self::PLAN);
        $post['user_seats'] = '٣';
        $post['features']['notifications']['whatsapp']['enabled'] = '1';
        $post['features']['notifications']['sms']['enabled'] = '0';
        $post['features']['future'] = '1';
        $post['notifications_whatsapp'] = '0';
        $saved = PlatformPlanEditor::submission($post, self::PLAN);
        self::assertSame([], $saved['errors']);
        $limits = json_decode(self::PLAN['limits_json']);
        $limits->users_max = 3;
        self::assertEquals($limits, json_decode($saved['changes']['limits_json']));
        $features = json_decode(self::PLAN['features_json']);
        $features->notifications->whatsapp->enabled = true;
        self::assertEquals($features, json_decode($saved['changes']['features_json']));
    }

    public function testCreateDefaultsAndCheckedStateSurviveValidation(): void
    {
        $post = $this->post(null);
        self::assertSame('0', $post['features']['notifications']['whatsapp']['enabled']);
        $post['name'] = 'Synthetic';
        $post['price'] = '۱۲٫۳۰';
        $post['features']['finance_reports']['enabled'] = '0';
        $saved = PlatformPlanEditor::submission($post, null);
        self::assertSame([], $saved['errors']);
        $features = json_decode($saved['changes']['features_json']);
        self::assertFalse($features->finance_reports->enabled);
        self::assertFalse($features->notifications->sms->enabled);
        self::assertFalse($features->notifications->whatsapp->enabled);
        self::assertTrue($features->notifications->email->enabled);
        self::assertSame(12.3, json_decode($saved['changes']['limits_json'])->price);
    }

    public function testBadQuotasAndIncompleteEditsCannotResetStoredLimits(): void
    {
        $post = $this->post(self::PLAN);
        foreach (['', 'bad', '1.5', '-2', ['1']] as $invalid) {
            $post['patient_limit'] = $invalid;
            self::assertArrayHasKey('plan-patient_limit', PlatformPlanEditor::submission($post, self::PLAN)['errors']);
        }
        $post = $this->post(self::PLAN);
        unset($post['features']['reports']);
        self::assertNotEmpty(PlatformPlanEditor::submission($post, self::PLAN)['errors']);
        $post = $this->post(self::PLAN);
        $changed = array_replace(self::PLAN, ['limits_json'=>'{"users_max":1}']);
        self::assertNotSame($post['plan_revision'], PlatformPlanEditor::revision($changed));
    }
}
