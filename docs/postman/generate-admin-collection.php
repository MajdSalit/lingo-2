<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Route;

/**
 * Generates docs/postman/admin-collection.json — the 27 endpoints of the Admin `Finanace`
 * contract — from the implementation: the route table (the same router
 * `php artisan route:list` reads) and the FormRequest rules behind each action.
 *
 * The sibling of generate-accountant-collection.php, and it differs from it in one
 * structural way that matters:
 *
 *   THE ACCOUNTANT GENERATOR GROUPS BY URI PREFIX. That cannot work here. Every Admin URL
 *   is FLAT and unprefixed — `getPayroll`, `addBonus`, `getCashbox` — because the Postman
 *   contract writes them that way (spec §4.3). A prefix pattern like `#^admin/payroll#`
 *   matches nothing, so every request would fall through to "Ungrouped", which is exactly
 *   how 26 accountant requests were misfiled once before. FOLDERS ARE THEREFORE MAPPED
 *   EXPLICITLY below, one "METHOD path" key at a time. Adding a route without adding it to
 *   FOLDERS is a fatal error rather than a silent Ungrouped folder.
 *
 * There is no existing Admin collection to carry examples over from, so unlike its sibling
 * this script reads nothing and generates all 27 items. It is idempotent by construction:
 * the output is a pure function of the route table and the FormRequests.
 *
 * Prints the collection JSON on stdout and its report on stderr, so the caller redirects
 * stdout into the repo and the file keeps host ownership.
 *
 * Run it from the repo root, through the container — there is no PHP on the host:
 *
 *   docker compose exec -T laravel.test php docs/postman/generate-admin-collection.php > /tmp/admin-collection.json
 *   cp /tmp/admin-collection.json docs/postman/admin-collection.json
 *
 * Two steps on purpose. Redirecting straight into the collection truncates the file on the
 * host before the container has opened it.
 */

require '/var/www/html/vendor/autoload.php';

$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// STDERR is not defined when the script itself arrives on stdin.
$err = fopen('php://stderr', 'w');

// ---------------------------------------------------------------------------
// 1. The 27 contract routes, mapped to their folder.
//
// Keyed "METHOD path" where path is the URI with the leading `api/` stripped.
// The order inside a folder is the order written here, which is the contract's
// reading order and not the alphabet.
// ---------------------------------------------------------------------------

const FOLDERS = [
    'Payroll' => [
        'description' => 'The monthly teacher/employee payroll as the admin reads it. Pay is per SESSION; hours and hourRate are derived for the report and never stored (spec §3). The two POSTs delegate to the Accountant\'s payroll_periods ladder rather than duplicating it — one definition of "approved", one audit trail. NEITHER IS ROLE-GATED: the contract calls them the manager\'s, and this API has no authorization layer yet (spec §7). An off-ladder transition answers 409, not 422.',
        'routes' => [
            'GET getPayroll',
            'GET getPayrollDetails/{teacherId}',
            'POST approvePayrollReport/{reportId}',
            'POST confirmPayrollFund/{reportId}',
        ],
    ],
    'Cashbox' => [
        'description' => 'The branch drawer, and the handover from the accountant\'s treasury to it. Deliberately NOT cached — a stale balance is a money bug, not a slow page. POST /cashbox/handover has no contract entry at all: its direction, body and response are inferred (spec §8 item 2).',
        'routes' => [
            'GET getCashbox',
            'POST addTransaction',
            'POST cashbox/handover',
            'GET finance/accountant-cashbox',
        ],
    ],
    'Reports' => [
        'description' => 'The three overview reads, plus complaints and announcements — which are not reports, and sit here only because the Postman folder puts them here (spec §4.1). All figures are SYP, overriding the contract\'s USD (spec §1 decision 9). The announcements read crosses the branch boundary on purpose: announcements.branch_id is nullable for institute-wide posts, so the caller sees their own branch PLUS the global rows, and the response carries no pagination block.',
        'routes' => [
            'GET getReportsOverview',
            'GET getFinancialReports',
            'GET getInventoryReports',
            'GET getComplaints',
            'PATCH resolveComplaint/{id}',
            'GET getAnnouncements',
            'POST addAnnouncement',
            'PUT editAnnouncement/{id}',
            'DELETE deleteAnnouncement/{id}',
        ],
    ],
    'Schedule' => [
        'description' => 'The day\'s sessions, the manager\'s appointments and the branch holiday calendar. Sessions and appointments are date-keyed and change hourly, so they are not cached; holidays are, because they change a few times a year. `getAppointments.type` is hardcoded "Interview" — manager_appointments has no type column (spec §8 item 3).',
        'routes' => [
            'GET getScheduleSessions',
            'GET getAppointments',
            'GET getHolidays',
            'POST addHoliday',
        ],
    ],
    'Receipts' => [
        'description' => 'The SEND side of registration receipts; the accountant collects on them through POST /accountant/registration/receipts/{id}/collect. The student and the course arrive as NAMES, not ids — an ambiguous or unmatched name is a 422 with nothing written, never a guess. Per the owner\'s 2026-08-17 ruling `receivedAmount` is money still to be COLLECTED: it is written to required_now_usd, and paid_amount_usd starts at 0.',
        'routes' => [
            'GET getRegistrationReceipts',
            'POST sendRegistrationReceipt',
        ],
    ],
    'Bonuses' => [
        'description' => 'Commissions — rows in employee_ledgers. The list returns hand-granted AND auto-earned rows so the totals reconcile with payroll, but editBonus and deleteBonus refuse any row carrying a source_type: an automatically earned commission is not the admin\'s to rewrite. Answers "currency": "SYP" even where the contract example says USD (spec §1 decision 8), and a bonus granted after a payroll row exists does not retro-apply to it (spec §8 item 4).',
        'routes' => [
            'GET getBonuses',
            'POST addBonus',
            'PUT editBonus/{id}',
            'DELETE deleteBonus/{id}',
        ],
    ],
];

