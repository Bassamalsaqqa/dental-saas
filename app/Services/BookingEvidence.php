<?php
declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** No posted currency, time zone or date range is trusted as historical evidence. */
final class BookingEvidence
{
    public function __construct(private BaseConnection $db) {}

    public function authorized(int $clinic, int $actor): bool
    {
        $access = new PermissionService($this->db);
        return $clinic > 0 && $actor > 0 && (int)session('active_clinic_id') === $clinic
            && (int)session('user_id') === $actor && $access->allowsClinicWork($actor, $clinic)
            && $access->hasPermission($actor, 'finance', 'view') && $access->hasPermission($actor, 'finance', 'edit')
            && ReceiptReplacement::manager($access, $actor);
    }

    public function preview(int $clinic, int $actor, int $id, bool $lock = false): array
    {
        if (!$this->authorized($clinic, $actor)) throw new \DomainException('Review denied.');
        $policy = config('FinanceCheckout')->bookingHistory[$clinic] ?? null;
        $read = function ($builder) use ($lock): array {
            $query = $this->db->query($builder->getCompiledSelect().($lock ? ' FOR UPDATE' : ''));
            if (!$query) throw new \RuntimeException('Evidence unavailable.');
            return $query->getResultArray();
        };
        $parent = $read($this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$id]))[0] ?? null;
        if (!$parent || !empty($parent['deleted_at']) || !in_array($parent['transaction_type'], ['invoice','payment','expense'], true)) {
            throw new \DomainException('Document unavailable.');
        }
        if (strtolower(trim($parent['expense_category'] ?? '')) === 'salaries') {
            $access = new PermissionService($this->db);
            if (!$access->maySeeTeamEarnings($actor) || !$access->maySeeTeamEarnings($actor, 'edit')) {
                throw new \DomainException('Document unavailable.');
            }
        }
        $payments = $read($this->db->table('finance_payments')->where(['clinic_id'=>$clinic,'finance_id'=>$id])->orderBy('id'));
        $settings = $read($this->db->table('settings')->where(['clinic_id'=>$clinic,'setting_key'=>'currency']));
        $events = $read($this->db->table('activity_logs')->where(['clinic_id'=>$clinic,'entity_type'=>'finance','entity_id'=>$id])
            ->whereIn('action', FinanceBookedCurrency::BOOKING_EVENTS)->orderBy('id'));
        // A private recovery manifest is always document-specific. A general interval
        // approved for patient documents must never authorize expense recovery.
        if (!$policy) $policy = self::manifest($clinic);
        if (is_array($policy) && (array_key_exists('documents', $policy) || $parent['transaction_type'] === 'expense')) {
            $pin = $policy['documents'][$id] ?? null;
            if (!is_string($pin) || !hash_equals($pin, self::fingerprint($parent, $payments, $settings, $events))) {
                $policy = null;
            }
        }
        if (!$policy) {
            // No timestamp conversions or historical inference without both source zones.
            return ['decision'=>'readOnly', 'events'=>$events] + BookingCurrencyReview::group(
                $clinic, [], null, null, $parent, $payments, [], $events
            );
        }
        $report = self::proposal($clinic, $actor, $policy, $parent, $payments, $settings, $events);
        $report['revision'] = hash('sha256', $report['revision'].\App\Libraries\StudioContext::marker());
        $report['events'] = $events;
        return $report;
    }

    private static function manifest(int $clinic): ?array
    {
        // Outside the hosted public_html tree. Never read an uploaded or posted path.
        $file = dirname(ROOTPATH, 2).'/.denta-booking-history.json';
        if (!is_file($file) || is_link($file) || (fileperms($file) & 0777) !== 0600
            || fileowner($file) !== fileowner(ROOTPATH) || filesize($file) > 65536) return null;
        $data = json_decode((string)file_get_contents($file), true, 12);
        $policy = $data[$clinic] ?? null;
        return is_array($policy) && is_array($policy['documents'] ?? null)
            && is_array($policy['ranges'] ?? null) ? $policy : null;
    }

    public static function fingerprint(array $parent, array $payments, array $settings, array $events): string
    {
        return hash('sha256', json_encode([$parent,$payments,$settings,$events], JSON_THROW_ON_ERROR));
    }

    public static function proposal(int $clinic, int $actor, array $policy, array $parent, array $payments,
        array $settings, array $events): array
    {
        foreach (['stored_zone','clinic_zone'] as $key) {
            if (!in_array($policy[$key] ?? null, \DateTimeZone::listIdentifiers(), true)) {
                throw new \DomainException('Missing historical time zone.');
            }
        }
        $report = BookingCurrencyReview::group($clinic, $policy['ranges'], new \DateTimeZone($policy['stored_zone']),
            new \DateTimeZone($policy['clinic_zone']), $parent, $payments, $settings, $events);
        $days = [$parent['transaction_date'] ?? null];
        if (!empty($parent['paid_date'])) $days[] = $parent['paid_date'];
        foreach ($payments as $payment) $days[] = $payment['payment_date'] ?? null;
        $report['days'] = array_unique(array_merge($days, array_column($report['rows'], 'booking_day')));
        foreach ($report['days'] as $day) {
            if (!is_string($day) || !ClinicSchedulingSettings::validDate($day)) $report['decision'] = 'unresolved';
        }
        $report['revision'] = hash('sha256', json_encode([$actor,$clinic,$policy,$parent,$payments,$settings,$events], JSON_THROW_ON_ERROR));
        return $report;
    }

    public function confirm(int $clinic, int $actor, int $id, string $revision, string $reason): void
    {
        $reason = trim($reason);
        if (!preg_match('/^[a-f0-9]{64}$/D', $revision) || $reason === '' || mb_strlen($reason) > 300) {
            throw new \DomainException('Invalid review.');
        }
        ClinicalWriteTransaction::run($this->db, function () use ($clinic,$actor,$id,$revision,$reason) {
            $guard = new TreasuryWriteGuard($this->db);
            $guard->lockClinicAndAuthorize($clinic, $actor, 'edit', true);
            $now = $guard->lockedNow($clinic);
            $report = $this->preview($clinic, $actor, $id, true);
            foreach ($report['events'] ?? [] as $event) {
                if ($event['action'] !== 'currency_evidence' || (int)$event['user_id'] !== $actor) continue;
                $prior = json_decode($event['metadata'], true);
                if (($prior['review_revision'] ?? null) !== $revision) continue;
                if (($prior['reason'] ?? null) !== $reason) throw new \DomainException('Changed retry.');
                return;
            }
            if (($report['decision'] ?? null) !== 'inferable' || !hash_equals($report['revision'], $revision)) {
                throw new \DomainException('Evidence changed.');
            }
            FinancePeriod::requireOpen($this->db, $clinic, $now->format('Y-m-d'), ...$report['days']);
            foreach ($report['rows'] as $row) {
                if ($row['status'] !== 'inferable') continue;
                $proof = ['review_revision'=>$revision,'reason'=>$reason,'booking_day'=>$row['booking_day'],
                    'booked_currency'=>'ILS','sources'=>$row['sources'],'stored_zone'=>$report['stored_zone'],
                    'clinic_zone'=>$report['clinic_zone'],'previous'=>$row,
                    'audit_context'=>['channel'=>'web','at'=>$now->format(DATE_ATOM),
                        'visit'=>session('is_impersonating') === true ? \App\Libraries\ImpersonationVisit::permissionScope() : null]];
                if ($row['receipt_id']) $proof['receipt_id'] = $row['receipt_id'];
                if (!$this->db->table('activity_logs')->insert(['clinic_id'=>$clinic,'user_id'=>$actor,
                    'entity_type'=>'finance','entity_id'=>$id,'action'=>'currency_evidence',
                    'description'=>'currency_evidence','ip_address'=>$guard->requestIp(),
                    'metadata'=>json_encode($proof, JSON_THROW_ON_ERROR),'created_at'=>$now->format('Y-m-d H:i:s'),
                    'updated_at'=>$now->format('Y-m-d H:i:s')])) {
                    throw new \RuntimeException('Evidence not saved.');
                }
            }
        }, true);
    }
}
