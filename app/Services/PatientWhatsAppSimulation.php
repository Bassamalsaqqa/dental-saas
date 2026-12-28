<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DomainException;

/**
 * Synthetic, single-writer rehearsal. No credentials, HTTP, live models or session.
 * The directory and current visit/contact snapshots come from the fixture, never form fields.
 */
final class PatientWhatsAppSimulation
{
    public const PURPOSES = ['appointment_confirmation', 'appointment_reminder'];
    private const HELD = ['PLATFORM_PAUSED', 'CLINIC_PAUSED', 'PURPOSE_PAUSED', 'REPLY_REVIEW', 'STAFFED'];
    private array $connections = [];
    private array $tickets = [];
    private array $permissions = [];
    private array $withdrawals = [];
    private array $jobs = [];
    private array $events = [];
    private array $clinicPauses = [];
    private bool $paused = true;

    public function __construct(private readonly array $directory, private readonly int $owner,
        private readonly ?PatientMessagingPermission $chart = null)
    {
    }

    private function manager(int $clinic, int $actor): void
    {
        if ($actor <= 0 || $clinic <= 0 || ($this->directory[$clinic]['manager'] ?? null) !== $actor) {
            throw new DomainException('MANAGER_REQUIRED');
        }
    }

    public function platform(int $actor, bool $pause): void
    {
        if ($actor <= 0 || $actor !== $this->owner) {
            throw new DomainException('OWNER_REQUIRED');
        }
        $this->paused = $pause;
        if ($pause) {
            foreach (array_keys($this->connections) as $clinic) {
                $this->hold($clinic, 'PLATFORM_PAUSED');
            }
        }
    }

    public function begin(int $clinic, int $actor, DateTimeImmutable $now): string
    {
        $this->manager($clinic, $actor);
        $ticket = bin2hex(random_bytes(16));
        $this->tickets[$clinic] = [$actor, $ticket, $now->modify('+5 minutes')];
        return $ticket;
    }

    public function connect(int $clinic, int $actor, string $ticket, DateTimeImmutable $now): string
    {
        $this->manager($clinic, $actor);
        [$initiator, $expected, $expiry] = $this->tickets[$clinic] ?? [null, '', null];
        if ($initiator !== $actor || !hash_equals($expected, $ticket) || $now >= $expiry) {
            throw new DomainException('AUTHORIZATION_EXPIRED');
        }
        unset($this->tickets[$clinic]);
        $asset = $this->directory[$clinic];
        if (empty($asset['account']) || empty($asset['sender']) || empty($asset['reception'])
            || ($asset['verified'] ?? null) !== true || ($asset['subscribed'] ?? null) !== true) {
            throw new DomainException('SETUP_REQUIRED');
        }
        foreach ($this->directory as $id => $candidate) {
            if ($id !== $clinic && ($candidate['sender'] ?? null) === $asset['sender']) {
                throw new DomainException('SENDER_CONFLICT');
            }
        }
        $this->hold($clinic, 'RECONNECTED');
        $this->connections[$clinic] = ['actor'=>$actor, 'connected'=>$now, 'purposes'=>[]];
        return '•••• ' . substr($asset['sender'], -4);
    }

    public function preferences(int $clinic, int $actor, array $purposes, int $minutes): void
    {
        $this->manager($clinic, $actor);
        if (!isset($this->connections[$clinic]) || array_diff($purposes, self::PURPOSES)
            || WhatsAppWorkflowService::reminderMinutes($minutes) !== $minutes) {
            throw new DomainException('CHECK_PREFERENCES');
        }
        foreach ($this->connections[$clinic]['purposes'] as $purpose) {
            if (!in_array($purpose, $purposes, true)) {
                $this->hold($clinic, 'PURPOSE_PAUSED', $purpose);
            }
        }
        $this->connections[$clinic]['purposes'] = $purposes;
        $this->connections[$clinic]['minutes'] = $minutes;
    }

