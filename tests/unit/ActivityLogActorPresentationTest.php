<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\ActivityLog;
use CodeIgniter\Test\CIUnitTestCase;

/** Pure read-side regression: no controller constructor, database or stored-row mutation. */
final class ActivityLogActorPresentationTest extends CIUnitTestCase
{
    public function testCreationIsNotProofOfPaymentAndAuditEvidenceIsUnchanged(): void
    {
        $controller = (new \ReflectionClass(ActivityLog::class))->newInstanceWithoutConstructor();
        $format = new \ReflectionMethod(ActivityLog::class, 'formatActivity');
        $language = service('language');
        $previous = $language->getLocale();
        try {
            foreach (['en', 'ar'] as $locale) {
                $language->setLocale($locale);
                foreach (['create'=>'UI.notificationTitleFinanceCreate', 'payment'=>'Finance.paymentRecorded',
                        'refund'=>'ActivityLog.refundRecorded'] as $action=>$label) {
                    $row = ['id'=>8, 'email'=>null, 'action'=>$action, 'entity_type'=>'finance', 'entity_id'=>4,
                        'description'=>'Captured description وصف محفوظ', 'created_at'=>'2026-12-01 12:30:00',
                        'metadata'=>'{"currency":"ILS"}', 'ip_address'=>'127.0.0.1', 'user_agent'=>'Fixture'];
                    $dto = $format->invoke($controller, $row);
                    self::assertNotSame($label, $dto['title']);
                    self::assertSame(lang($label), $dto['title']);
                    self::assertSame($row['description'], $dto['description']);
                    self::assertSame($row['action'], $dto['action']);
                    self::assertSame(['currency'=>'ILS'], $dto['metadata']);
                }
                self::assertNotSame(lang('UI.notificationTitleFinanceCreate'), lang('Finance.paymentRecorded'));
            }
        } finally {
            $language->setLocale($previous);
        }
    }

    public function testOnlyExplicitKioskSigningEvidenceGetsLocalizedActorLabel(): void
    {
        $controller = (new \ReflectionClass(ActivityLog::class))->newInstanceWithoutConstructor();
        $format = new \ReflectionMethod(ActivityLog::class, 'formatActivity');
        $actor = new \ReflectionMethod(ActivityLog::class, 'activityActorName');
        $base = ['id'=>1, 'user_id'=>null, 'first_name'=>null, 'last_name'=>null, 'email'=>null,
            'action'=>'contract_sign', 'entity_type'=>'patient', 'entity_id'=>2,
            'description'=>'Signed contract', 'ip_address'=>'127.0.0.1', 'user_agent'=>'Synthetic',
            'created_at'=>'2026-12-03 01:00:00',
            'metadata'=>'{"actor_type":"kiosk","staff_user_id":null,"contract_id":3}'];
        $cases = [
            'explicit kiosk'=>[$base, null],
            'staff'=>[array_replace($base, ['user_id'=>7, 'first_name'=>'Ada', 'last_name'=>'Staff']), 'Ada Staff'],
            'system'=>[array_replace($base, ['action'=>'maintenance', 'metadata'=>null]), ''],
            'malformed metadata'=>[array_replace($base, ['metadata'=>'{broken']), ''],
            'missing staff identity'=>[array_replace($base, ['metadata'=>'{"actor_type":"kiosk"}']), ''],
            'non-null staff identity'=>[array_replace($base, ['metadata'=>'{"actor_type":"kiosk","staff_user_id":7}']), ''],
            'non-null user'=>[array_replace($base, ['user_id'=>7]), ''],
            'zero user'=>[array_replace($base, ['user_id'=>0]), ''],
            'string user'=>[array_replace($base, ['user_id'=>'null']), ''],
            'other action'=>[array_replace($base, ['action'=>'update']), ''],
            'other entity'=>[array_replace($base, ['entity_type'=>'appointment']), ''],
            'other actor'=>[array_replace($base, ['metadata'=>'{"actor_type":"staff","staff_user_id":null}']), ''],
            'scalar metadata'=>[array_replace($base, ['metadata'=>'"kiosk"']), ''],
        ];
        $missingUser = $base;
        unset($missingUser['user_id']);
        $cases['missing user identity'] = [$missingUser, ''];
        $language = service('language');
        $previous = $language->getLocale();
        try {
            foreach (['en'=>'Patient kiosk', 'ar'=>'شاشة المريض'] as $locale=>$label) {
                $language->setLocale($locale);
                foreach ($cases as $name=>[$row, $expected]) {
                    $before = $row;
                    $dto = $format->invoke($controller, $row);
                    self::assertSame($expected ?? $label, $dto['user_name'], "$locale/$name DTO");
                    self::assertSame($dto['user_name'], $actor->invoke($controller, $row), "$locale/$name CSV actor");
                    self::assertSame($row['metadata'] ? json_decode($row['metadata'], true) : null, $dto['metadata']);
                    self::assertSame($before, $row, 'Presentation must preserve source evidence');
                }
            }
        } finally {
            $language->setLocale($previous);
        }
    }
}
