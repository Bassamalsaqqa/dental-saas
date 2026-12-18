<?php

namespace Tests\Unit;

use App\Models\ActivityLogModel;
use CodeIgniter\Test\CIUnitTestCase;

final class AppointmentStatusNotificationTest extends CIUnitTestCase
{
    public function testStatusNeverFallsBackToPrivateAuditText(): void
    {
        $model = (new \ReflectionClass(ActivityLogModel::class))->newInstanceWithoutConstructor();
        $message = new \ReflectionMethod($model, 'buildMessage');
        $language = service('language');
        $locale = $language->getLocale();
        try {
            foreach (['en', 'ar'] as $lang) {
                $language->setLocale($lang);
                foreach ([null, 999999] as $id) {
                    $activity = [
                        'entity_type' => 'appointment', 'action' => 'status', 'entity_id' => $id,
                        'first_name' => 'Sam', 'description' => 'charges_uninvoiced private سبب خاص',
                    ];
                    self::assertSame(lang('UI.notificationMessageAppointmentUpdate', ['name' => 'Sam']),
                        $message->invoke($model, $activity, []));
                }
            }
        } finally {
            $language->setLocale($locale);
        }
    }
}