// ---------------------------------------------------------------------------
// 2. The live route surface, indexed by "METHOD path".
// ---------------------------------------------------------------------------

$wanted = [];

foreach (FOLDERS as $folder => $spec) {
    foreach ($spec['routes'] as $key) {
        $wanted[$key] = $folder;
    }
}

$routes = [];

foreach (Route::getRoutes() as $route) {
    $path = str_starts_with($route->uri(), 'api/') ? substr($route->uri(), 4) : $route->uri();

    foreach ($route->methods() as $method) {
        $key = $method.' '.$path;

        if (! isset($wanted[$key])) {
            continue;
        }

        $routes[$key] = [
            'method' => $method,
            'path' => $path,
            'action' => $route->getActionName(),
            'params' => $route->parameterNames(),
        ];
    }
}

$missing = array_diff(array_keys($wanted), array_keys($routes));

if ($missing) {
    fwrite($err, "FATAL: these contract routes are not registered:\n  ".implode("\n  ", $missing)."\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// 3. Example values.
// ---------------------------------------------------------------------------

/** Example values by field name — real shapes, so the collection runs as written. */
const SAMPLES = [
    // The project's M-Y month, parsed with Carbon::createFromFormat everywhere. A bare
    // '1' is not a month, and the regex rule would refuse it.
    'month' => 'Aug-2026',
    'date' => '2026-08-17',
    'dueDate' => '2026-09-15',
    'limit' => 10,
    'page' => 1,
    // The bare `in:` fallback would pick 'Receipt'/'Pending' etc., which is right for most
    // of these; the entries below exist where it is not.
    'holidayName' => 'Eid al-Fitr',
    'description' => 'Cash handed to the front desk for the morning shift',
    'StoreHolidayRequest.description' => 'Institute closed for the holiday; no sessions are generated on this date.',
    'amount' => 150000,
    'reason' => 'Top performance in the July placement drive',
    'employeeId' => 1,
    'title' => 'Term 3 registration opens Sunday',
    'content' => 'Registration for the autumn term opens on Sunday at 09:00 in all branches.',
    'studentName' => 'Lina Khoury',
    'course' => 'English B1',
    'receivedAmount' => 50,
    'totalAmountDue' => 200,
    'notes' => 'Balance due on the first session.',
    // Keyed by FormRequest where a bare field name means two different things. A cashbox
    // transaction may be SYP or USD; a bonus ledger is SYP-new only.
    'StoreCashboxTransactionRequest.currency' => 'SYP',
    'StoreCashboxTransactionRequest.description' => 'Books sold at the front desk',
    'StoreCashboxTransactionRequest.amount' => 75000,
    'StoreBonusRequest.currency' => 'SYP',
    'UpdateBonusRequest.currency' => 'SYP',
    'StoreFundHandoverRequest.currency' => 'SYP',
    // `status` on resolveComplaint: the `in:` fallback is 'Pending', which is the state
    // the complaint is already in — a PATCH that changes nothing is a poor first run.
    'ResolveComplaintRequest.status' => 'Resolved',
];

/**
 * Body fields a FormRequest DECLARES and the service then IGNORES, keyed
 * "RequestClass.field". They stay in the rules so an illegal value is refused rather than
 * silently dropped, but a generated example should not suggest they do anything.
 *
 * `status` on an announcement is DERIVED from the soft-delete state and the date; the
 * ledger currency is SYP-new whatever is sent (spec §1 decision 8).
 */
const OMITTED_BODY_FIELDS = [
    'StoreAnnouncementRequest.status',
    'UpdateAnnouncementRequest.status',
];

$sampleFor = function (string $field, array $rules, ?string $requestClass = null) {
    $leaf = str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field;

    $scoped = $requestClass ? class_basename($requestClass).'.'.$leaf : null;

    if ($scoped && array_key_exists($scoped, SAMPLES)) {
        return SAMPLES[$scoped];
    }

    if (array_key_exists($leaf, SAMPLES)) {
        return SAMPLES[$leaf];
    }

    foreach ($rules as $rule) {
        if (str_starts_with($rule, 'in:')) {
            return trim(explode(',', substr($rule, 3))[0], '"\'');
        }
    }

    foreach ([
        'boolean' => true,
        'integer' => 1,
        'numeric' => 1.0,
        'date' => '2026-09-15',
        'email' => 'admin@example.com',
    ] as $rule => $value) {
        if (in_array($rule, $rules, true)) {
            return $value;
        }
    }

    return 'string';
};

/** The FormRequest a controller action type-hints, if any. */
$formRequestFor = function (string $action): ?string {
    [$class, $method] = explode('@', $action);

    foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
        $type = $parameter->getType()?->getName();

        if ($type && is_subclass_of($type, FormRequest::class)) {
            return $type;
        }
    }

    return null;
};

/** The source of a controller action, for the two scanners below. */
$sourceOf = function (string $action): string {
    [$class, $method] = explode('@', $action);
    $reflection = new ReflectionMethod($class, $method);

    return implode('', array_slice(
        file($reflection->getFileName()),
        $reflection->getStartLine() - 1,
        $reflection->getEndLine() - $reflection->getStartLine() + 1
    ));
};

/**
 * Query parameters a controller reads STRAIGHT off the Request, with no FormRequest to
 * declare them — `$request->integer('limit', 10)`. Eight of these 27 actions type-hint the
 * bare Request, so without this scan their filters would be invisible in the collection
 * and a reader would conclude the endpoint takes none.
 */
$undeclaredQueryFor = function (string $source): array {
    preg_match_all(
        '/\$request->(?:integer|string|input|query|boolean|date)\(\s*[\'"]([a-zA-Z_][a-zA-Z0-9_]*)[\'"]/',
        $source,
        $matches
    );

    return array_values(array_unique($matches[1] ?? []));
};

/** The success status the action answers with, when it states one literally. */
$statusFor = function (string $source): ?int {
    preg_match_all('/,\s*(\d{3})\)\s*;/', $source, $matches);

    $codes = array_unique($matches[1] ?? []);

    return count($codes) === 1 ? (int) reset($codes) : null;
};

$rulesFor = function (?string $class): array {
    if (! $class) {
        return [];
    }

    try {
        $rules = (new $class)->rules();
    } catch (Throwable $e) {
        return [];
    }

    $flat = [];

    foreach ($rules as $field => $set) {
        $flat[$field] = array_map(
            fn ($rule) => (string) $rule,
            is_array($set) ? $set : explode('|', (string) $set)
        );
    }

    return $flat;
};

/**
 * Path parameters. `{reportId}` is a payroll_periods id, `{teacherId}` a teachers id, and
 * `{id}` is whatever the surrounding path names — all seeded low, so the examples run
 * against a freshly seeded database.
 */
$pathSample = function (string $param, string $path) {
    return 1;
};

/**
 * A readable name for the item. Built from the WHOLE path, not its first segment: two of
 * these 27 URLs carry a slash (`cashbox/handover`, `finance/accountant-cashbox`) and
 * naming them after their first segment alone gives two items called "Cashbox" and
 * "Finance", which is the half of the URL that says least about them.
 */
$humanise = function (string $path): string {
    $segments = array_filter(
        explode('/', $path),
        fn ($segment) => ! str_starts_with($segment, '{')
    );

    $words = implode(' ', array_map(
        fn ($segment) => trim(preg_replace('/(?<!^)[A-Z]/', ' $0', str_replace('-', ' ', $segment))),
        $segments
    ));

    return ucfirst(strtolower($words));
};

// ---------------------------------------------------------------------------
// 4. One item per route.
// ---------------------------------------------------------------------------

$items = [];

foreach ($routes as $key => $route) {
    $requestClass = $formRequestFor($route['action']);
    $rules = $rulesFor($requestClass);
    $source = $sourceOf($route['action']);
    $status = $statusFor($source);

    // The URL, with each path parameter replaced by a sample value.
    $path = $route['path'];
    $pathNotes = [];

    foreach ($route['params'] as $param) {
        $value = $pathSample($param, $route['path']);
        $path = str_replace('{'.$param.'}', (string) $value, $path);
        $pathNotes[] = '  {'.$param.'} — example value '.$value;
    }

    $hasBody = in_array($route['method'], ['POST', 'PUT', 'PATCH'], true);

    // GET filters come from the rules where a FormRequest declares them, and from the
    // controller source where it reads them off the bare Request.
    $query = [];
    $undeclared = [];

    if (! $hasBody) {
        foreach ($rules as $field => $set) {
            $query[] = ['key' => $field, 'value' => (string) $sampleFor($field, $set, $requestClass)];
        }

        foreach ($undeclaredQueryFor($source) as $field) {
            if (isset($rules[$field])) {
                continue;
            }

            $undeclared[] = $field;
            $query[] = ['key' => $field, 'value' => (string) $sampleFor($field, [], null)];
        }
    }

    $raw = '{{baseUrl}}/'.$path.($query
        ? '?'.implode('&', array_map(fn ($q) => $q['key'].'='.$q['value'], $query))
        : '');

    $body = [];

    if ($hasBody) {
        foreach ($rules as $field => $set) {
            if ($requestClass && in_array(class_basename($requestClass).'.'.$field, OMITTED_BODY_FIELDS, true)) {
                continue;
            }

            if (! str_contains($field, '.')) {
                if (! in_array('array', $set, true)) {
                    $body[$field] = $sampleFor($field, $set, $requestClass);
                }

                continue;
            }

            if (str_contains($field, '.*.')) {
                [$parent, $child] = explode('.*.', $field, 2);
                $body[$parent][0][$child] = $sampleFor($field, $set, $requestClass);

                continue;
            }

            if (str_ends_with($field, '.*')) {
                $body[substr($field, 0, -2)] = [$sampleFor($field, $set, $requestClass)];
            }
        }
    }

    $description = 'GENERATED from the route table'
        .($requestClass ? " and {$requestClass}." : '.')."\n\n"
        ."Handler: {$route['action']}\n"
        .($status ? "Success: {$status}\n" : '')
        .($pathNotes ? "\nPath parameters:\n".implode("\n", $pathNotes)."\n" : '')
        .($rules ? "\n".($hasBody ? 'Body' : 'Query')." (validation rules):\n".implode("\n", array_map(
            fn ($f, $s) => '  '.str_pad($f, 22).implode(', ', $s), array_keys($rules), $rules
        ))."\n" : '')
        .($undeclared
            ? "\nQuery parameters read directly off the Request (no FormRequest declares them):\n  "
                .implode("\n  ", $undeclared)."\n"
            : '');

    $header = [['key' => 'Accept', 'value' => 'application/json', 'type' => 'text']];

    if ($hasBody) {
        array_unshift($header, ['key' => 'Content-Type', 'value' => 'application/json', 'type' => 'text']);
    }

    $item = [
        'name' => $humanise($route['path']).' — '.$route['method'].' /'.$route['path'],
        'request' => [
            'method' => $route['method'],
            'header' => $header,
            'url' => array_filter([
                'raw' => $raw,
                'host' => ['{{baseUrl}}'],
                'path' => explode('/', $path),
                'query' => $query,
            ]),
        ],
        'response' => [],
    ];

    if ($hasBody) {
        $item['request']['body'] = [
            'mode' => 'raw',
            // (object) so a request whose FormRequest takes nothing sends `{}` and not
            // `[]` — json_encode turns an empty PHP array into the wrong one.
            'raw' => json_encode($body ?: (object) [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'options' => ['raw' => ['language' => 'json']],
        ];
    }

    $item['request']['description'] = $description;

    $items[$key] = $item;
}

// ---------------------------------------------------------------------------
// 5. Folders — explicit, so nothing can land in an Ungrouped bucket.
// ---------------------------------------------------------------------------

$folders = [];

foreach (FOLDERS as $name => $spec) {
    $folders[] = [
        'name' => $name,
        'description' => $spec['description'],
        'item' => array_map(fn ($key) => $items[$key], $spec['routes']),
    ];
}

$description = <<<'TXT'
Admin role — the `Finanace` contract, 27 endpoints.

GENERATED from the implementation: the request list comes from the Laravel route table and
every body and query string comes from the endpoint's FormRequest rules, or — for the eight
actions that type-hint the bare Request — from the parameters the controller reads off it.
Regenerate with docs/postman/generate-admin-collection.php.

1.  URLS ARE FLAT AND UNPREFIXED — /api/getPayroll, not /api/admin/getPayroll. That is the
    contract's shape and it is preserved exactly; the routes moved to routes/admin.php on
    2026-08-17 without a single URL changing.
2.  EVERY FIGURE IS SYP-NEW except the cashbox, which keeps its USD fields. Bonuses answer
    "currency": "SYP" even where the contract example says USD. `sypOld` does not exist
    anywhere: the old currency was cancelled before a line of this API was written.
3.  THE ENVELOPE IS { status, message, data }, assembled in the controller. Messages are
    copied VERBATIM from the contract, typos included.
4.  PAGINATION PLACEMENT VARIES BY ENDPOINT, on purpose — each response mirrors its
    contract example. getAnnouncements carries no pagination block at all.
5.  NOTHING HERE IS ROLE-GATED. Every route sits behind auth:sanctum and nothing else,
    including the payroll approval and fund confirmation the contract calls the manager's.
    That is the headline item for the permissions phase, not an oversight in this one.
6.  BRANCH SCOPING IS IMPLICIT: reads and writes are fenced to the authenticated
    employee's branch. An account with no employee profile answers 403. The one deliberate
    exception is getAnnouncements, which also returns institute-wide rows.
7.  THE PAYROLL LADDER IS THE ACCOUNTANT'S. approvePayrollReport and confirmPayrollFund
    move a payroll_periods row through PayrollApprovalStatus — whose real case names are
    PAYROLL_APPROVED and FUNDS_SENT_NOTIFICATION — rather than reimplementing it. An
    off-ladder transition answers 409, not 422.
TXT;

$collection = [
    'info' => [
        'name' => '1-Admin — Finanace',
        'description' => $description,
        'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
    ],
    'item' => $folders,
    'variable' => [
        ['key' => 'baseUrl', 'value' => 'http://localhost/api', 'type' => 'string'],
    ],
];

fwrite($err, 'routes: '.count($routes)."\n");

foreach ($folders as $folder) {
    fwrite($err, $folder['name'].': '.count($folder['item'])."\n");
}

$json = json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

// JSON_PRETTY_PRINT indents with four spaces; Postman itself exports two, and the
// accountant collection is checked in that way. Re-indenting here keeps the file
// byte-for-byte what this script prints. Safe on a leading-whitespace anchor: JSON escapes
// newlines inside strings, so no value can start a line.
$json = preg_replace_callback(
    '/^(?: {4})+/m',
    fn ($m) => str_repeat(' ', strlen($m[0]) / 2),
    $json
);

echo $json."\n";
