<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ClinicSubscriptionModel;
use App\Models\WhatsAppOptoutModel;
use Closure;
use CodeIgniter\Database\BaseConnection;

/**
 * Isolated directory adapter. Explicit staff approval, consent and assistant
 * entitlement come from the synthetic roster. A profile phone is only a veto.
 * No default roster, implicit opt-in or production registration.
 */
final class WhatsAppStaffDirectory
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Closure $approvals,
        private readonly Closure $clock,
    ) {}

    /** The trusted roster returns all approvals for this digest, before clinic selection. */
    public static function selectApproval(int $clinic, string $sender, array $matches): ?array
    {
        $selected = null;
        $owner = null;
        foreach ($matches as $row) {
            $actor = $row['actor'] ?? null;
            $number = $row['number'] ?? null;
            if (($row['sender_digest'] ?? null) !== $sender || !is_int($actor) || $actor < 1
                || !is_int($row['clinic'] ?? null) || $row['clinic'] < 1
                || !is_string($number) || !preg_match('/^[0-9]+$/D', $number)
                || ($owner !== null && $owner !== [$actor, $number])) {
                return null;
            }
            $owner = [$actor, $number];
            if ($row['clinic'] === $clinic) {
                if ($selected !== null) {
                    return null;
                }
                $selected = $row;
            }
        }
        return $selected;
    }

    public function lookup(int $clinic, string $sender, array $identity = []): array
    {
        if (PHP_SAPI !== 'cli' || $clinic < 1) {
            return [];
        }
        $matches = ($this->approvals)($sender);
        if (!is_array($matches) || !($approval = self::selectApproval($clinic, $sender, $matches))) {
            return [];
        }
        $number = $approval['number'];
        $actor = $approval['actor'];

        // Include inactive and shared numbers in collision checks. Never infer
        // country prefixes, or transfer a binding to another account.
        $owners = $this->db->table('clinic_users cu')->select('cu.user_id, cu.status')
            ->join('users u', 'u.id = cu.user_id')->where('cu.clinic_id', $clinic)
            ->where("REGEXP_REPLACE(u.phone, '[^0-9]', '') =", $number)->get(2)->getResultArray();
        if (count($owners) !== 1 || (int) $owners[0]['user_id'] !== $actor || $owners[0]['status'] !== 'active') {
            return [];
        }
        foreach (['patients' => 'phone', 'patient_whatsapp' => 'wa_number'] as $table => $field) {
            $patient = $this->db->table($table)->select('id')->where('clinic_id', $clinic)->groupStart()
                ->where("REGEXP_REPLACE($field, '[^0-9]', '') =", $number);
            if ($table === 'patient_whatsapp') {
                foreach (['bsuid', 'parent_bsuid'] as $key) {
                    if (isset($identity[$key])) {
                        $patient->orWhere($key, $identity[$key]);
                    }
                }
            }
            if ($patient->groupEnd()->get(1)->getRowArray()) {
                return [];
            }
        }
        $subscription = (new ClinicSubscriptionModel($this->db))->withoutTenantScope()->getCurrentSubscription($clinic);
        $policy = $this->db->table('whatsapp_tenant_policies')->select('suspended')
            ->where('clinic_id', $clinic)->get(1)->getRowArray();
        if (!ClinicSubscriptionModel::evaluateStanding($subscription)['is_valid']
            || (string) ($policy['suspended'] ?? '') !== '0'
            || (new WhatsAppOptoutModel($this->db))->withoutTenantScope()
                ->blocksRecipient($clinic, null, ['wa_number' => $number] + $identity)) {
            return [];
        }
        $timezone = ClinicWorkflowFormatter::forClinic($this->db, $clinic)->timezone;
        $now = ($this->clock)()->setTimezone($timezone);
        return [[
            'actor' => $actor, 'clinic' => $clinic, 'sender_digest' => $sender, 'number' => $number,
            'clinicNow' => $now, 'patientMatches' => 0,
            'dailySummary' => fn(string $intent, string $locale) => in_array($intent, ['remaining','tomorrow'], true)
                ? ClinicAssistantReads::visits(new \App\Models\AppointmentModel($this->db), $clinic, $now, $intent, $locale === 'ar')
                : $this->summary($clinic, $now->format('Y-m-d'), $intent, $locale),
            'uniqueStaff' => true, 'activeMember' => true, 'clinicSelected' => true,
            'enabled' => $approval['enabled'] ?? false, 'entitled' => $approval['entitled'] ?? false,
            'canReceive' => $approval['canReceive'] ?? false,
        ]];
    }

    /** Called only by the isolated recorder after final staff and intent authorization. */
    private function summary(int $clinic, string $day, string $intent, string $locale): ?string
    {
        $ar = $locale === 'ar';
        if ($intent === 'schedule') {
            $count = (new \App\Models\AppointmentModel($this->db))->countAppointmentsOnDate($clinic, $day);
            return $ar
                ? "عدد مواعيد اليوم ($day) بكل الحالات هو $count. بنحسب كمان المواعيد اللي خلصت والملغيّة وحالات عدم الحضور."
                : "All bookings today ($day) · $count including completed visits, cancellations and no-shows.";
        }
        if (in_array($intent, ['received', 'cash'], true)) {
            $cashOnly = $intent === 'cash';
            $inflow = (new FinanceCashReadService($this->db))->dailyInflow($clinic, $day, $cashOnly);
            if ($inflow === null) {
                if ($cashOnly) {
                    return $ar ? 'ما قدرنا نتأكّد قديش استلمنا نقدي اليوم.' : 'Today’s cash receipts are unconfirmed.';
                }
                return $ar ? 'ما قدرنا نتأكّد من مجموع تحصيلات اليوم.' : 'Today’s total amount is unconfirmed.';
            }
            $amount = ProviderCurrencySummary::native($inflow['amount'], $inflow['currency']);
            $label = $ar
                ? ($cashOnly ? 'استلمنا نقدي اليوم' : 'تحصيلات اليوم بكل طرق الدفع')
                : ($cashOnly ? 'Cash received today' : 'Received today across all payment methods');
            return $ar
                ? "$label ($day) · $amount. حسبنا كمان اللي رجع من المورّدين وما خصمنا اللي دفعناه."
                : "$label ($day) · $amount. Includes supplier refunds. No outgoing payments deducted.";
        }
        return null;
    }
}
