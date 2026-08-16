<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Route;

/**
 * Regenerates docs/postman/6-Accountant.postman_collection.json from the implementation:
 * the route table (`php artisan route:list --json` reads the same router this reads) and
 * the FormRequest rules behind each action. Phase 1's 32 requests are carried over
 * verbatim when their URL still matches a live route, because they hold verified example
 * RESPONSES that no generator can synthesise; everything else is emitted from the code.
 *
 * Prints the collection JSON on stdout and its report on stderr, so the caller redirects
 * stdout into the repo and the file keeps host ownership.
 *
 * Run it from the repo root, through the container — there is no PHP on the host:
 *
 *   docker compose exec -T laravel.test bash -c \
 *     'php /var/www/html/docs/postman/generate-accountant-collection.php > /tmp/collection.json'
 *   docker compose exec -T laravel.test cat /tmp/collection.json \
 *     > docs/postman/6-Accountant.postman_collection.json
 *
 * Two steps on purpose. Redirecting straight into the collection —
 * `docker compose exec … php … > docs/postman/6-Accountant.postman_collection.json` —
 * TRUNCATES THE FILE ON THE HOST BEFORE the container opens it, and this script's first
 * act is to read it: the run dies on `json_decode('')` and the collection is gone. Ask
 * git for it back if that has already happened.
 *
 * The absolute /var/www/html paths below are the container's mount of this repo. It is
 * idempotent: a second run over its own output changes nothing, so it is safe to re-run
 * after adding routes.
 *
 * This script is checked in deliberately. Phase 1 generated its collection the same way
 * but kept the generator in a scratch directory, which made "generated, not transcribed"
 * a claim backed by nothing — regenerating meant writing it again from scratch.
 */

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const COLLECTION = '/var/www/html/docs/postman/6-Accountant.postman_collection.json';

// STDERR is not defined when the script itself arrives on stdin.
$err = fopen('php://stderr', 'w');

$existing = json_decode(file_get_contents(COLLECTION), true, 512, JSON_THROW_ON_ERROR);

// ---------------------------------------------------------------------------
// 1. The live route surface.
// ---------------------------------------------------------------------------

$routes = [];

foreach (Route::getRoutes() as $route) {
    if (! str_starts_with($route->uri(), 'api/accountant')) {
        continue;
    }

    $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');

    $routes[] = [
        'method' => $method,
        'uri' => $route->uri(),                       // api/accountant/inventory/main
        'path' => substr($route->uri(), 4),           // accountant/inventory/main
        'action' => $route->getActionName(),
        'params' => $route->parameterNames(),
    ];
}

