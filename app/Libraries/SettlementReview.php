<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\FinanceSettlementRequestService;

/** Tab navigation can lose an acknowledgement. Keep only server-issued identities in this session. */
final class SettlementReview
{
    private const INDEX = 'studio_settlement_reviews';
    private const OPEN_DIALOGS = 32;

    private static function scope(int $id, string $operation): string
    {
        return StudioContext::marker() . ':' . $id . ':' . $operation;
    }

    public static function issue(FinanceSettlementRequestService $requests, int $clinic, int $actor,
        string $operation, int $id, string $review = ''): array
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
        $context = $requests->issue($clinic, $actor, $operation, [$id], $previous);
        $keep = !empty($index[$scope]['submitted']) && $index[$scope]['request_key'] === $context['request_key'];
        unset($index[$scope]);
        $index[$scope] = self::identity($context, $keep);
        $unused = array_filter($index, static fn(array $item) => empty($item['submitted']));
        $expired = array_slice($unused, 0, -self::OPEN_DIALOGS, true);
        session()->set(self::INDEX, array_diff_key($index, $expired));
        return $context;
    }

    private static function identity(array $context, bool $submitted): array
    {
        return [
            'request_key' => $context['request_key'],
            'settlement_revision' => $context['settlement_revision'],
            'submitted' => $submitted,
        ];
    }

    /** Called after acceptance of the server claim, before the writer can post. */
    public static function submitted(int $id, string $operation, array $input, bool $document = false): void
    {
        $index = session(self::INDEX) ?? [];
        $scope = self::scope($id, $operation);
        // A long-open document may already have aged out of the unused dialog cache.
        if (!$document && ($index[$scope]['request_key'] ?? null) !== $input['request_key']) return;
        $index[$scope] = self::identity($input, true);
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