    public function pauseClinic(int $clinic, int $actor, bool $pause): void
    {
        $this->manager($clinic, $actor);
        $this->clinicPauses[$clinic] = $pause;
        if ($pause) {
            $this->hold($clinic, 'CLINIC_PAUSED');
        }
    }

    private function hold(int $clinic, string $reason, ?string $purpose = null): void
    {
        foreach ($this->jobs[$clinic] ?? [] as $id => $job) {
            if ($job['status'] === 'queued' && ($purpose === null || $job['purpose'] === $purpose)) {
                $this->jobs[$clinic][$id]['status'] = $reason;
            }
        }
    }

    private function contact(array $patient, int $clinic): array
    {
        if (($patient['clinic_id'] ?? null) !== $clinic || !is_int($patient['id'] ?? null) || $patient['id'] <= 0
            || !preg_match('/^\+[0-9]{8,15}$/D', $patient['number'] ?? '')
            || ($patient['verified'] ?? null) !== true || ($patient['exclusive'] ?? null) !== true
            || ($patient['disputed'] ?? null) !== false || ($patient['revision'] ?? 0) <= 0
            || !in_array($patient['relationship'] ?? '', ['self', 'guardian'], true)
            || ($patient['authority_verified'] ?? null) !== true) {
            throw new DomainException('VERIFY_RECIPIENT');
        }
        if (isset($this->withdrawals[$clinic]['patient'][$patient['id']])
            || isset($this->withdrawals[$clinic]['number'][$patient['number']])) {
            throw new DomainException('WITHDRAWN');
        }
        $guardian = [];
        if ($patient['relationship'] === 'guardian') {
            // Chart permissions cover self-contact only. Synthetic evidence must identify
            // the actual representative and the current authority for this specific patient.
            $proof = $patient['guardian'] ?? [];
            if ($this->chart !== null || !is_int($proof['id'] ?? null) || $proof['id'] <= 0
                || ($proof['patient_id'] ?? null) !== $patient['id'] || ($proof['clinic_id'] ?? null) !== $clinic
                || ($proof['number'] ?? null) !== $patient['number'] || ($proof['verified'] ?? null) !== true
                || !is_int($proof['revision'] ?? null) || $proof['revision'] <= 0) {
                throw new DomainException('VERIFY_RECIPIENT');
            }
            $guardian = ['guardian_id'=>$proof['id'], 'authority_revision'=>$proof['revision']];
        }
        return $guardian + ['id'=>$patient['id'], 'number'=>$patient['number'], 'revision'=>$patient['revision'],
            'relationship'=>$patient['relationship']];
    }

    public function consent(int $clinic, int $actor, array $patient, string $purpose, string $language,
        string $method, string $notice, DateTimeImmutable $now): void
    {
        $this->manager($clinic, $actor);
        $identity = $this->contact($patient, $clinic);
        if (!in_array($purpose, self::PURPOSES, true) || !in_array($language, ['en', 'ar'], true)
            || !in_array($method, ['written', 'verbal'], true) || trim($notice) === '') {
            throw new DomainException('CONSENT_INCOMPLETE');
        }
        $this->permissions[$clinic][$patient['id']][$purpose][] =
            compact('identity', 'purpose', 'language', 'method', 'notice', 'now', 'actor');
    }

    public function withdraw(int $clinic, int $actor, array $patient, DateTimeImmutable $now): void
    {
        $this->manager($clinic, $actor);
        if (($patient['clinic_id'] ?? null) !== $clinic || ($patient['id'] ?? 0) <= 0 || empty($patient['number'])) {
            throw new DomainException('VERIFY_RECIPIENT');
        }
        $this->suppress($clinic, $patient['number'], $patient['id'], $actor, $now);
    }