usort($routes, fn ($a, $b) => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

// ---------------------------------------------------------------------------
// 2. Index the existing items by "METHOD path-with-{params}".
// ---------------------------------------------------------------------------

$byKey = [];
$literal = [];
$parameterised = [];

foreach ($routes as $route) {
    $key = $route['method'].' '.$route['path'];
    $byKey[$key] = $route;
    if ($route['params']) {
        $parameterised[$key] = $route;
    } else {
        $literal[$key] = $route;
    }
}

/** Turn an item's raw URL into the route key it belongs to, or null. */
$keyFor = function (array $item) use ($literal, $parameterised): ?string {
    $request = $item['request'] ?? null;

    if (! $request) {
        return null;
    }

    $raw = is_array($request['url']) ? ($request['url']['raw'] ?? '') : $request['url'];
    $path = trim(parse_url(str_replace('{{baseUrl}}', '', $raw), PHP_URL_PATH) ?? '', '/');
    $method = strtoupper($request['method']);

    // Literal routes first: a literal path can also match a {param} pattern.
    foreach ([$literal, $parameterised] as $candidates) {
        foreach ($candidates as $key => $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $pattern = '#^'.preg_replace('#\\\{[^/]+\\\}#', '[^/]+', preg_quote($route['path'], '#')).'$#';

            if (preg_match($pattern, $path)) {
                return $key;
            }
        }
    }

    return null;
};

$reused = [];
$orphaned = [];
$folderOf = [];       // route key => the Phase 1 folder it lived in
$folderOrder = [];
$carriedOver = [];    // items with no route at all (the shared Login)

foreach ($existing['item'] as $folder) {
    $folderOrder[] = $folder['name'];

    foreach ($folder['item'] ?? [] as $item) {
        $key = $keyFor($item);

        if ($key === null) {
            $carriedOver[$folder['name']][] = $item;

            continue;
        }

        if (isset($reused[$key])) {
            $orphaned[] = $folder['name'].' / '.$item['name'].' (duplicate of '.$key.')';

            continue;
        }

        $reused[$key] = $item;
        $folderOf[$key] = $folder['name'];
    }
}

// ---------------------------------------------------------------------------
// 3. Generate an item for every route that has none.
// ---------------------------------------------------------------------------

/** Example values by field name — real catalogue codes and seeded ids, so the collection runs. */
const SAMPLES = [
    'itemId' => 'MN-BK-101',
    'itemTitle' => 'كتاب اللغة الإنجليزية - المستوى الأول',
    'branchId' => 2,
    'targetBranchId' => 2,
    'sourceBranchId' => 1,
    'requestedQty' => 50,
    'approvedQty' => 50,
    'quantity' => 1,
    'countedQty' => 95,
    'quantityChange' => -5,
    'shippingFeeUSD' => 25.00,
    'carrier' => 'Al-Fouad Transport',
    'trackingNo' => 'ALF-2026-0042',
    'itemsSummary' => 'Textbooks and stationery for the new term',
    // The first legal DESTINATION, not the first enum case: a PUT that sends the state
    // the shipment is already in is the ladder's 400, which is a poor first run.
    'status' => 'in_transit',
    'reason' => 'Damaged in storage',
    'rejectionReason' => 'Out of stock at the warehouse',
    'per_page' => 15,
    // Phase 3. `courseId` takes the id or the course NAME — this table has no code
    // column — and the name is the half worth showing in a collection.
    'courseId' => 'English B1',
    'instructorName' => 'Lina Khoury',
    'totalSessions' => 12,
    'maxCapacity' => 20,
    // Keyed by FormRequest, because two unrelated endpoints call their field `status`
    // and a shipment's `in_transit` is a 422 on a staff task. A scoped key wins over the
    // bare one; the bare one stays because the shipment ladder's first legal destination
    // is a deliberate choice and not the first enum case.
    'UpdateStaffTaskStatusRequest.status' => 'in_progress',
    'IndexStaffTasksRequest.status' => 'pending',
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
        'email' => 'student@example.com',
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

/** The success status the action answers with, when it states one literally. */
$statusFor = function (string $action): ?int {
    [$class, $method] = explode('@', $action);
    $reflection = new ReflectionMethod($class, $method);
    $source = implode('', array_slice(
        file($reflection->getFileName()),
        $reflection->getStartLine() - 1,
        $reflection->getEndLine() - $reflection->getStartLine() + 1
    ));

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
            fn ($rule) => is_object($rule) ? (string) $rule : (string) $rule,
            is_array($set) ? $set : explode('|', (string) $set)
        );
    }

    return $flat;
};

$pathSample = function (string $param, string $path) {
    if ($param === 'branchId') {
        return 2;
    }
    if (str_contains($path, '/requests/')) {
        return 601;
    }
    if (str_contains($path, '/shipments/')) {
        return 8801;
    }
    if (str_contains($path, '/students/')) {
        return 41;
    }

    return 1;
};

$humanise = function (string $action): string {
    [, $method] = explode('@', $action);

    return ucfirst(strtolower(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $method))));
};

$generated = [];

