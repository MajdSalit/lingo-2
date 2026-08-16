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
    // A counter sale or issue from POST /inventory/branch/{id}/dispense. Distinct from
    // STUDENT_CLAIM because a dispense recipient may be a teacher or an administrator, and
    // typing those as a student claim misstates the ledger for any report grouping by type.
    case DISPENSE = 'dispense';
    case DISPENSE_RETURN = 'dispense_return';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
