<?php

namespace App\Enums;

/**
 * staff_tasks.priority, declared low to high. This API only ever reads it: tasks
 * originate in another role's API, and there is no POST /tasks in the contract.
 */
enum TaskPriority: string
{
    case LOW = 'low';
    case MEDIUM = 'medium';
    case HIGH = 'high';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
