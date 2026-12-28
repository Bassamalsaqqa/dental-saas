<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DomainException;

/** Session-only Studio exercise. No real patient, provider or queue access. */
final class PatientWhatsAppRehearsal
{
    private PatientWhatsAppSimulation $simulation;
    private string $stage = 'start';
    private string $language = 'ar';
    private string $purpose = 'appointment_reminder';
    private string $masked = '';
    private string $key = '';
    private int $revision = 1;
    private const SENDER = '0000001111';

    public function __construct(private readonly int $clinic, private readonly int $actor)
    {
        $this->simulation = new PatientWhatsAppSimulation([$clinic=>[
            'name'=>'Demo', 'manager'=>$actor, 'sender'=>self::SENDER, 'account'=>'demo',
            'reception'=>1, 'verified'=>true, 'subscribed'=>true, 'timezone'=>'UTC',
            'start'=>'08:00', 'end'=>'17:00', 'time_format'=>'24',
        ]], 1);
        $this->simulation->platform(1, false);
    }

    public function view(): array
    {
        return ['stage'=>$this->stage, 'language'=>$this->language, 'purpose'=>$this->purpose,
            'masked'=>$this->masked, 'revision'=>$this->revision, 'actions'=>$this->actions()];
    }

    private function actions(): array
    {
        return match ($this->stage) {
            'start' => ['connect'],
            'connected' => ['choose'],
            'review' => ['permit', 'back', 'withdraw', 'pause'],
            'queued' => ['send', 'reschedule', 'withdraw', 'pause'],
            'delivered', 'stale', 'paused' => ['withdraw', 'restart'],
            default => ['restart'],
        };
    }

    public function act(int $clinic, int $actor, array $input): void
    {
        $action = $input['action'] ?? '';
        if ($clinic !== $this->clinic || $actor !== $this->actor || $actor <= 0 || $clinic <= 0
            || ($input['revision'] ?? null) !== (string) $this->revision || !in_array($action, $this->actions(), true)) {
            throw new DomainException('STALE_REHEARSAL');
        }
        $now = new DateTimeImmutable('2026-12-28T09:00:00Z');
        $visit = ['id'=>1, 'clinic_id'=>$clinic, 'patient_id'=>1, 'appointment_date'=>'2026-12-28',
            'appointment_time'=>'10:00:00', 'status'=>'scheduled', 'schedule_revision'=>1];
        $patient = ['id'=>1, 'clinic_id'=>$clinic, 'number'=>'+0000000001', 'relationship'=>'self',
            'authority_verified'=>true, 'verified'=>true, 'revision'=>1, 'exclusive'=>true, 'disputed'=>false];
        $checks = ['entitled'=>true, 'plan_capacity'=>true, 'call_capacity'=>true, 'staffed'=>true,
            'sender_valid'=>true, 'templates'=>['demo'=>[$this->purpose=>[$this->language=>[
                'approved'=>true, 'version'=>1, 'name'=>$this->purpose . '_' . $this->language,
                'checked'=>$now, 'expires'=>$now->modify('+1 day'),
            ]]]]];
        switch ($action) {
            case 'restart':
                $this->simulation = (new self($clinic, $actor))->simulation;
                $this->stage = 'start';
                $this->masked = $this->key = '';
                break;
            case 'connect':
                $ticket = $this->simulation->begin($clinic, $actor, $now);
                $this->masked = $this->simulation->connect($clinic, $actor, $ticket, $now);
                $this->stage = 'connected';
                break;
            case 'back':
                $this->stage = 'connected';
                break;
            case 'choose':
                if (!in_array($input['language'] ?? null, ['en', 'ar'], true)
                    || !in_array($input['purpose'] ?? null, PatientWhatsAppSimulation::PURPOSES, true)) {
                    throw new DomainException('CHECK_PREFERENCES');
                }
                $this->language = $input['language'];
                $this->purpose = $input['purpose'];
                $this->simulation->preferences($clinic, $actor, [$this->purpose], 60);
                $this->stage = 'review';
                break;
            case 'permit':
                $this->simulation->consent($clinic, $actor, $patient, $this->purpose, $this->language,
                    'written', 'demo-1', $now);
                $this->key = $this->simulation->queue($clinic, $visit, $patient, $this->purpose, $now, $checks);
                $this->stage = 'queued';
                break;
            case 'pause':
                $this->simulation->preferences($clinic, $actor, [], 60);
                $this->stage = 'paused';
                break;
            case 'withdraw':
                $this->simulation->withdraw($clinic, $actor, $patient, $now);
                $this->stage = 'withdrawn';
                break;
            case 'reschedule':
            case 'send':
                if ($action === 'reschedule') {
                    $visit['schedule_revision']++;
                    $visit['appointment_time'] = '10:30:00';
                }
                $result = $this->simulation->dispatch($clinic, $this->key, $visit, $patient, $now, $checks,
                    static fn() => ['notification_status'=>'sent', 'provider_message_id'=>'demo-receipt']);
                $this->stage = $result === 'accepted'
                    ? $this->simulation->receipt($clinic, self::SENDER, $this->key, 'demo-receipt', 'delivered')
                    : 'stale';
                break;
        }
        ++$this->revision;
    }
}