    private function suppress(int $clinic, string $number, ?int $patient, int $actor, DateTimeImmutable $now): void
    {
        $record = compact('now', 'actor');
        $this->withdrawals[$clinic]['number'][$number] ??= $record;
        if ($patient !== null) {
            $this->withdrawals[$clinic]['patient'][$patient] ??= $record;
        }
        foreach ($this->permissions[$clinic] ?? [] as $id => $permissions) {
            foreach ($permissions as $history) {
                if (end($history)['identity']['number'] === $number) {
                    $this->withdrawals[$clinic]['patient'][$id] ??= $record;
                }
            }
        }
        foreach ($this->jobs[$clinic] ?? [] as $id => $job) {
            if ($job['number'] === $number) {
                $this->withdrawals[$clinic]['patient'][$job['patient']] ??= $record;
            }
            if (isset($this->withdrawals[$clinic]['patient'][$job['patient']])
                && in_array($job['status'], ['queued', ...self::HELD], true)) {
                $this->jobs[$clinic][$id]['status'] = 'WITHDRAWN';
            }
        }
    }

    private function sharedDestination(int $clinic, int $patient, string $number): bool
    {
        foreach ($this->permissions[$clinic] ?? [] as $id => $purposes) {
            foreach ($purposes as $grants) {
                if ($id !== $patient && end($grants)['identity']['number'] === $number) {
                    return true;
                }
            }
        }
        return false;
    }

    public function inbound(string $sender, string $event, string $from, string $text, DateTimeImmutable $now): array
    {
        if ($event === '' || !preg_match('/^\+[0-9]{8,15}$/D', $from)) {
            throw new DomainException('CHECK_EVENT');
        }
        $matches = array_filter(array_keys($this->connections),
            fn(int $id) => $this->directory[$id]['sender'] === $sender);
        if (count($matches) !== 1) {
            throw new DomainException('SENDER_CONFLICT');
        }
        $clinic = reset($matches);
        if (isset($this->events[$clinic][$event])) {
            return ['status'=>'duplicate'];
        }
        $stop = WhatsAppOptOutText::matches($text);
        if ($stop) {
            $this->suppress($clinic, $from, null, 0, $now);
        }
        // A number alone cannot identify a patient or authorize a visit change.
        $matches = array_filter($this->jobs[$clinic] ?? [], static fn(array $job) =>
            $job['number'] === $from && in_array($job['status'], ['accepted', 'delivered', 'read'], true));
        $uncertain = array_filter($this->jobs[$clinic] ?? [], static fn(array $job) =>
            $job['number'] === $from && $job['status'] === 'uncertain');
        $unique = !$stop && !$uncertain && count($matches) === 1
            && !$this->sharedDestination($clinic, reset($matches)['patient'], $from);
        if ($unique && $this->chart) {
            $unique = $this->chart->exclusiveRecipient($clinic, reset($matches)['patient'], $from);
        }
        $status = $stop ? 'withdrawn' : ($unique ? 'staff_review' : 'ambiguous');
        $route = ['clinic_id'=>$clinic, 'reception'=>$this->directory[$clinic]['reception'], 'status'=>$status];
        $this->events[$clinic][$event] = $route + ['number'=>$from, 'received'=>$now, 'resolved'=>null];
        if ($status === 'ambiguous') {
            foreach ($this->jobs[$clinic] ?? [] as $key => $job) {
                if ($job['number'] === $from && $job['status'] === 'queued') {
                    $this->jobs[$clinic][$key]['status'] = 'REPLY_REVIEW';
                }
            }
        }
        return $route;
    }

    private function reception(int $clinic, int $actor): void
    {
        if ($actor <= 0 || ($this->directory[$clinic]['reception'] ?? null) !== $actor) {
            throw new DomainException('RECEPTION_REQUIRED');
        }
    }

    /** No stored message bodies or guessed patient links. Available even during a sending pause. */
    public function followUps(int $clinic, int $actor): array
    {
        $this->reception($clinic, $actor);
        $open = [];
        foreach ($this->events[$clinic] ?? [] as $event => $row) {
            if ($row['resolved'] === null) {
                $open[$event] = ['status'=>$row['status'], 'received'=>$row['received'],
                    'masked'=>'•••• ' . substr($row['number'], -4)];
            }
        }
        return $open;
    }

