<?php
declare(strict_types=1);

// Exercise the real plan reader with in-memory subscription and plan doubles.
namespace CodeIgniter\Database {
    class BaseConnection {}
}

namespace App\Models {
    class ClinicSubscriptionModel
    {
        public static int $reads = 0;
        public function withoutTenantScope(): self { return $this; }
        public function getCurrentSubscription(int $clinic): array
        {
            self::$reads++;
            if ($clinic !== 7) throw new \LogicException('Wrong clinic');
            return ['plan_id' => 3];
        }
    }
}

namespace {
    use App\Models\ClinicSubscriptionModel;
    use App\Services\PlanGuard;

    if (PHP_SAPI !== 'cli') exit(2);
    require dirname(__DIR__, 2) . '/app/Services/PlanGuard.php';
    $plans = new class {
        public array $features = [];
        public int $reads = 0;
        public function find(int $id): array
        {
            $this->reads++;
            if ($id !== 3) throw new LogicException('Wrong plan');
            return ['features_json' => json_encode($this->features, JSON_THROW_ON_ERROR)];
        }
    };
    $guard = new class($plans) extends PlanGuard {
        public function __construct(object $plans)
        {
            $this->db = new CodeIgniter\Database\BaseConnection();
            $this->planModel = $plans;
        }
    };
    if ($guard->financePageGrants(0) !== ['attachments' => false, 'finance' => false, 'export' => false]
        || ClinicSubscriptionModel::$reads || $plans->reads) {
        throw new RuntimeException('Missing clinic must fail closed without a lookup');
    }
    foreach ([true, 1, false, null, 'true'] as $value) {
        $exports = $value === null ? [] : ['exports' => ['enabled' => $value]];
        foreach ([[], ['finance_reports' => ['enabled' => 1]], ['reports' => true], ['reports' => false]] as $reports) {
            $plans->features = $reports + $exports + ['attachments'=>['enabled'=>$value]];
            $before = $plans->reads;
            $grants = $guard->financePageGrants(7);
            if ($plans->reads !== $before + 1 || ClinicSubscriptionModel::$reads !== $plans->reads) {
                throw new RuntimeException('Expected one fresh subscription and plan read');
            }
            if ($grants['attachments'] !== in_array($value, [true, 1, '1'], true)
                || $grants['finance'] !== $guard->canAccessFinanceReports(7)
                || $grants['export'] !== $guard->reportGrants(7)['export']
                || $grants['export'] !== ($value === true)) {
                throw new RuntimeException('Report visibility or export entitlement changed');
            }
        }
    }
    foreach ([true, false, 'false', 'true', 1, '1', ['enabled'=>true], null] as $value) {
        foreach ([['finance_reports'=>['enabled'=>$value]], ['reports'=>$value]] as $features) {
            $plans->features = $features;
            if ($guard->canAccessFinanceReports(7) !== ($value === true)
                || $guard->canAccessFinanceReports(7, true) !== ($value === true)
                || $guard->financePageGrants(7)['finance'] !== ($value === true)) {
                throw new RuntimeException('Finance report access requires an explicit boolean grant');
            }
        }
    }
    echo "PASS money page grants and single plan lookup\n";
}
