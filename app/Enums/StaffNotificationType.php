<?php

namespace App\Enums;

/**
 * The conditions this API detects for itself — a shelf crossing its minimum on a stock
 * movement, and a deliverable claim refused by the arrears gate — plus the one a person
 * writes.
 *
 * ANNOUNCEMENT is that one. v4 gave the feed a write endpoint (POST /notifications,
 * spec §2.1), and the column is cast to this enum on the model: a client-supplied type
 * outside the enum is a ValueError on the way back out, so a manual notification needs a
 * case of its own rather than borrowing `low_stock`, which would put an announcement in
 * front of anyone filtering the feed for shelves that need restocking. `type` is a plain
 * string column with no DB constraint, so this is a code-only change — the same one
 * TreasuryCategory took for SHIPPING. AccountantSchemaTest pins these values with
 * assertSame, so the assertion moves with the enum.
 */
enum StaffNotificationType: string
{
    case LOW_STOCK = 'low_stock';
    case UNPAID_STUDENT = 'unpaid_student';
    case ANNOUNCEMENT = 'announcement';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