    public function resolve(int $clinic, int $actor, string $event, bool $withdraw, DateTimeImmutable $now): void
    {
        $this->reception($clinic, $actor);
        $row = $this->events[$clinic][$event] ?? null;
        if (!$row || $row['resolved'] !== null || $now < $row['received']) {
            throw new DomainException('REPLY_UNAVAILABLE');
        }
        if ($withdraw) {
            $this->suppress($clinic, $row['number'], null, $actor, $now);
        }
        $this->events[$clinic][$event]['resolved'] = compact('actor', 'now', 'withdraw');
    }

    private function check(int $clinic, array $visit, array $patient, string $purpose,
        DateTimeImmutable $now, array $checks): array
    {
        if ($this->clinicPauses[$clinic] ?? false) {
            throw new DomainException('CLINIC_PAUSED');
        }
        if ($this->paused || !in_array($purpose, $this->connections[$clinic]['purposes'] ?? [], true)) {
            throw new DomainException('PURPOSE_PAUSED');
        }
        foreach (['entitled', 'plan_capacity', 'call_capacity', 'staffed', 'sender_valid'] as $key) {
            if (($checks[$key] ?? null) !== true) {
                throw new DomainException(strtoupper($key));
            }
        }
        $identity = $this->contact($patient, $clinic);
        foreach ($this->events[$clinic] ?? [] as $row) {
            if ($row['number'] === $identity['number'] && $row['resolved'] === null && $row['status'] === 'ambiguous') {
                throw new DomainException('REPLY_REVIEW');
            }
        }
        if ($this->sharedDestination($clinic, $identity['id'], $identity['number'])) {
            throw new DomainException('VERIFY_RECIPIENT');
        }
        if ($this->chart) {
            $permission = $this->chart->authorization($clinic, $identity, $purpose);
            $revision = $permission['revision'];
        } else {
            $history = $this->permissions[$clinic][$patient['id']][$purpose] ?? [];
            $permission = end($history);
            if (!$permission || $permission['identity'] !== $identity || $permission['now'] > $now) {
                throw new DomainException('CONSENT_REQUIRED');
            }
            $revision = count($history);
        }
        $asset = $this->directory[$clinic];
        $language = $permission['language'];
        $template = $checks['templates'][$asset['account']][$purpose][$language] ?? [];
        if (($template['approved'] ?? null) !== true || empty($template['name']) || empty($template['version'])
            || !($template['checked'] ?? null) instanceof DateTimeImmutable || $template['checked'] > $now
            || !($template['expires'] ?? null) instanceof DateTimeImmutable || $template['expires'] <= $now) {
            throw new DomainException('TEMPLATE_REQUIRED');
        }
        $formatter = new ClinicWorkflowFormatter($asset);
        $local = $now->setTimezone($formatter->timezone)->format('H:i');
        if ($local < $asset['start'] || $local >= $asset['end']) {
            throw new DomainException('QUIET_HOURS');
        }
        if (($visit['id'] ?? 0) <= 0 || !isset($visit['appointment_date'], $visit['appointment_time'])) {
            throw new DomainException('STALE_VISIT');
        }
        $key = ClinicWorkflowClaimService::scheduleKey($purpose, $visit);
        $note = ['clinic_id'=>$clinic, 'recipient_type'=>'patient', 'recipient_id'=>$patient['id']];
        $payload = ['workflow_trigger'=>$purpose, 'workflow_key'=>$key];
        if (!ClinicWorkflowClaimService::sourceMatches($note, $payload, $visit, $patient, $clinic,
            $formatter, $now, $this->connections[$clinic]['minutes'])
            || $formatter->instant($visit['appointment_date'], $visit['appointment_time']) <= $now) {
            throw new DomainException('STALE_VISIT');
        }
        $vars = $formatter->appointmentVars([], $visit, ['clinic_name'=>$asset['name']]);
        $components = WorkflowTemplatePayload::components(
            ['body_param_keys'=>['clinic_name', 'appointment_date', 'appointment_time']], $vars);
        return $payload + ['template_name'=>$template['name'], 'template_language'=>$language,
            'template_components'=>$components, 'version'=>$template['version'], 'permission'=>$revision];
    }

