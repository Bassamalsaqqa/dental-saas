<?php

namespace App\Services;

use App\Libraries\RecordRevision;

final class InventoryItemReview
{
    /** Both the catalogue and the item page can delete. The writer separately rejects all history. */
    public static function deletion(array $item): string
    {
        unset($item['creator_first_name'], $item['creator_last_name'], $item['latest_movement_id']);
        return RecordRevision::of('inventory-delete', $item);
    }

    /** Include every link that a preferred-supplier change could affect, independent of display order. */
    public static function revision(array $item, array $links): string
    {
        unset($item['creator_first_name'], $item['creator_last_name']);
        $terms = [];
        foreach ($links as $link) {
            unset($link['phone'], $link['email'], $link['whatsapp'], $link['contact_person']);
            $terms[] = RecordRevision::of('inventory-link', $link);
        }
        sort($terms, SORT_STRING);
        return RecordRevision::of('inventory-item', $item, $terms);
    }

    /** Never put stale fields back into a form carrying a new revision, including on language switch. */
    public static function recover(array $retry, string $revision): array
    {
        if (isset($retry['reviewMessage']) || !RecordRevision::matches($retry['reviewed'] ?? null, $revision)) {
            $retry['draft'] = $retry['errors'] = [];
            $retry['reviewMessage'] ??= 'Inventory.itemChanged';
        }
        return $retry;
    }
}
