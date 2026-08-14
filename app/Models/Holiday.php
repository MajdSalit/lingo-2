<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    use BelongsToBranch, HasFactory;

    // branch_id is NULLABLE here: a null row is an institute-wide holiday. The trait's
    // `where branch_id = X` excludes NULL, so any query that needs global holidays must
    // call withoutGlobalScopes() and filter by hand (see StudentSessionService).
    protected $fillable = ['branch_id', 'holiday_name', 'start_date', 'end_date', 'description'];
}