    public function queue(int $clinic, array $visit, array $patient, string $purpose, DateTimeImmutable $now, array $checks): string
    {
        $payload = $this->check($clinic, $visit, $patient, $purpose, $now, $checks);
        $key = $payload['workflow_key'];
        if (isset($this->jobs[$clinic][$key])) {
            throw new DomainException('DUPLICATE');
        }
        $this->jobs[$clinic][$key] = ['status'=>'queued', 'patient'=>$patient['id'], 'purpose'=>$purpose,
            'number'=>$patient['number'], 'payload'=>$payload, 'queued'=>$now, 'attempts'=>0];
        return $key;
    }

    /** Only a manager can release one reviewed, still-current job. Never reset attempt history. */
    public function resume(int $clinic, int $actor, string $key, array $visit, array $patient,
        DateTimeImmutable $now, array $checks): void
    {
        $this->manager($clinic, $actor);
        $job = $this->jobs[$clinic][$key] ?? null;
        if (!$job || !in_array($job['status'], self::HELD, true) || $now < $job['queued']) {
            throw new DomainException('JOB_NOT_HELD');
        }
        $this->revalidate($clinic, $job, $visit, $patient, $now, $checks);
        $this->jobs[$clinic][$key]['status'] = 'queued';
    }

    private function revalidate(int $clinic, array $job, array $visit, array $patient,
        DateTimeImmutable $now, array $checks): array
    {
        $payload = $this->check($clinic, $visit, $patient, $job['purpose'], $now, $checks);
        if ($job['patient'] !== $patient['id'] || $job['number'] !== $patient['number'] || $job['payload'] !== $payload) {
            throw new DomainException('STALE_VISIT_OR_AUTHORITY');
        }
        return $payload;
    }

    /** The isolated runner owns its fake driver and reloads source evidence on each attempt. */
    public function dispatch(int $clinic, string $key, array $visit, array $patient, DateTimeImmutable $now,
        array $checks, \Closure $simulate): string
    {
        if (!isset($this->jobs[$clinic][$key])) {
            throw new DomainException('JOB_MISSING');
        }
        $job =& $this->jobs[$clinic][$key];
        if ($job['status'] !== 'queued' || ($job['retry'] ?? $job['queued']) > $now) {
            return $job['status'];
        }
        try {
            $payload = $this->revalidate($clinic, $job, $visit, $patient, $now, $checks);
        } catch (DomainException $e) {
            return $job['status'] = $e->getMessage();
        }
        ++$job['attempts'];
        $job['status'] = 'uncertain';
        try {
            $destination = ['id'=>$job['patient'], 'number'=>$job['number']];
            $result = $simulate($clinic, $this->directory[$clinic]['sender'], $destination, $payload);
        } catch (\Throwable) {
            return 'uncertain';
        }
        if (($result['error_code'] ?? '') === '131056' && $job['attempts'] < 3) {
            $job['retry'] = $now->modify('+60 seconds');
            return $job['status'] = 'queued';
        }
        if (($result['notification_status'] ?? '') === 'sent' && !empty($result['provider_message_id'])) {
            $job['receipt'] = $result['provider_message_id'];
            return $job['status'] = 'accepted';
        }
        return $job['status'] = ($result['error_code'] ?? '') === 'WA_OUTCOME_UNKNOWN' ? 'uncertain' : 'failed';
    }

    public function receipt(int $clinic, string $sender, string $key, string $receipt, string $status): string
    {
        $job = $this->jobs[$clinic][$key] ?? [];
        if (($job['receipt'] ?? null) !== $receipt || $this->directory[$clinic]['sender'] !== $sender) {
            throw new DomainException('RECEIPT_MISMATCH');
        }
        $rank = ['accepted'=>1, 'failed'=>2, 'delivered'=>3, 'read'=>4];
        if (($rank[$status] ?? 0) > $rank[$job['status']]) {
            $this->jobs[$clinic][$key]['status'] = $status;
        }
        return $this->jobs[$clinic][$key]['status'];
    }
}
