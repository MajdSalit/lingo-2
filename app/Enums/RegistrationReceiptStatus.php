<?php

namespace App\Enums;

/**
 * A registration receipt's lifecycle, which is its own and not the enrolment's:
 * pending → collected, or pending → cancelled. Both ends are terminal — money already
 * taken is un-taken with a reversing voucher, not by moving the receipt back.
 */
enum RegistrationReceiptStatus: string
{
    case PENDING = 'pending';
    case COLLECTED = 'collected';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
