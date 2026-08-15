<?php

namespace App\Enums;

/**
 * The ladder is pending → in_transit → delivered. CANCELLED is reachable from PENDING and
 * IN_TRANSIT only; DELIVERED is terminal.
 */
enum ShipmentStatus: string
{
    case PENDING = 'pending';
    case IN_TRANSIT = 'in_transit';
    case DELIVERED = 'delivered';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
