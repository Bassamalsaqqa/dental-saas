<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\FinanceSettlementRequestService;

/** Tab navigation can lose an acknowledgement. Keep only server-issued identities in this session. */
final class SettlementReview
{
    private const INDEX = 'studio_settlement_reviews';
    private const REFUND_TARGETS = 'studio_settlement_refund_targets';
    private const REFUND_EVICTED = 'studio_settlement_refund_evicted';
    private const OPEN_DIALOGS = 32;
    private const MAX_REFUND_TARGETS = 128;

    private static function scope(int $id, string $operation): string
    {
        return StudioContext::marker() . ':' . $id . ':' . $operation;
    }

    private static function bindingKey(int $id, string $requestKey): string
    {
        return self::scope($id, 'refund') . ':' . $requestKey;
    }

    public static function rememberNonDocumentRefund(int $id, string $requestKey): void
    {
        self::rememberRefundTarget($id, $requestKey, -1);
    }

    public static function rememberUntargetedRefund(int $id, string $requestKey): void
    {
        self::rememberRefundTarget($id, $requestKey, null);
    }

    private static function rememberRefundTarget(int $id, string $requestKey, ?int $targetReceiptId): void
    {
        if ($requestKey === '') {
            return;
        }
        $targets = session(self::REFUND_TARGETS) ?? [];
        if (!is_array($targets)) {
            $targets = [];
        }
        $key = self::bindingKey($id, $requestKey);
        $bound = $targetReceiptId === -1 ? -1 : (($targetReceiptId !== null && $targetReceiptId > 0) ? $targetReceiptId : 0);
        if (array_key_exists($key, $targets) && is_int($targets[$key])) {
            // Preserve the original issued binding; never downgrade or overwrite it.
            $bound = $targets[$key];
            unset($targets[$key]);
        }
        $targets[$key] = $bound;
        if (count($targets) > self::MAX_REFUND_TARGETS) {
            $evicted = array_slice($targets, 0, count($targets) - self::MAX_REFUND_TARGETS, true);
            $targets = array_slice($targets, -self::MAX_REFUND_TARGETS, null, true);
            $evictedScopes = session(self::REFUND_EVICTED) ?? [];
            if (!is_array($evictedScopes)) {
                $evictedScopes = [];
            }
            $dirty = false;
            foreach ($evicted as $evictedKey => $evictedTarget) {
                if (is_int($evictedTarget) && $evictedTarget > 0) {
                    $pos = strrpos((string) $evictedKey, ':');
                    if ($pos !== false) {
                        $evictedScopes[substr((string) $evictedKey, 0, $pos)] = true;
                        $dirty = true;
                    }
                }
            }
            if ($dirty) {
                session()->set(self::REFUND_EVICTED, $evictedScopes);
            }
        }
        session()->set(self::REFUND_TARGETS, $targets);
    }

    public static function issue(FinanceSettlementRequestService $requests, int $clinic, int $actor,
        string $operation, int $id, string $review = '', ?int $targetReceiptId = null): array
    {
        $index = session(self::INDEX) ?? [];
        $scope = self::scope($id, $operation);
        $previous = $index[$scope] ?? null;
        if ($previous && $review !== '') {
            $receipt = $requests->recordedEntry($clinic, $actor, $operation, $id, $previous);
            if (hash_equals(self::reviewToken($previous, $receipt), $review)) {
                if ($receipt === null) {
                    // A delayed writer must still be checked under the parent lock.
                    $previous['reviewed'] = true;
                } else {
                    // Only an explicit request to start another entry releases this exact receipt.
                    $previous = null;
                }
            }
        }
        $targetChanged = $operation === 'refund' && $previous !== null && empty($previous['submitted'])
            && (($previous['target_receipt_id'] ?? null) !== $targetReceiptId);
        if ($targetChanged) {
            $previous = null;
        }
        $context = $requests->issue($clinic, $actor, $operation, [$id], $previous);
        $reusingSubmitted = !empty($index[$scope]['submitted']) && $index[$scope]['request_key'] === $context['request_key'];
        $boundTarget = $reusingSubmitted
            ? (isset($index[$scope]['target_receipt_id'])
                ? (int) $index[$scope]['target_receipt_id']
                : ($operation === 'refund' ? self::refundBinding($id, (string) $context['request_key'])['target_receipt_id'] : null))
            : $targetReceiptId;
        if ($operation === 'refund' && $boundTarget !== null && !isset($context['reversible'][$boundTarget])) {
            if (!$reusingSubmitted) {
                throw new \App\Services\FinanceSettlementConflict('SETTLEMENT_STALE');
            }
        }
        if ($operation === 'refund') {
            if ($boundTarget !== null) {
                $context['target_receipt_id'] = $boundTarget;
            }
            self::rememberRefundTarget($id, (string) $context['request_key'], $boundTarget);
        }
        unset($index[$scope]);
        $index[$scope] = self::identity($context, $reusingSubmitted, $boundTarget);
        $unused = array_filter($index, static fn(array $item) => empty($item['submitted']));
        $expired = array_slice($unused, 0, -self::OPEN_DIALOGS, true);
        session()->set(self::INDEX, array_diff_key($index, $expired));
        return $context;
    }

