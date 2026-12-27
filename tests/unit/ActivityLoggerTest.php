<?php

namespace Tests\Unit;

use App\Models\ActivityLogModel;
use App\Services\ActivityLogger;
use CodeIgniter\Test\CIUnitTestCase;

final class ActivityLoggerTest extends CIUnitTestCase
{
    public function testLocalizedDefaultsAliasesAndDispatch(): void
    {
        $defaults = [
            'patient' => ['create'=>'PatientCreate', 'update'=>'PatientUpdate', 'delete'=>'PatientDelete'],
            'appointment' => ['create'=>'AppointmentCreate', 'update'=>'AppointmentUpdate', 'cancel'=>'AppointmentCancel', 'reschedule'=>'AppointmentUpdate'],
            'examination' => ['create'=>'ExaminationCreate', 'update'=>'ExaminationUpdate', 'complete'=>'ExaminationUpdate'],
            'treatment' => ['create'=>'TreatmentCreate', 'update'=>'TreatmentUpdate', 'complete'=>'TreatmentComplete', 'cancel'=>'TreatmentUpdate'],
            'inventory' => ['create'=>'InventoryCreate', 'update'=>'InventoryUpdate', 'delete'=>'InventoryUpdate', 'usage'=>'InventoryUpdate', 'low_stock'=>'InventoryLowStock'],
            'finance' => ['create'=>'FinanceCreate', 'update'=>'FinanceUpdate', 'refund'=>'FinanceUpdate'],
            'prescription' => array_fill_keys(['create', 'update', 'delete', 'expire'], 'SystemActivity'),
            'user' => array_fill_keys(['create', 'update', 'delete', 'login', 'logout'], 'SystemActivity'),
        ];
        // Capture the actual argument count, including omitted versus explicit null metadata.
        $model = new class extends ActivityLogModel {
            public function __construct() {}
            public function logActivity(...$arguments) { return $arguments; }
        };
        $logger = new ActivityLogger($model);
        session()->set('user_id', 17);
        $language = service('language');
        $previous = $language->getLocale();
        try {
            foreach (['en', 'ar'] as $locale) {
                $language->setLocale($locale);
                foreach ($defaults as $type => $actions) {
                    $method = 'log'.ucfirst($type).'Activity';
                    $extra = match ($type) {
                        'appointment' => ['legacy metadata'],
                        'finance' => [['receipt'=>25]],
                        default => [],
                    };
                    if (in_array($type, ['appointment', 'finance'], true)) {
                        self::assertSame([17, 'create', $type, 9, 'Entered', null], $logger->$method('create', 9, 'Entered'));
                    }
                    foreach ($actions + ['unknown'=>'SystemActivity'] as $action => $suffix) {
                        $args = $action === 'low_stock' ? [] : ['name'=>lang('UI.notificationUnknownUser')];
                        $text = lang('UI.notificationMessage'.$suffix, $args);
                        self::assertSame([17, $action, $type, 9, $text, ...$extra], $logger->$method($action, 9, '', ...$extra));
                    }
                    self::assertSame([17, 'create', $type, 9, 'Entered', ...$extra], $logger->$method('create', 9, 'Entered', ...$extra));
                }
            }
            self::assertSame([17, 'usage', 'inventory', null, 'Used'], $logger->logInventoryActivity('usage', description:'Used'));
            self::assertSame([17, 'create', 'patient', null, ''], $logger->logCustomActivity('create', 'patient'));
        } finally {
            $language->setLocale($previous);
        }
    }

    public function testMissingActorNeverDispatches(): void
    {
        session()->remove('user_id');
        $model = $this->createMock(ActivityLogModel::class);
        $model->expects(self::never())->method('logActivity');
        $logger = new ActivityLogger($model);
        foreach (['Patient','Appointment','Examination','Treatment','Inventory','Finance','Prescription','User'] as $entity) {
            self::assertFalse($logger->{'log'.$entity.'Activity'}('create', 12));
        }
    }

    public function testModelFailureAndExceptionArePreserved(): void
    {
        session()->set('user_id', 17);
        $model = $this->createMock(ActivityLogModel::class);
        $model->expects(self::exactly(2))->method('logActivity')->willReturnOnConsecutiveCalls(false, self::throwException(new \RuntimeException('failed')));
        $logger = new ActivityLogger($model);
        self::assertFalse($logger->logFinanceActivity('refund', 7));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed');
        $logger->logAppointmentActivity('cancel', 4);
    }
}
