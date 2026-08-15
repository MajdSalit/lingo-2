<?php

namespace App\Enums;

/**
 * course_batches.status. A cohort is active from creation until its timetable has run
 * (completed) or it is called off (cancelled). No endpoint in this phase moves it — the
 * value is written once and read back — so there is no ladder to enforce yet.
 */
enum BatchStatus: string
{
    case ACTIVE = 'active';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
