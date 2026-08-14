<?php

namespace App\Enums;

enum InternationalExamRequestStatus: string
{
    case PENDING = 'pending';
    case ACCEPTED = 'accepted';
    case SUCCESS = 'success';
    case FAIL = 'fail';
    case RECEIVED = 'received';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