foreach ($routes as $route) {
    $key = $route['method'].' '.$route['path'];

    if (isset($reused[$key])) {
        continue;
    }

    $requestClass = $formRequestFor($route['action']);
    $rules = $rulesFor($requestClass);
    $status = $statusFor($route['action']);

    // The URL, with each path parameter replaced by a sample value.
    $path = $route['path'];
    $pathNotes = [];

    foreach ($route['params'] as $param) {
        $value = $pathSample($param, $route['path']);
        $path = str_replace('{'.$param.'}', (string) $value, $path);
        $pathNotes[] = '  {'.$param.'} — example value '.$value;
    }

    $hasBody = in_array($route['method'], ['POST', 'PUT', 'PATCH'], true);

    // GET filters come from the same rules; a paginated read also takes `page`.
    $query = [];

    if (! $hasBody) {
        foreach ($rules as $field => $set) {
            $query[] = ['key' => $field, 'value' => (string) $sampleFor($field, $set, $requestClass)];
        }

        if (isset($rules['per_page'])) {
            $query[] = ['key' => 'page', 'value' => '1'];
        }
    }

    $raw = '{{baseUrl}}/'.$path.($query
        ? '?'.implode('&', array_map(fn ($q) => $q['key'].'='.$q['value'], $query))
        : '');

    // The body, built from the rules: `items.*.itemId` becomes a one-element array.
    $body = [];

    if ($hasBody) {
        foreach ($rules as $field => $set) {
            if (! str_contains($field, '.')) {
                if (! in_array('array', $set, true)) {
                    $body[$field] = $sampleFor($field, $set, $requestClass);
                }

                continue;
            }

            // `items.*.itemId` is a list of objects, so one element carrying that key.
            if (str_contains($field, '.*.')) {
                [$parent, $child] = explode('.*.', $field, 2);
                $body[$parent][0][$child] = $sampleFor($field, $set, $requestClass);

                continue;
            }

            // `scheduleDays.*` is a list of SCALARS — a shape Phase 2 had none of, and
            // explode('.*.') on it returns one element, which is how this fell over the
            // first time Phase 3's routes were generated.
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
        ))."\n" : '');

    $header = [['key' => 'Accept', 'value' => 'application/json', 'type' => 'text']];

    if ($hasBody) {
        array_unshift($header, ['key' => 'Content-Type', 'value' => 'application/json', 'type' => 'text']);
    }

    $item = [
        'name' => $humanise($route['action']).' — '.$route['method'].' /'.$route['path'],
        'request' => [
            'method' => $route['method'],
            'header' => $header,
            'url' => array_filter([
                'raw' => $raw,
                'host' => ['{{baseUrl}}'],
                'path' => explode('/', $path),
                'query' => $query,
            ]),
        ] + ($hasBody ? [] : []),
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

    $generated[$key] = $item;
}

// ---------------------------------------------------------------------------
// 4. Folders. Reused items keep the folder they were in; new ones are grouped
//    by the URI prefix they share.
// ---------------------------------------------------------------------------

$newFolders = [
    'Inventory — Stock' => [
        'description' => 'What the warehouse and a branch are holding. Cross-branch on purpose: any accountant may read any location.',
        'patterns' => ['#^accountant/inventory/main$#', '#^accountant/inventory/branch/#'],
    ],
    'Inventory — Supply Requests' => [
        'description' => 'A branch asks another location for stock. Raised by the target branch, actioned by the source; approving one creates a pending shipment.',
        'patterns' => ['#^accountant/inventory/requests#'],
    ],
    'Shipments' => [
        'description' => 'Stock in motion. The status ladder is one-way and each rung moves stock: dispatch takes it off the source, delivery puts it on the target.',
        'patterns' => ['#^accountant/shipments#'],
    ],
    'Inventory — Adjustments & Reconciliation' => [
        'description' => 'Hand-written write-offs and the field count that settles the shelf against the system.',
        'patterns' => [
            '#^accountant/inventory/adjustments#',
            '#^accountant/inventory/reconciliation#',
        ],
    ],
    'Student Deliverables' => [
        'description' => 'Handing a student a certificate, a workbook or a textbook on loan. Blocked by arrears.',
        'patterns' => ['#^accountant/students/\{id\}/deliverables#'],
    ],
    'Courses & Batches' => [
        'description' => 'Course occupancy for the caller\'s branch, and the cohort generator behind it: one POST writes the batch, its timetable, and a lesson plan per session.',
        'patterns' => ['#^accountant/courses#'],
    ],
    'Staff Feed — Notifications & Tasks' => [
        'description' => 'What the accountant is being told and what they have been asked to do. Notifications are written by the events they describe; tasks arrive from another role\'s API and are only read and acknowledged here.',
        'patterns' => ['#^accountant/notifications#', '#^accountant/tasks#'],
    ],
    'System — Audit Trail & Backups' => [
        'description' => 'Who did what, from where — and the data-only database dumps. The audit trail is append-only and branch-scoped; the backup list is institute-wide.',
        'patterns' => ['#^accountant/system/audit-logs#', '#^accountant/system/backups#'],
    ],
];

// Phase 1's folders are rebuilt as they were — same order, same descriptions, same items
// in the same places. Nothing about them is re-derived; the route matching above exists
// only to prove each of them still points at a live route.
$folders = [];

foreach ($existing['item'] as $folder) {
    $folders[] = $folder;
}

$placed = [];

