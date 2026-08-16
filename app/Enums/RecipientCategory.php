<?php

namespace App\Enums;

/**
 * Who took the stock. The reason a dispense could not reuse student_deliverables
 * (spec §2.4): only STUDENT resolves to a row, and the other two are named in free text.
 */
enum RecipientCategory: string
{
    case STUDENT = 'student';
    case TEACHER = 'teacher';
    case ADMIN = 'admin';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
