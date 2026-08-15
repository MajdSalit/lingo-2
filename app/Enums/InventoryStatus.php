<?php

namespace App\Enums;

/**
 * Derived from inventory_stocks.quantity against min_quantity on every read and never
 * stored — a stored status is a second number that can disagree with the one it describes.
 */
enum InventoryStatus: string
{
    case IN_STOCK = 'in_stock';
    case LOW_STOCK = 'low_stock';
    case OUT_OF_STOCK = 'out_of_stock';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