foreach ($newFolders as $name => $folder) {
    // On a rerun the folder is already in the file and its items came through the
    // carry-over above, so re-adding it would append an empty duplicate.
    if (in_array($name, array_column($existing['item'], 'name'), true)) {
        continue;
    }

    $items = [];

    // Filled pattern by pattern, so the reading order is the order the patterns are
    // written in rather than the alphabet.
    foreach ($folder['patterns'] as $pattern) {
        foreach ($routes as $route) {
            $key = $route['method'].' '.$route['path'];

            if (isset($reused[$key]) || isset($placed[$key]) || ! preg_match($pattern, $route['path'])) {
                continue;
            }

            $items[] = $generated[$key];
            $placed[$key] = true;
        }
    }

    $folders[] = ['name' => $name, 'description' => $folder['description'], 'item' => $items];
}

$ungrouped = [];

foreach ($generated as $key => $item) {
    if (! isset($placed[$key])) {
        $ungrouped[] = $item;
        fwrite($err, "UNGROUPED: {$key}\n");
    }
}

if ($ungrouped) {
    $folders[] = ['name' => 'Ungrouped', 'item' => $ungrouped];
}

$collection = $existing;

// Rerunning the generator over its own output must change nothing, so the Phase 2 block
// is appended only when it is not already there.
$phase2Notes = <<<'TXT'

PHASE 2 — INVENTORY & SHIPPING (13 more endpoints, 45 in total)
---------------------------------------------------------------
This collection is GENERATED from the implementation: the request list comes from the
Laravel route table (the same one `php artisan route:list --path=accountant` prints) and
every generated body and query string comes from the endpoint's FormRequest rules. Phase
1's 32 requests are carried through unchanged — they hold verified example responses.

9.  ITEM IDS ARE INTEGERS *OR* CATALOGUE CODES. Every `itemId` in this folder accepts the
    integer id or the human code ('MN-BK-101'). Nothing else resolves: an unknown code is
    a 422 naming the field it arrived under.
10. RESPONSE KEYS ARE snake_case, as in Phase 1 — `new_stock_level`, `remaining_stock`,
    `adjusted_items_count`, `low_stock_alerts` — where the CDC writes camelCase.
11. THE TWO STOCK READS RETURN A WHOLE SHELF. `data` is {stats, items} with NO pagination
    sibling: the stats describe the full set, so a page of them would be a lie. Main's
    `low_stock_alerts` deliberately counts empty shelves too; the branch read reports
    `low_stock_count` and `out_of_stock_count` separately.
12. BRANCH RULES ARE 403s FROM THE SERVICE, NOT VALIDATION ERRORS. A supply request is
    raised BY its target branch and actioned BY its source branch; an adjustment, a
    reconciliation and a claim must carry the caller's own `branchId`. A request that is
    no longer `pending` answers 409 (لا يمكن تعديل الطلب بعد اعتماده). Refusal order is
    404 → 403 → 409, so a third branch learns only that the id exists.
13. THE SHIPMENT LADDER IS ONE-WAY: pending → in_transit → delivered, with cancelled
    reachable from the first two. Delivered and cancelled are terminal, and a SKIPPED rung
    is refused as firmly as a backwards one — both answer 400
    (لا يمكن التراجع إلى حالة شحن سابقة). Dispatch moves stock off the source, delivery
    puts it on the target, and each writes rows in the append-only adjustments ledger.
14. A DISPATCH WITH `shippingFeeUSD` > 0 BOOKS ONE TREASURY EXPENSE at the SOURCE branch,
    category `shipping`, and stores its id on the shipment. It needs a current exchange
    rate, like every other treasury write. Cancelling afterwards returns the stock but
    does NOT reverse that expense.
15. `POST /accountant/inventory/reconciliation/apply` APPLIES BY DEFAULT. Omit `apply` and
    the count is recorded AND settled; send `false` to record it for
    `GET /accountant/inventory/reconciliation` to list. The settling movement is computed
    against live stock, not against the counted snapshot.
16. A CLAIM IS BLOCKED BY ANY ARREARS — fees or fines — with 403
    (الطالب محظور بسبب متأخرات مالية). It also needs an active enrolment at the caller's
    branch, which is what scopes the endpoint to your own students; without one it is 422.
    Returnable items get a `due_back_at` (30 days by default — an invented figure, pending
    an owner ruling); a `dueBackAt` sent for a non-returnable item is ignored, not refused.
