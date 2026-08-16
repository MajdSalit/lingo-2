<?php

namespace App\Enums;

/**
 * What kind of hand-over an inventory_operations row records.
 *
 * SALE is the only one that may carry money; ISSUE hands stock over free (a teacher
 * collecting classroom materials) and RETURN brings it back. The direction of the stock
 * movement is derived from this, never accepted from the client.
 *
 * Distinct from InventoryAdjustmentType, which says why the ledger moved: one dispense
 * writes one row of each, and they answer different questions.
 */
enum InventoryTxType: string
{
    case SALE = 'sale';
    case ISSUE = 'issue';
    case RETURN = 'return';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
