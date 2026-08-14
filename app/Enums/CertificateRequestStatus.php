<?php

namespace App\Enums;

enum CertificateRequestStatus: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case RECEIVED = 'received';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
