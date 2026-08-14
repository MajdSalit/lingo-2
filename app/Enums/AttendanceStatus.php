<?php

namespace App\Enums;

enum AttendanceStatus: string
{
    /** Booked but not yet held. Without this the table stored future sessions as absences. */
    case SCHEDULED = 'scheduled';
    case ATTENDED = 'attended';
    case ABSENT = 'absent';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
