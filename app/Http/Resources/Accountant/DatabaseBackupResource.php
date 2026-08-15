<?php

namespace App\Http\Resources\Accountant;

use App\Enums\BackupStatus;
use App\Models\DatabaseBackup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One backup attempt, successful or not.
 *
 * `error` is reported rather than hidden: the failures are half the value of this list,
 * and an accountant looking at a row that says `failed` is entitled to know why without
 * opening the server's log.
 *
 * `file_path` is a path on the `local` disk, not a URL, and there is deliberately no
 * download endpoint behind it — storage/app is not web-reachable, and a full data dump of
 * the institute is the last file that should be fetchable with a token. The path is here
 * so whoever restores it can find it on the server.
 *
 * `created_by_name` is assembled from first/middle/last — **`users` has no `name`
 * column**. The relation is loaded by SystemBackupService with the branch scope taken off
 * and withTrashed() on, because Employee carries BelongsToBranch and this list is
 * institute-wide: a backup taken by another branch's accountant would otherwise report no
 * author at all.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin DatabaseBackup
 */
class DatabaseBackupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'file_name' => $this->file_name,
            // Null while pending, and for good if the attempt failed — a non-null path
            // means a dump that exists.
            'file_path' => $this->file_path,
            'disk' => $this->disk,
            'file_size_bytes' => $this->file_size_bytes,
            // The model casts the column; the contract carries the string.
            'status' => $this->status instanceof BackupStatus ? $this->status->value : $this->status,
            'error' => $this->error,
            'table_count' => $this->table_count,
            'row_count' => $this->row_count,
            // Null = the scheduler, which does not exist yet (spec §7).
            'created_by' => $this->created_by,
            'created_by_name' => $this->createdBy?->user?->full_name ?: null,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
