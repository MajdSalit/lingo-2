<?php

namespace App\Http\Requests\Accountant;

use App\Models\CourseBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Opening a cohort. Body keys are camelCase, matching the contract and the `$data` shape
 * frozen on CourseBatchServiceInterface; responses stay snake_case.
 *
 * Two things the contract sends are deliberately NOT accepted as written: `status` (a new
 * cohort is always `active`; nothing in this phase moves it) and the batch `code`, which
 * is derived from the row id. Both would otherwise be a client-supplied value free to
 * disagree with the row behind it.
 *
 * The day codes are validated against `CourseBatch::DAY_NUMBERS`, NOT against
 * `App\Enums\DayOfWeek`: that enum holds 'Monday'-style names, and the contract sends
 * 'SUN'/'TUE'/'THU', so reusing it would reject every legal payload.
 */
class StoreCourseBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `courseId` may be an id or a course name, so it arrives as either a JSON number or
     * a JSON string. Normalised to a string here so `max:255` measures its length rather
     * than its value — an unnormalised integer id of 300 would fail a length rule that
     * was never about it — and so an array cannot slip past `string` into the resolver.
     */
    protected function prepareForValidation(): void
    {
        if (is_scalar($this->input('courseId'))) {
            $this->merge(['courseId' => (string) $this->input('courseId')]);
        }
    }

    public function rules(): array
    {
        return [
            // Either an integer id or the course's name (spec §4.2's "id or code" — the
            // `courses` table has no `code` column, so the name is the only textual
            // handle it offers). The type cannot be pinned; the length can.
            'courseId' => ['required', 'string', 'max:255'],
            // Optional, and must be the caller's own branch when sent — that is a 403
            // from the service, not a validation error, because it is an authorisation
            // rule (spec §4.1). Omitting it means "my branch", which is the only value it
            // may ever hold.
            'branchId' => ['nullable', 'integer', 'exists:branches,id'],
            // One of the two must resolve, and which one is the service's call: it tries
            // the id first and falls back to matching the name against `teachers`. A
            // request carrying neither is a 422 from there, because "at least one of
            // these two" is a rule about the pair rather than about either field.
            'instructorId' => ['nullable', 'integer', 'exists:teachers,id'],
            'instructorName' => ['nullable', 'string', 'max:255'],
            'startDate' => ['required', 'date'],
            'scheduleDays' => ['required', 'array', 'min:1'],
            // distinct because ['SUN','SUN'] is one weekday: the service deduplicates it
            // anyway, and refusing it here tells the caller their body said something
            // they did not mean.
            'scheduleDays.*' => ['required', 'string', 'distinct', Rule::in(array_keys(CourseBatch::DAY_NUMBERS))],
            // 365 is the service's own ceiling repeated: the column would take 65,535,
            // and the generator walks a day at a time, so an unbounded value is millions
            // of iterations and 131,000 rows out of one request.
            'totalSessions' => ['required', 'integer', 'min:1', 'max:365'],
            // The unsignedSmallInteger ceiling. Past it MySQL truncates and SQLite stores
            // the number whole, so the same request would open two different cohorts on
            // the two drivers.
            'maxCapacity' => ['required', 'integer', 'min:1', 'max:65535'],
        ];
    }
}