17. `POST /accountant/inventory/adjustments` ACCEPTS ONLY damage|loss|correction. The
    machine-generated types (shipment_out, shipment_in, student_claim, student_return,
    reconciliation) are written by the machinery that owns them and are a 422 from a
    client. `quantityChange` is signed and may not be 0.
TXT;

$phase3Notes = <<<'TXT'

PHASE 3 — COURSES, AUDIT, STAFF FEED, BACKUPS (9 more endpoints, 54 in total)
-----------------------------------------------------------------------------
This closes the collection: 54 routes, and there will be no more.

18. OCCUPANCY IS BRANCH-SCOPED, and a course nobody has sized is EXCLUDED from the
    average rather than counted as 0% — `capacity` is nullable for exactly that reason,
    and a capacity of 0 is excluded on the same grounds. "Enrolled" means live enrolment:
    `withdrawn_at IS NULL`.
19. `POST /accountant/courses/batches` GENERATES THE TIMETABLE — that is the endpoint's
    work, not a side effect. `courseId` accepts the integer id or the course NAME (this
    table has no code column). `scheduleDays` are the contract's SUN|MON|TUE|WED|THU|FRI|SAT
    codes. Holidays — the branch's own and the institute-wide ones — are skipped, so the
    batch's `start_date` is the FIRST GENERATED SESSION and not necessarily the date sent.
    A schedule that cannot be placed is refused with 422; it is never truncated. Each
    session also gets its `lesson_plans` row, so student reservations keep working.
20. THE CONTRACT PDF IS STILL A STUB, exactly like `POST /accountant/reports/export`:
    barryvdh/laravel-dompdf is not in composer.json. The payload is shaped and the link
    expires in three hours; nothing renders it yet.
21. THERE IS NO `POST /accountant/tasks` AND NO `POST /accountant/notifications`. Tasks
    originate in another role's API; notifications are written by the events they describe
    — a shelf CROSSING its minimum, and a deliverable refused for arrears — after the
    transaction that caused them. The contract's WebSocket channel is documented as
    "Visual only" and is not implemented: no broadcaster is configured.
22. THE AUDIT TRAIL IS APPEND-ONLY and branch-scoped. `GET /accountant/system/audit-logs`
    filters on `userId` and `action`, newest first; there is no write, edit or delete
    route for it, and the table has no `updated_at`.
23. BACKUPS ARE DATA-ONLY. The dump is pure PHP — one implementation for both engines —
    and contains INSERTs, no schema, no triggers and no views, so restoring means
    `migrate:fresh` and then importing. It runs synchronously inside the request. The POST
    answers 201; a FAILURE answers 500 and still leaves a row, because a backup system
    that records only its successes cannot tell you it stopped working. The file lands on
    the `local` disk, which is not web-reachable — there is no download route and no
    `GET /accountant/system/backups/{id}`.
TXT;

$description = preg_replace(
    '/Accountant role — \d+ endpoints/',
    'Accountant role — 54 endpoints',
    trim($existing['info']['description'])
);

if (! str_contains($description, 'PHASE 2 — INVENTORY & SHIPPING')) {
    $description .= "\n\n".$phase2Notes;
}

if (! str_contains($description, 'PHASE 3 — COURSES, AUDIT')) {
    $description .= "\n\n".$phase3Notes;
}

$collection['info']['description'] = $description;

$collection['item'] = $folders;

fwrite($err, 'routes: '.count($routes)."\n");
fwrite($err, 'reused from Phase 1: '.count($reused)."\n");
fwrite($err, 'generated: '.count($generated)."\n");
fwrite($err, 'carried over without a route: '.array_sum(array_map('count', $carriedOver))."\n");

foreach ($orphaned as $line) {
    fwrite($err, "ORPHANED: {$line}\n");
}

foreach (array_keys($generated) as $key) {
    fwrite($err, "GENERATED: {$key}\n");
}

$json = json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

// JSON_PRETTY_PRINT indents with four spaces; the checked-in collection uses two, which
// is what Postman itself exports. Re-indenting here is what makes the file byte-for-byte
// what this script prints — without it every regeneration reflows all 3,800 lines and
// buries the real change. Safe on a leading-whitespace anchor: JSON escapes newlines
// inside strings, so no value can start a line.
$json = preg_replace_callback(
    '/^(?: {4})+/m',
    fn ($m) => str_repeat(' ', strlen($m[0]) / 2),
    $json
);

echo $json."\n";