    private static function identity(array $context, bool $submitted, ?int $targetReceiptId = null): array
    {
        $row = [
            'request_key' => $context['request_key'],
            'settlement_revision' => $context['settlement_revision'],
            'submitted' => $submitted,
        ];
        if ($targetReceiptId !== null && $targetReceiptId > 0) {
            $row['target_receipt_id'] = $targetReceiptId;
        }
        return $row;
    }

    /**
     * Resolve the issued refund target binding for an exact request key.
     * Distinguishes targeted (>0), explicitly untargeted (0), and missing/expired.
     */
    public static function refundBinding(int $id, string $requestKey): array
    {
        if ($requestKey === '') {
            return ['status' => 'missing', 'target_receipt_id' => null];
        }
        $targets = session(self::REFUND_TARGETS);
        if (is_array($targets)) {
            $key = self::bindingKey($id, $requestKey);
            if (array_key_exists($key, $targets) && is_int($targets[$key])) {
                if ($targets[$key] > 0) {
                    return ['status' => 'targeted', 'target_receipt_id' => $targets[$key]];
                }
                if ($targets[$key] === 0) {
                    return ['status' => 'untargeted', 'target_receipt_id' => null];
                }
                if ($targets[$key] === -1) {
                    return ['status' => 'non_document', 'target_receipt_id' => null];
                }
            }
        }
        $entry = (session(self::INDEX) ?? [])[self::scope($id, 'refund')] ?? null;
        if (is_array($entry) && hash_equals((string) ($entry['request_key'] ?? ''), $requestKey)) {
            $target = $entry['target_receipt_id'] ?? null;
            if (is_int($target) && $target > 0) {
                return ['status' => 'targeted', 'target_receipt_id' => $target];
            }
            return ['status' => 'untargeted', 'target_receipt_id' => null];
        }
        $evictedScopes = session(self::REFUND_EVICTED);
        if (is_array($evictedScopes) && !empty($evictedScopes[self::scope($id, 'refund')])) {
            return ['status' => 'expired', 'target_receipt_id' => null];
        }
        return ['status' => 'missing', 'target_receipt_id' => null];
    }

    /** Return the server-bound target receipt ID for this exact issued attempt, if any. */
    public static function boundTarget(int $id, string $operation, string $requestKey): ?int
    {
        if ($requestKey === '') {
            return null;
        }
        if ($operation === 'refund') {
            return self::refundBinding($id, $requestKey)['target_receipt_id'];
        }
        $entry = (session(self::INDEX) ?? [])[self::scope($id, $operation)] ?? null;
        if (!is_array($entry) || !hash_equals((string) ($entry['request_key'] ?? ''), $requestKey)) {
            return null;
        }
        $target = $entry['target_receipt_id'] ?? null;
        return is_int($target) && $target > 0 ? $target : null;
    }

    /** Called after acceptance of the server claim, before the writer can post. */
    public static function submitted(int $id, string $operation, array $input, bool $document = false): void
    {
        $index = session(self::INDEX) ?? [];
        $scope = self::scope($id, $operation);
        // A long-open document may already have aged out of the unused dialog cache.
        if (!$document && ($index[$scope]['request_key'] ?? null) !== $input['request_key']) return;
        $existingTarget = null;
        if ($operation === 'refund') {
            $binding = self::refundBinding($id, (string) ($input['request_key'] ?? ''));
            if ($binding['status'] === 'targeted') {
                $existingTarget = $binding['target_receipt_id'];
            }
        } elseif (($index[$scope]['request_key'] ?? null) === ($input['request_key'] ?? null)) {
            $existingTarget = isset($index[$scope]['target_receipt_id']) ? (int) $index[$scope]['target_receipt_id'] : null;
        }
        $index[$scope] = self::identity($input, true, $existingTarget);
        session()->set(self::INDEX, $index);
    }

    private static function reviewToken(array $attempt, ?int $receipt): string
    {
        return hash('sha256', $attempt['request_key'] . ':' . ($receipt ?? 'pending'));
    }

    /** Rendering the ledger is never proof it reached the cashier. This is a read only. */
    public static function history(FinanceSettlementRequestService $requests, int $clinic, int $actor,
        int $id, array $payments, ?int $notice = null, bool $includeUnused = true): array
    {
        $index = session(self::INDEX) ?? [];
        $rows = array_column($payments, null, 'id');
        $results = [];
        foreach (['payment','refund'] as $operation) {
            $scope = self::scope($id, $operation);
            if (!isset($index[$scope]) || (!$includeUnused && empty($index[$scope]['submitted']))) continue;
            try {
                $receipt = $requests->recordedEntry($clinic, $actor, $operation, $id, $index[$scope]);
                if ($notice !== null && $receipt !== $notice) continue;
                if ($receipt === null) {
                    $results[$operation] = [
                        'message' => 'receiptUnmatched',
                        'token' => self::reviewToken($index[$scope], null),
                    ];
                    continue;
                }
                if ($receipt > 0 && ($rows[$receipt]['type'] ?? '') !== $operation) {
                    throw new \DomainException('Ledger and receipt disagree');
                }
                $results[$operation] = [
                    'message' => $receipt ? 'settlementReplay' : 'alreadyPaidNotice',
                    'receipt' => $receipt,
                    'token' => self::reviewToken($index[$scope], $receipt),
                ];
            } catch (\Throwable $error) {
                // No replacement key when an outcome cannot be verified.
                $results[$operation] = ['message' => 'receiptUnverified'];
            }
        }
        return $results;
    }
}
