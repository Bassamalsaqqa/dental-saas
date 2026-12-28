<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\StudioContext;
use App\Models\ClinicUserModel;

final class ClinicAssistantSession
{
    private const KEY = 'clinic_assistant';

    public static function enabled(): bool
    {
        return defined('ENVIRONMENT') && in_array(ENVIRONMENT, ['testing','development'], true)
            && env('assistant.synthetic', false) === true && session('global_mode') === false
            && !session('is_impersonating') && session('impersonated_clinic_id') === null;
    }

    public static function current(): ?array
    {
        if (!self::enabled()) return null;
        $clinic = (int)session('active_clinic_id');
        $permissions = new PermissionService();
        $binding = (new WhatsAppStaffSession(new \App\Libraries\IonAuth(), session(),
            new ClinicUserModel(), $permissions))->confirm($clinic)();
        if (!$binding) return null;
        $grants = $permissions->tenantGrants($binding['actor'], $clinic);
        return $grants ? $binding + ['grants'=>$grants,'marker'=>StudioContext::marker(), 'replay'=>StudioContext::membershipReplayMarker()] : null;
    }

    public static function allows(array $grants, string $intent): bool
    {
        $visits = isset($grants['appointments']['view']) || isset($grants['appointments']['read']);
        return match ($intent) {
            'remaining','tomorrow' => $visits,
            'book' => $visits && isset($grants['appointments']['create'], $grants['patients']['view']),
            'payment' => isset($grants['finance']['edit'], $grants['finance']['view'], $grants['patients']['view']),
            'report' => isset($grants['finance']['reports']),
            'stock' => isset($grants['inventory']['view']),
            'purchase' => isset($grants['inventory']['view'], $grants['inventory']['edit'], $grants['finance']['create']),
            'cancel','clarify' => true,
            default => false,
        };
    }

    /** Only a lookup identity survives a reload. It cannot be used to initiate a write. */
    public static function rememberAttempt(int $invoice, array $draft): void
    {
        $key = self::KEY.'_attempt_'.$draft['replay'];
        $prior = session()->getTempdata($key);
        if ($prior && !hash_equals($prior['token_hash'], hash('sha256', $draft['token']))) {
            throw new FinanceSettlementConflict('SETTLEMENT_STALE');
        }
        session()->setTempdata($key, [
            'invoice'=>$invoice, 'token_hash'=>hash('sha256',$draft['token']),
            'attempt'=>array_intersect_key($draft['wire'], ['request_key'=>true,'settlement_revision'=>true]),
        ], 3600);
    }

    public static function reconcile(array $context, mixed $acknowledged): ?array
    {
        $key = self::KEY.'_attempt_'.$context['replay'];
        $pending = session()->getTempdata($key);
        if (!$pending || !self::allows($context['grants'], 'payment')) return null;
        $invoice = $pending['invoice'];
        $path = base_url('finance/'.$invoice.'?review=payments');
        try {
            $receipt = (new FinanceSettlementRequestService(db_connect()))->reconcilePayment(
                $context['clinic'],$context['actor'],$invoice,$pending['attempt']
            );
            if ($receipt !== null) {
                // A recovered receipt has its own dismissal handle, separate from the original payment token.
                $dismiss = hash('sha256', 'receipt-ack:'.$pending['token_hash']);
                if (is_string($acknowledged) && (hash_equals($pending['token_hash'], hash('sha256', $acknowledged))
                    || hash_equals($dismiss, $acknowledged))) {
                    session()->removeTempdata($key);
                    return null;
                }
                return ['dismiss'=>$dismiss] + ($receipt === 0 ? ['text'=>lang('Assistant.settled'),'path'=>$path]
                    : ['text'=>lang('Assistant.receipt').' #'.$receipt,'path'=>$path.'#receipt-'.$receipt]);
            }
            // The locked invoice and request journal confirmed no commit. A fresh review is safe.
            session()->removeTempdata($key);
            return null;
        } catch (\Throwable) {
            // The ledger must be checked before another collection.
        }
        return ['text'=>lang('Assistant.unavailable'), 'path'=>$path.'#payment-history'];
    }

    public static function clear(): void
    {
        session()->removeTempdata(self::KEY);
    }

    public static function read(array $context, string $day): array
    {
        $raw = session()->getTempdata(self::KEY);
        if (!is_string($raw)) return [];
        try {
            $cipher = base64_decode($raw, true);
            $state = $cipher ? json_decode(service('encrypter')->decrypt($cipher), true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            $state = null;
        }
        if (!is_array($state) || ($state['marker'] ?? null) !== $context['marker']
            || ($state['replay'] ?? null) !== $context['replay'] || ($state['day'] ?? null) !== $day
            || !is_string($state['token'] ?? null) || !is_int($state['expires'] ?? null) || $state['expires'] <= time()) {
            self::clear();
            return [];
        }
        return $state;
    }

    public static function save(array $context, string $day, array $state): string
    {
        $token = bin2hex(random_bytes(24));
        $record = ['marker'=>$context['marker'],'replay'=>$context['replay'],'day'=>$day,'token'=>$token,'expires'=>time()+600] + $state;
        session()->setTempdata(self::KEY, base64_encode(service('encrypter')->encrypt(json_encode($record, JSON_THROW_ON_ERROR))), 600);
        return $token;
    }
}
