<?php

namespace App\Enums;

enum SessionRenewRequestStatus: string
{
    /** A student has asked; the admin has not yet set the session count or price. */
    case PENDING = 'pending';
    case ACCEPTED = 'accepted';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
