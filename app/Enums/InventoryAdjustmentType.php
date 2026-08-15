<?php

namespace App\Enums;

/**
 * Why a stock movement happened.
 *
 * Only DAMAGE, LOSS and CORRECTION are client-settable through
 * POST /inventory/adjustments. The rest are written by the machinery that owns them —
 * accepting SHIPMENT_OUT from a request body would let a caller forge a dispatch that
 * no shipment ever made.
 */
enum InventoryAdjustmentType: string
{
    case DAMAGE = 'damage';
    case LOSS = 'loss';
    case CORRECTION = 'correction';
    case RECONCILIATION = 'reconciliation';
    case SHIPMENT_OUT = 'shipment_out';
    case SHIPMENT_IN = 'shipment_in';
    case STUDENT_CLAIM = 'student_claim';
    case STUDENT_RETURN = 'student_return';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
