<?php

namespace App\Enums;

/**
 * database_backups.status. The row is inserted PENDING before the dump starts and settled
 * afterwards, so a process that dies mid-dump leaves a PENDING row rather than no trace.
 * FAILED rows keep their error: a backup log that records only successes cannot tell you
 * it stopped working.
 */
enum BackupStatus: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case FAILED = 'failed';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
