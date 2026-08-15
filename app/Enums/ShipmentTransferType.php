<?php

namespace App\Enums;

/**
 * Derived from the source and target branches' is_main_warehouse flags, never accepted
 * from the client.
 */
enum ShipmentTransferType: string
{
    case MAIN_TO_BRANCH = 'main_to_branch';
    case BRANCH_TO_MAIN = 'branch_to_main';
    case BRANCH_TO_BRANCH = 'branch_to_branch';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
