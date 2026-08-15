<?php

namespace App\Enums;

/**
 * staff_tasks.status. PUT /tasks/{id}/status is the only thing that moves it, and
 * COMPLETED is the transition that stamps completed_at.
 */
enum TaskStatus: string
{
    case PENDING = 'pending';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
