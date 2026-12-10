<?php
// AvianVisitors - JSON facade over BirdNET-Pi's birds.db. Read-only.
// Symlinked into the BirdNET-Pi Caddy site root at /avian/api/.
//
// Endpoints (?action=...):
//   stats       - totals (detections, unique species, today, last hour)
//   lifelist    - every species with first_seen, last_seen, total_count
//   ebird       - the owner's eBird/Merlin life list (ebird_sightings table,
//                  filled by scripts/import_ebird_lifelist.py): species,
//                  first/last dates, checklist counts, state codes only
//   recent      - &hours=N (default 24): species heard in the window
//   rhythm      - &hours=N: minute-by-minute rhythm for the selected window
//   hourly      - species-by-hour ledger for one calendar day
//                  (&days=N, 1-90: sum the N days ending on that date;
//                   &sun=1 adds sunrise/sunset times - never coordinates)
//   species     - &sci=<sci_name>: per-species detail page
//   timeseries  - &days=N: daily detection counts per species
//   firstseen   - every species' earliest detection
//   calendar    - detection totals by calendar date
//   daybookends - first and last detection of one day (for the More view)
//   weather     - &from=&to= (YYYY-MM-DD): weather at the station now and
//                  day by day, from Open-Meteo (see weather-lib.php)
//
// Default LAN deploy ships without auth. If you've exposed the Pi via
// Cloudflare or a tunnel, add a Caddy `basic_auth` matcher around the
// /avian/api/* path - see avian/forwarding/.

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');

require_once __DIR__ . '/educator-scope.php';
require_once __DIR__ . '/admin-auth.php';
require_once __DIR__ . '/detection-correction.php';

// PHP resolves __DIR__ through symlinks to the realpath. This script
// lives at $HOME/BirdNET-Pi/avian/api/birdnet-api.php (served via the
// ${EXTRACTED}/avian symlink). dirname(..., 2) walks to the BirdNET-Pi
// install root. Works under any username because we never bake the
// home directory in. getenv('HOME') would resolve to /var/lib/caddy
// under PHP-FPM (BirdNET-Pi runs it as the caddy user), so it can't
// be relied on.
$DB_PATH = educator_birds_db_path();
$CONF_PATH = '/etc/birdnet/birdnet.conf';

// SITE_NAME is already public on BirdNET-Pi's legacy homepage. Read only that
// key so the collage can share its canonical title without exposing the rest
// of birdnet.conf, which can contain API and service credentials. 
function publicSiteName(string $path): string {
    if (!is_readable($path) || is_dir($path)) return 'BirdNET-Pi';
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) return 'BirdNET-Pi';
    $value = '';
    foreach ($lines as $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) continue;
        if (preg_match('/^\s*(?:export\s+)?SITE_NAME\s*=\s*(.*)$/', $line, $match) !== 1) continue;
        $raw = trim($match[1]);
        if (str_starts_with($raw, '"')) {
            if (preg_match('/^"([^"\\\\]*)"\s*(?:#.*)?$/', $raw, $quoted) !== 1) continue;
            $raw = $quoted[1];
        } elseif (str_starts_with($raw, "'")) {
            if (preg_match("/^'([^']*)'\\s*(?:#.*)?$/", $raw, $quoted) !== 1) continue;
            $raw = $quoted[1];
        } else {
            $raw = preg_replace('/\s+#.*$/', '', $raw) ?? '';
            $raw = trim($raw);
        }
        if (strlen($raw) <= 60 && preg_match("/^[A-Za-z0-9 _.,'-]*$/u", $raw) === 1) {
            $value = $raw;
        }
    }
    return $value !== '' ? $value : 'BirdNET-Pi';
}

// Sunrise/sunset for the /Graphs heatmap. The station's coordinates stay
// on the Pi: only the resulting clock times (as decimal hours, e.g. 7.33 =
// 7:20) are returned, never LATITUDE/LONGITUDE themselves.
function publicConfigNumber(string $path, string $key, float $min, float $max): ?float {
    if (!is_readable($path) || is_dir($path)) return null;
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) return null;
    $value = null;
    $pattern = '/^\s*(?:export\s+)?'.preg_quote($key, '/').'\s*=\s*["\']?(-?[0-9]+(?:\.[0-9]+)?)["\']?\s*(?:#.*)?$/';
    foreach ($lines as $line) {
        if (preg_match($pattern, $line, $match) === 1) $value = (float)$match[1];
    }
    return ($value !== null && $value >= $min && $value <= $max) ? $value : null;
}

// $firstDate..$lastDate are station-local 'Y-m-d'. Times are converted to
// local hours with SQLite's 'localtime' - the same clock the detection rows
// were written against - so the lines line up with the heatmap's hours.
function sunTimes(SQLite3 $db, string $confPath, string $firstDate, string $lastDate): ?array {
    $lat = publicConfigNumber($confPath, 'LATITUDE', -90, 90);
    $lon = publicConfigNumber($confPath, 'LONGITUDE', -180, 180);
    if ($lat === null || $lon === null || ($lat == 0.0 && $lon == 0.0)) return null;
    $toLocalHours = function (int $ts) use ($db): float {
        $r = one($db, "SELECT CAST(strftime('%H',:t,'unixepoch','localtime') AS INT) AS h, "
                    . "CAST(strftime('%M',:t,'unixepoch','localtime') AS INT) AS m", [':t' => $ts]);
        return round(((int)$r['h']) + ((int)$r['m']) / 60, 3);
    };
    $rise = []; $set = [];
    $day = new DateTimeImmutable($firstDate.' 12:00:00', new DateTimeZone('UTC'));
    $end = new DateTimeImmutable($lastDate.' 12:00:00', new DateTimeZone('UTC'));
    for ($guard = 0; $day <= $end && $guard < 100; $guard++, $day = $day->modify('+1 day')) {
        // Ask about solar noon at the station, so the right day is used
        // whatever PHP's own timezone is.
        $noon = $day->getTimestamp() - (int)round($lon / 15 * 3600);
        $info = date_sun_info($noon, $lat, $lon);
        // true/false here means the sun never sets/rises (polar day/night).
        if (!is_int($info['sunrise'] ?? null) || !is_int($info['sunset'] ?? null)) continue;
        $rise[] = $toLocalHours($info['sunrise']);
        $set[]  = $toLocalHours($info['sunset']);
    }
    if (!$rise) return null;
    return [
        'rise' => end($rise), 'set' => end($set),       // the last day in the range
        'rise_min' => min($rise), 'rise_max' => max($rise),
        'set_min'  => min($set),  'set_max'  => max($set),
    ];
}

function publicConfigFlag(string $path, string $key): bool {
    if (!is_readable($path) || is_dir($path)) return false;
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) return false;
    $value = null;
    $pattern = '/^\s*(?:export\s+)?'.preg_quote($key, '/').'\s*=\s*(.*)$/';
    foreach ($lines as $line) {
        if (preg_match($pattern, $line, $match) === 1) {
            $value = strtolower(trim($match[1], " \t\n\r\0\x0B\"'"));
        }
    }
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function recentWindow(
    SQLite3 $db,
    int $hours,
    array $dateContext,
    bool $resetAtMidnight,
    bool $scoped
): array {
    $through = "DATETIME(Date||' '||Time) <= DATETIME(:anchor)";
    $enabled = $resetAtMidnight && !$scoped;
    if ($hours >= 1000000) {
        return [
            'where' => $through,
            'bind' => [':anchor' => $dateContext['anchor']],
            'reset_at_midnight' => $enabled,
            'midnight_clamped' => false,
            'window_start' => null,
        ];
    }
    $statement = $db->prepare(
        "SELECT DATETIME(:anchor,'-".$hours." hours') AS rolling, "
            . "DATETIME(:anchor,'start of day') AS midnight"
    );
    if (!$statement) throw new RuntimeException('could not prepare time window');
    $statement->bindValue(':anchor', $dateContext['anchor'], SQLITE3_TEXT);
    if (getenv('AV_SQL_LOG')) error_log("SQL: " . $statement->getSQL(true));
    $result = $statement->execute();
    $times = $result ? ($result->fetchArray(SQLITE3_ASSOC) ?: []) : [];
    $rolling = (string)($times['rolling'] ?? '');
    $midnight = (string)($times['midnight'] ?? '');
    $clamped = $enabled
        && !empty($dateContext['is_today'])
        && $rolling !== ''
        && $midnight !== ''
        && $rolling <= $midnight;
    $start = $clamped ? $midnight : $rolling;
    $lowerOperator = $clamped ? '>=' : '>';
    return [
        'where' => $through." AND DATETIME(Date||' '||Time) "
            .$lowerOperator." DATETIME(:window_start)",
        'bind' => [':anchor' => $dateContext['anchor'], ':window_start' => $start],
        'reset_at_midnight' => $enabled,
        'midnight_clamped' => $clamped,
        'window_start' => $start,
    ];
}

if (defined('AVIAN_BIRDNET_API_LIBRARY_ONLY')) return;

$RESET_AT_MIDNIGHT = publicConfigFlag($CONF_PATH, 'RESET_AT_MIDNIGHT');

$educatorDirectRequest = avian_is_direct_local_request($_SERVER);
$educatorSavedRequest = educator_saved_scope_requested($_GET);
$educatorPublicCapability = $educatorSavedRequest;
$educatorIncludePrivateScope = $educatorDirectRequest && !$educatorSavedRequest;
$action = $_GET['action'] ?? 'stats';
// Weather needs neither birds.db nor a listening-period scope, so it is
// answered here, before either is opened.
if ($action === 'weather') {
    require_once __DIR__ . '/weather-lib.php';
    avian_weather_respond($CONF_PATH, $_GET);
    exit;
}
$educatorScopeProbe = is_string($action) && $action === 'scope-probe';

$db = null;
try {
    if ($educatorScopeProbe) {
        $allowed = ['action' => true, 'edu' => true];
        foreach (array_keys($_GET) as $key) {
            if (!is_string($key) || !isset($allowed[$key])) {
                throw new EducatorScopeError('educator scope probe is invalid', 400);
            }
        }
        $rawActionCount = educator_scope_raw_parameter_count('action');
        if (count($_GET) !== 2
            || !is_string($_GET['edu'] ?? null)
            || preg_match('/\A[cf]_[a-f0-9]{32}\z/D', $_GET['edu']) !== 1
            || ($rawActionCount !== null && $rawActionCount !== 1)) {
            throw new EducatorScopeError('educator scope probe is invalid', 400);
        }
    }
    $educatorScope = educator_resolve_scope($_GET);
} catch (EducatorScopeError $error) {
    [$scopeStatus, $scopeMessage] = educator_public_scope_error(
        $error,
        $educatorPublicCapability
    );
    http_response_code($scopeStatus);
    header('Cache-Control: no-store');
    echo json_encode(['error' => $scopeMessage, 'educator_scope' => null]);
    exit;
}
$educatorProfileForCache = educator_profile_state();
$educatorCacheDisabled = !empty($educatorProfileForCache['valid'])
    && !empty($educatorProfileForCache['enabled']);
header('Cache-Control: ' . (($educatorCacheDisabled || $RESET_AT_MIDNIGHT)
    ? 'no-store'
    : 'public, max-age=30'));

if (!file_exists($DB_PATH)) {
    http_response_code(503);
    echo json_encode([
        'error' => $educatorPublicCapability ? 'saved view unavailable' : 'birds.db not found',
        'educator_scope' => $educatorPublicCapability
            ? null
            : educator_scope_public($educatorScope, $educatorIncludePrivateScope),
    ]);
    educator_scope_release($educatorScope);
    exit;
}

try {
    // Must outlive the SQLite transaction (see detection-correction.php).
    $correctionStream = $action === 'species' && !$educatorSavedRequest ? @fopen($DB_PATH, 'rb') : false;
    $correctionIdentity = $correctionStream ? fstat($correctionStream) : false;
    $db = new SQLite3($DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(2000);
    $db->exec('BEGIN');
    $educatorProbePayload = $educatorScopeProbe
        ? educator_scope_probe($db, $educatorScope)
        : null;
    if (!$educatorScopeProbe) educator_scope_detection_table($db, $educatorScope);
} catch (Throwable $e) {
    if ($db instanceof SQLite3) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        try { $db->close(); } catch (Throwable $ignored) {}
    }
    if ($e instanceof EducatorScopeError) {
        [$status, $message] = educator_public_scope_error($e, $educatorPublicCapability);
    } else {
        $status = $educatorPublicCapability ? 503 : 500;
        $message = $educatorPublicCapability ? 'saved view unavailable' : 'db open failed';
    }
    http_response_code($status);
    echo json_encode([
        'error' => $message,
        'educator_scope' => $educatorPublicCapability
            ? null
            : educator_scope_public($educatorScope, $educatorIncludePrivateScope),
    ]);
    educator_scope_release($educatorScope);
    exit;
}

function birdnetRespond(SQLite3 $db, ?array &$scope, array $payload): void {
    try {
        educator_scope_recheck_generation($db, $scope);
        $payload['educator_scope'] = educator_scope_public(
            $scope,
            avian_is_direct_local_request($_SERVER)
                && !educator_saved_scope_requested($_GET)
        );
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        educator_store_test_hook('birdnet-before-commit');
        $db->exec('COMMIT');
        $db->close();
        echo $encoded;
    } catch (EducatorScopeError $error) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        try { $db->close(); } catch (Throwable $ignored) {}
        $publicCapability = educator_saved_scope_requested($_GET);
        [$status, $message] = educator_public_scope_error($error, $publicCapability);
        http_response_code($status);
        try {
            echo json_encode([
                'error' => $message,
                'educator_scope' => $publicCapability ? null : educator_scope_public(
                    $scope,
                    avian_is_direct_local_request($_SERVER)
                        && !educator_saved_scope_requested($_GET)
                ),
            ], JSON_THROW_ON_ERROR);
        } catch (Throwable $encodingError) {
            http_response_code(503);
            echo '{"error":"scoped response could not be encoded","educator_scope":null}';
        }
    } catch (Throwable $error) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        try { $db->close(); } catch (Throwable $ignored) {}
        http_response_code(503);
        echo '{"error":"scoped response could not be encoded","educator_scope":null}';
    } finally {
        educator_scope_release($scope);
    }
}

function rows(SQLite3 $db, string $sql, array $bind = []): array {
    $stmt = $db->prepare($sql);
    foreach ($bind as $k => $v) $stmt->bindValue($k, $v);
    // SQL trace for local testing only: prints each query with its values
    // filled in. Off unless AV_SQL_LOG is set (never set on the Pi).
    if (getenv('AV_SQL_LOG')) error_log("SQL: " . $stmt->getSQL(true));
    $res = $stmt->execute();
    $out = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $out[] = $r;
    return $out;
}
function one(SQLite3 $db, string $sql, array $bind = []) {
    $r = rows($db, $sql, $bind);
    return $r[0] ?? null;
}

function validIsoDate(string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

// A stats date is always interpreted in the station's SQLite local clock.
// Today ends at the current second; a historical date ends at 23:59:59.
// Returning the same shape from every date-aware action keeps the frontend's
// timeline, lists, ledger, and rhythm on one coherent cutoff.
function dateContext(SQLite3 $db, ?array &$educatorScope): array {
    $today = one($db, "SELECT DATE('now','localtime') AS d")['d'] ?? date('Y-m-d');
    $asked = $_GET['date'] ?? null;
    if ($asked !== null && (!is_string($asked) || !validIsoDate($asked) || $asked > $today)) {
        http_response_code(400);
        birdnetRespond($db, $educatorScope, ['error' => 'bad date']);
        exit;
    }
    $scopedLatest = null;
    if ($asked === null && $educatorScope !== null) {
        $latest = one($db, "SELECT MAX(Date||' '||Time) AS t FROM detections");
        $scopedLatest = is_string($latest['t'] ?? null) ? $latest['t'] : null;
    }
    $date = $asked ?? ($scopedLatest !== null ? substr($scopedLatest, 0, 10) : $today);
    $isToday = $date === $today;
    $anchor = $scopedLatest ?? ($isToday
        ? (one($db, "SELECT DATETIME('now','localtime') AS t")['t'] ?? ($today.' 23:59:59'))
        : $date.' 23:59:59');
    return ['date' => $date, 'today' => $today, 'is_today' => $isToday, 'anchor' => $anchor];
}

function windowClause(int $hours): string {
    $through = "DATETIME(Date||' '||Time) <= DATETIME(:anchor)";
    if ($hours >= 1000000) return $through;
    return $through." AND DATETIME(Date||' '||Time) > DATETIME(:anchor,'-".$hours." hours')";
}

if ($educatorScopeProbe) {
    birdnetRespond($db, $educatorScope, $educatorProbePayload);
    exit;
}

switch ($action) {

    case 'daybookends' : {
        // First and last detection of one day, for the More view. Same
        // dateContext() as stats, so ?date= and Educators scopes work too.
        $ctx = dateContext($db, $educatorScope);
        $pick = "SELECT detection_id, Sci_Name as sci, Com_name as com, Time as t, "
            . "         Confidence as conf, File_Name AS file "
            . "  FROM detections WHERE Date = :d and DATETIME(Date||' '||Time) <= DATETIME(:anchor) " ;
        $bind = [':d' => $ctx['date'], ':anchor' => $ctx['anchor']];
        $first = one($db, $pick."ORDER BY Time ASC, detection_id ASC LIMIT 1", $bind);
        $last  = one($db, $pick."ORDER BY Time DESC, detection_id DESC LIMIT 1", $bind);
        // Turn the text values from SQLite into numbers for the frontend.
        $tidy = function ($d) {
            if ($d === null) return null;          // nothing heard that day
            $d['detection_id'] = (int)($d['detection_id'] ?? 0);
            $d['conf'] = (float)($d['conf'] ?? 0);
            return $d;
        };
        $first = $tidy($first);
        $last  = $tidy($last);
        birdnetRespond($db, $educatorScope, [
            'date'     => $ctx['date'],
            'is_today' => $ctx['is_today'],
            'first'    => $first,   // null when nothing heard that day
            'last'     => $last,
            'as_of'    => date('c'),
        ]);
        break;
    }

    case 'cumulative': {
        // Running total of detections (and of distinct species) across the
        // window picker's span, for the More view's graph. Uses the same
        // recentWindow() as `recent`, so the graph and the collage always
        // cover the same birds, midnight reset included.
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($db, $educatorScope);
        $window = recentWindow($db, $hours, $ctx, $RESET_AT_MIDNIGHT, $educatorScope !== null);
        $where = $window['where'];
        $bind = $window['bind'];
        $start = $window['window_start'];
        if ($start === null) {
            // ALL: the line starts at the first detection on record.
            $first = one($db, "SELECT MIN(DATETIME(Date||' '||Time)) AS t FROM detections WHERE $where", $bind);
            $start = $first['t'] ?? null;
        }
        $end = $ctx['anchor'];
        $span = $start !== null
            ? (int)(one($db, "SELECT CAST(strftime('%s', :e) AS INT) - CAST(strftime('%s', :s) AS INT) AS n",
                [':e' => $end, ':s' => $start])['n'] ?? 0)
            : 0;
        // Pick the smallest friendly step that keeps the line under ~200
        // points: minutes for 1H, quarter hours for 24H, hours for 7D, days
        // (or weeks) for ALL.
        $bucket = 86400 * 7;
        foreach ([60, 300, 600, 900, 1800, 3600, 10800, 21600, 43200, 86400, 86400 * 7] as $step) {
            if ($span / $step <= 200) { $bucket = $step; break; }
        }
        $count = max(1, (int)ceil(max(1, $span) / $bucket));
        // strftime('%s') reads the station's local clock strings as if they
        // were UTC. Both ends are read the same way, so the difference is
        // exact and the frontend labels from `start`.
        $bucketOf = function (string $when) use ($bucket) {
            return "CAST((CAST(strftime('%s', $when) AS INT) - CAST(strftime('%s', :s0) AS INT)) / "
                . $bucket . " AS INT)";
        };
        $tidy = function (array $list) {
            return array_map(function ($r) {
                return ['k' => (int)$r['k'], 'n' => (int)$r['n']];
            }, $list);
        };
        // Per-bucket detections, plus species at their first call inside
        // the window, both counted from bucket 0 at $s0.
        $countIn = function (string $where, array $bind, string $s0) use ($db, $bucketOf, $tidy) {
            $kBind = array_merge($bind, [':s0' => $s0]);
            return [
                $tidy(rows($db,
                  "SELECT ".$bucketOf("Date||' '||Time")." AS k, COUNT(*) AS n "
                . "FROM detections WHERE $where GROUP BY k ORDER BY k",
                  $kBind
                )),
                $tidy(rows($db,
                  "SELECT k, COUNT(*) AS n FROM ("
                . "  SELECT ".$bucketOf("MIN(Date||' '||Time)")." AS k "
                . "  FROM detections WHERE $where GROUP BY Sci_Name"
                . ") GROUP BY k ORDER BY k",
                  $kBind
                )),
            ];
        };
        $detections = [];
        $species = [];
        if ($start !== null) {
            [$detections, $species] = $countIn($where, $bind, $start);
         }
        // Optional comparison: the same span, moved back a day, a week or a
        // calendar month, on the same buckets so the two lines share one x
        // axis. Not offered for ALL (nothing earlier to compare with) or
        // inside an Educators listening period (its rows are only that
        // period's).
        $compareModifiers = ['day' => '-1 day', 'week' => '-7 days', 'month' => '-1 month'];
        $compareKey = is_string($_GET['compare'] ?? null) ? $_GET['compare'] : '';
        $compare = null;
        if (isset($compareModifiers[$compareKey]) && $hours < 1000000
            && $educatorScope === null && $window['window_start'] !== null) {
            $cStart = one($db, "SELECT DATETIME(:s, '".$compareModifiers[$compareKey]."') AS t",
                [':s' => $window['window_start']])['t'] ?? null;
            if ($cStart !== null) {
                $cEnd = one($db, "SELECT DATETIME(:s, '+".$span." seconds') AS t", [':s' => $cStart])['t'];
                $lower = $window['midnight_clamped'] ? '>=' : '>';
                $cWhere = "DATETIME(Date||' '||Time) $lower DATETIME(:c_start) "
                        . "AND DATETIME(Date||' '||Time) <= DATETIME(:c_end)";
                [$cDet, $cSpec] = $countIn($cWhere, [':c_start' => $cStart, ':c_end' => $cEnd], $cStart);
                $compare = [
                    'key' => $compareKey,
                    'start' => $cStart,
                    'end' => $cEnd,
                    'detections' => $cDet,
                    'species' => $cSpec,
                ];
            }
        }
        birdnetRespond($db, $educatorScope, [
            'hours' => $hours,
            'start' => $start,          // null when nothing heard in the window
            'end' => $end,
            'bucket_seconds' => $bucket,
            'buckets' => $count,
            'detections' => $detections, // per-bucket counts; the frontend sums
            'species' => $species,       // new-to-window species per bucket
            'compare' => $compare,       // same shape for the earlier span, or null
            'midnight_clamped' => $window['midnight_clamped'],
            'is_today' => $ctx['is_today'],
            'as_of' => date('c'),
        ]);
        break;
    }
    case 'period': {
        // Running total over a calendar period (today, this week, this month,
        // ...) against the period before it, for the More view's second
        // graph. Weeks start on Sunday. Boundaries come from the station's
        // own clock via SQLite, so they match the Date/Time strings stored.
        $periods = [
            'today'      => ["DATE(:a)",                                      '+1 day',   '-1 day'],
            'yesterday'  => ["DATE(:a,'-1 day')",                             '+1 day',   '-1 day'],
            'this_week'  => ["DATE(:a,'-6 days','weekday 0')",                '+7 days',  '-7 days'],
            'last_week'  => ["DATE(:a,'-6 days','weekday 0','-7 days')",      '+7 days',  '-7 days'],
            'this_month' => ["DATE(:a,'start of month')",                     '+1 month', '-1 month'],
            'last_month' => ["DATE(:a,'start of month','-1 month')",          '+1 month', '-1 month'],
            'this_year'  => ["DATE(:a,'start of year')",                      '+1 year',  '-1 year'],
        ];
        $period = is_string($_GET['period'] ?? null) && isset($periods[$_GET['period']])
            ? $_GET['period'] : 'today';
        [$startExpr, $length, $back] = $periods[$period];
        $ctx = dateContext($db, $educatorScope);
        $anchor = $ctx['anchor'];
        $b = one($db,
            "SELECT DATETIME($startExpr) AS s, DATETIME($startExpr, '$length') AS e, "
          . "DATETIME($startExpr, '$back') AS ps",
            [':a' => $anchor]);
        $start = $b['s']; $end = $b['e']; $prevStart = $b['ps']; $prevEnd = $start;
        // The current period runs to now (or its end, for a finished one).
        $through = $anchor < $end ? $anchor : $end;
        $secs = function (string $from, string $to) use ($db) {
            return (int)(one($db, "SELECT CAST(strftime('%s', :t) AS INT) - CAST(strftime('%s', :f) AS INT) AS n",
                [':t' => $to, ':f' => $from])['n'] ?? 0);
        };
        // One x axis for both lines: as long as the longer of the two
        // periods (31 days when November is compared with December).
        $span = max(1, $secs($start, $end), $secs($prevStart, $prevEnd));
        $bucket = 86400 * 7;
        foreach ([60, 300, 600, 900, 1800, 3600, 10800, 21600, 43200, 86400, 86400 * 7] as $step) {
            if ($span / $step <= 200) { $bucket = $step; break; }
        }
        $count = max(1, (int)ceil($span / $bucket));
        $counts = function (string $from, string $to, bool $inclusive) use ($db, $bucket) {
            $where = "DATETIME(Date||' '||Time) >= DATETIME(:from) AND DATETIME(Date||' '||Time) "
                   . ($inclusive ? '<=' : '<') . " DATETIME(:to)";
            $k = function (string $when) use ($bucket) {
                return "CAST((CAST(strftime('%s', $when) AS INT) - CAST(strftime('%s', :from) AS INT)) / "
                    . $bucket . " AS INT)";
            };
            $bind = [':from' => $from, ':to' => $to];
            $tidy = function (array $list) {
                return array_map(function ($r) {
                    return ['k' => (int)$r['k'], 'n' => (int)$r['n']];
                }, $list);
            };
            return [
                'detections' => $tidy(rows($db,
                    "SELECT ".$k("Date||' '||Time")." AS k, COUNT(*) AS n FROM detections "
                  . "WHERE $where GROUP BY k ORDER BY k", $bind)),
                // A species counts at its first call inside the period.
                'species' => $tidy(rows($db,
                    "SELECT k, COUNT(*) AS n FROM (SELECT ".$k("MIN(Date||' '||Time)")." AS k "
                  . "FROM detections WHERE $where GROUP BY Sci_Name) GROUP BY k ORDER BY k", $bind)),
            ];
        };
        $current = $counts($start, $through, $through === $anchor);
        $previous = $counts($prevStart, $prevEnd, false);
        birdnetRespond($db, $educatorScope, [
            'period' => $period,
            'start' => $start,               // station clock, 'Y-m-d H:i:s'
            'end' => $end,                   // end of the period (exclusive)
            'through' => $through,           // where the current line stops
            'complete' => $through === $end, // a finished period (yesterday, ...)
            'bucket_seconds' => $bucket,
            'buckets' => $count,
            'detections' => $current['detections'],
            'species' => $current['species'],
            'compare' => [
                'start' => $prevStart,
                'end' => $prevEnd,
                'detections' => $previous['detections'],
                'species' => $previous['species'],
            ],
            'is_today' => $ctx['is_today'],
            'as_of' => date('c'),
        ]);
        break;
    }

    case 'stats': {
        $ctx = dateContext($db, $educatorScope);
        $bind = [':anchor' => $ctx['anchor']];
        $total       = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)", $bind)['n'] ?? 0);
        educator_store_test_hook('birdnet-stats-after-total');
        $species     = (int)(one($db, "SELECT COUNT(DISTINCT Sci_Name) AS n FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)", $bind)['n'] ?? 0);
        $day         = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE Date = :d", [':d' => $ctx['date']])['n'] ?? 0);
        $daySpec     = (int)(one($db, "SELECT COUNT(DISTINCT Sci_Name) AS n FROM detections WHERE Date = :d", [':d' => $ctx['date']])['n'] ?? 0);
        $lastHour    = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE ".windowClause(1), $bind)['n'] ?? 0);
        $week        = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE ".windowClause(168), $bind)['n'] ?? 0);
        $weekSpec    = (int)(one($db, "SELECT COUNT(DISTINCT Sci_Name) AS n FROM detections WHERE ".windowClause(168), $bind)['n'] ?? 0);
        $first       = one($db, "SELECT MIN(Date) AS d FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)", $bind);
        birdnetRespond($db, $educatorScope, [
            'totals'    => ['detections' => $total, 'species' => $species],
            'today'     => ['detections' => $day, 'species' => $daySpec],
            'last_hour' => ['detections' => $lastHour],
            'week'      => ['detections' => $week,  'species' => $weekSpec],
            'started'   => $first['d'] ?? null,
            'date'      => $ctx['date'],
            'station_date' => $ctx['today'],
            'is_today'  => $ctx['is_today'],
            'anchor'    => $ctx['anchor'],
            'as_of'     => date('c'),
        ]);
        break;
    }

    case 'lifelist': {
        // n = total calls (matches the `recent` action's alias so the
        // frontend can read either response interchangeably).
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, MIN(Date||' '||Time) AS first_seen, "
        . "       MAX(Date||' '||Time) AS last_seen, COUNT(*) AS n, MAX(Confidence) AS best_conf "
        . "FROM detections GROUP BY Sci_Name ORDER BY first_seen ASC"
        );
        birdnetRespond($db, $educatorScope, ['species' => $rs, 'as_of' => date('c')]);
        break;
    }

    case 'ebird': {
        // Owner's eBird life list, imported into its own table so station
        // queries on `detections` never see it. Locations and coordinates
        // stay private: only species, dates and state codes leave the Pi.
        $has = (int)$db->querySingle(
            "SELECT COUNT(*) FROM main.sqlite_master WHERE type='table' AND name='ebird_sightings'"
        );
        $rs = $has ? rows($db,
          "SELECT Sci_Name AS sci, MAX(Com_Name) AS com, MIN(Date) AS first, MAX(Date) AS last, "
        . "       COUNT(DISTINCT Submission_ID) AS checklists, "
        . "       GROUP_CONCAT(DISTINCT State) AS regions, MIN(Taxon_Order) AS taxon_order "
        . "FROM main.ebird_sightings GROUP BY Sci_Name ORDER BY taxon_order ASC, sci ASC"
        ) : [];
        $imported = $has
            ? $db->querySingle("SELECT MAX(Imported_At) FROM main.ebird_sightings")
            : null;
        birdnetRespond($db, $educatorScope, [
            'species' => $rs, 'imported' => $imported, 'as_of' => date('c'),
        ]);
        break;
    }

    case 'recent': {
        // Cap raised to 1,000,000 hours (~114 years) so the frontend's
        // "ALL" button can turn off the time filter without needing a
        // separate code path.
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($db, $educatorScope);
        $window = recentWindow(
            $db,
            $hours,
            $ctx,
            $RESET_AT_MIDNIGHT,
            $educatorScope !== null
        );
        $where = $window['where'];
        $bind = $window['bind'];
        // species-collapsed view: one row per species seen in the window,
        // with the file of its highest-confidence detection inside the window.
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, COUNT(*) AS n, MAX(Confidence) AS best_conf, "
        . "       MAX(Date||' '||Time) AS last_seen "
        . "FROM detections "
        . "WHERE $where "
        . "GROUP BY Sci_Name ORDER BY last_seen DESC",
          $bind
        );
        // for each row, attach the file of the top-confidence detection in the window
        foreach ($rs as &$r) {
            $best = one($db,
              "SELECT detection_id, File_Name AS file, Date AS d, Time AS t, Confidence AS conf "
            . "FROM detections "
            . "WHERE Sci_Name = :sn "
            . "AND $where "
            . "ORDER BY Confidence DESC LIMIT 1",
              array_merge([':sn' => $r['sci']], $bind)
            );
            $r['top_file'] = $best['file'] ?? null;
            $r['detection_id'] = isset($best['detection_id']) ? (int)$best['detection_id'] : null;
            $r['top_at']   = isset($best['d']) ? ($best['d'].' '.$best['t']) : null;
        }
        birdnetRespond($db, $educatorScope, [
            'hours' => $hours, 'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'anchor' => $ctx['anchor'],
            'reset_at_midnight' => $window['reset_at_midnight'],
            'midnight_clamped' => $window['midnight_clamped'],
            'window_start' => $window['window_start'],
            'species' => $rs, 'site_name' => publicSiteName($CONF_PATH), 'as_of' => date('c')
        ]);
        break;
    }

    case 'species': {
        $sci = $_GET['sci'] ?? '';
        if ($sci === '') { http_response_code(400); birdnetRespond($db, $educatorScope, ['error' => 'sci= required']); break; }
        $limit = max(1, min(1000, (int)($_GET['limit'] ?? 500)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $binding = $correctionIdentity ? detection_correction_binding_sql($db, false, $correctionStream) : 'NULL';
        $detections = rows($db,
          "SELECT detection_id, Date AS d, Time AS t, File_Name AS file, Confidence AS conf, $binding AS binding "
        . "FROM detections d WHERE Sci_Name = :sn ORDER BY Date DESC, Time DESC "
        . "LIMIT ".$limit." OFFSET ".$offset,
          [':sn' => $sci]
        );
        foreach ($detections as &$detection) {
            if ($correctionIdentity && $detection['binding'] !== null) {
                $detection['correction_key'] = detection_correction_key($correctionIdentity, $sci, $detection);
            }
            unset($detection['binding']);
        }
        unset($detection);
        $summary = one($db,
          "SELECT Com_Name AS com, COUNT(*) AS total, MIN(Date||' '||Time) AS first_seen, "
        . "       MAX(Date||' '||Time) AS last_seen, MAX(Confidence) AS best_conf "
        . "FROM detections WHERE Sci_Name = :sn",
          [':sn' => $sci]
        );
        birdnetRespond($db, $educatorScope, [
            'sci' => $sci,
            'summary' => $summary,
            'detections' => $detections,
            'page' => ['limit' => $limit, 'offset' => $offset, 'returned' => count($detections)],
        ]);
        break;
    }

    case 'timeseries': {
        // Aggregated time-bucketed counts for the stats charts.
        //   daily   - last $days days, detections + unique species per day
        //   by_hour - detections grouped by hour of day, last 30 days
        // The frontend backfills missing dates with zero - sparse data days
        // are otherwise dropped by the GROUP BY.
        $days = max(1, min(90, (int)($_GET['days'] ?? 30)));
        $seriesAnchor = $educatorScope !== null
            ? (one($db, 'SELECT MAX(Date) AS d FROM detections')['d'] ?? date('Y-m-d'))
            : (one($db, "SELECT DATE('now','localtime') AS d")['d'] ?? date('Y-m-d'));
        $daily = rows($db,
          "SELECT Date AS date, COUNT(*) AS detections, COUNT(DISTINCT Sci_Name) AS species "
        . "FROM detections "
        . "WHERE Date >= DATE(:series_anchor,'-".($days - 1)." day') AND Date<=:series_anchor "
        . "GROUP BY Date ORDER BY Date"
          , [':series_anchor' => $seriesAnchor]
        );
        $by_hour = rows($db,
          "SELECT CAST(strftime('%H', Time) AS INT) AS hour, COUNT(*) AS detections "
        . "FROM detections "
        . "WHERE Date >= DATE(:series_anchor,'-30 day') AND Date<=:series_anchor "
        . "GROUP BY hour ORDER BY hour"
          , [':series_anchor' => $seriesAnchor]
        );
        birdnetRespond($db, $educatorScope, [
            'days'    => $days,
            'daily'   => $daily,
            'by_hour' => $by_hour,
            'as_of'   => date('c'),
        ]);
        break;
    }

    case 'firstseen': {
        // Most recent additions to the life list - first detection per
        // species, sorted by first_seen DESC. Powers the "First Detections"
        // section on the stats view.
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 10)));
        $ctx = dateContext($db, $educatorScope);
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, MIN(Date||' '||Time) AS first_seen, "
        . "       COUNT(*) AS total "
        . "FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor) "
        . "GROUP BY Sci_Name ORDER BY first_seen DESC LIMIT :lim",
          [':anchor' => $ctx['anchor'], ':lim' => $limit]
        );
        birdnetRespond($db, $educatorScope, [
            'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'species' => $rs, 'as_of' => date('c')
        ]);
        break;
    }

    case 'calendar': {
        // Small date index for the Stats calendar. Counts let the UI mark
        // days with detections without guessing from the currently selected
        // window, while empty days remain selectable and honest.
        $today = one($db, "SELECT DATE('now','localtime') AS d")['d'] ?? date('Y-m-d');
        $rs = rows($db,
          "SELECT Date AS date, COUNT(*) AS detections, "
        . "COUNT(DISTINCT Sci_Name) AS species FROM detections "
        . "WHERE Date <= :today GROUP BY Date ORDER BY Date",
          [':today' => $today]
        );
        birdnetRespond($db, $educatorScope, [
            'station_date' => $today,
            'first_date' => $rs[0]['date'] ?? null,
            'last_date' => $rs ? $rs[count($rs) - 1]['date'] : null,
            'days' => $rs,
            'as_of' => date('c'),
        ]);
        break;
    }

    case 'rhythm': {
        // Minute-of-day pulse for the stats window. Short windows and 24H show
        // one selected day against the preceding week's average. 7D shows the
        // average daily shape of that seven-day block against the seven days
        // immediately before it. ALL intentionally returns the selected day:
        // the global date pager can then walk the station history day by day.
        $days = max(1, min(30, (int)($_GET['days'] ?? 7)));
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($db, $educatorScope);
        // Slot 0..1439 = hour*60 + minute.
        $slot = "(CAST(strftime('%H', Time) AS INT) * 60 "
              . "+ CAST(strftime('%M', Time) AS INT))";
        $day = $ctx['date'];
        $isToday = $ctx['is_today'];
        $mode = $hours === 168 ? 'week' : ($hours >= 1000000 ? 'all-day' : 'day');
        if ($mode === 'week') {
            $today = rows($db,
              "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / 7, 2) AS detections "
            . "FROM detections WHERE DATETIME(Date||' '||Time) > DATETIME(:anchor,'-168 hours') "
            . "AND DATETIME(Date||' '||Time) <= DATETIME(:anchor) GROUP BY slot ORDER BY slot",
              [':anchor' => $ctx['anchor']]
            );
            $avg = rows($db,
              "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / 7, 2) AS avg "
            . "FROM detections WHERE DATETIME(Date||' '||Time) > DATETIME(:anchor,'-336 hours') "
            . "AND DATETIME(Date||' '||Time) <= DATETIME(:anchor,'-168 hours') GROUP BY slot ORDER BY slot",
              [':anchor' => $ctx['anchor']]
            );
        } else {
            $today = rows($db,
              "SELECT $slot AS slot, COUNT(*) AS detections "
            . "FROM detections WHERE Date = :d GROUP BY slot ORDER BY slot",
              [':d' => $day]
            );
            $avg = rows($db,
              "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / ".$days.", 2) AS avg "
            . "FROM detections WHERE Date >= DATE(:d,'-".$days." day') AND Date < :d "
            . "GROUP BY slot ORDER BY slot",
              [':d' => $day]
            );
        }
        // The station's own current slot: the frontend draws the live day's
        // line only up to it. A past day is complete, so its line runs the
        // whole way.
        $nb = one($db, "SELECT (CAST(strftime('%H','now','localtime') AS INT) * 60 "
                     . "+ CAST(strftime('%M','now','localtime') AS INT)) AS s");
        $nowSlot = ($isToday && $mode !== 'week') ? (int)($nb['s'] ?? 1439) : 1439;
        $rangeStart = $hours <= 1 ? max(0, $nowSlot - 59)
                    : ($hours <= 12 ? max(0, $nowSlot - 719) : 0);
        $rangeEnd = $hours <= 12 ? $nowSlot : 1439;
        birdnetRespond($db, $educatorScope, [
            'days'     => $days,
            'hours'    => $hours,
            'mode'     => $mode,
            'date'     => $day,
            'station_date' => $ctx['today'],
            'is_today' => $isToday,
            'slots'    => 1440,
            'today'    => $today,
            'avg'      => $avg,
            'now_slot' => $nowSlot,
            'now_hour' => intdiv($nowSlot, 60),
            'range_start_slot' => $rangeStart,
            'range_end_slot' => $rangeEnd,
            'as_of'    => date('c'),
        ]);
        break;
    }

    case 'hourly': {
        // Species-by-hour ledger for one calendar day (the station's local
        // date): the day's top species, each with per-hour detection counts.
        // Hours with no rows are absent - the frontend backfills zeros, same
        // convention as timeseries. Powers the hourly tab on the stats view.
        // "Today" comes from SQLite's localtime, the same clock the rows
        // were written against and the same one the rhythm query uses.
        // PHP's date() follows date.timezone, which on a stock Pi is UTC:
        // taking today from there puts a US station a day ahead every
        // evening and the ledger reads empty.
        $ctx = dateContext($db, $educatorScope);
        $today = $ctx['today'];
        $date = $ctx['date'];
        $limit = max(1, min(30, (int)($_GET['limit'] ?? 15)));
        // Optional &days=N widens the ledger to the N calendar days ending on
        // $date (the /Graphs time-of-day heatmap). Without it the query is
        // unchanged: exactly one day. $days is an int clamped to 1..90, so
        // interpolating it into the SQL below is safe.
        $days = max(1, min(90, (int)($_GET['days'] ?? 1)));
        $range = $days === 1
            ? "Date = :d"
            : "Date > DATE(:d,'-".$days." day') AND Date <= :d";
        $rs = rows($db,
          "WITH top AS ( "
        . "  SELECT Sci_Name FROM detections WHERE ".$range." "
        . "  GROUP BY Sci_Name ORDER BY COUNT(*) DESC, Sci_Name ASC LIMIT :lim "
        . ") "
        . "SELECT d.Sci_Name AS sci, d.Com_Name AS com, "
        . "       CAST(strftime('%H', d.Time) AS INT) AS hour, COUNT(*) AS n "
        . "FROM detections d JOIN top ON top.Sci_Name = d.Sci_Name "
        . "WHERE d.".$range." GROUP BY d.Sci_Name, hour",
          [':d' => $date, ':lim' => $limit]
        );
        // Pivot to one entry per species, ordered by the day's total.
        $species = [];
        foreach ($rs as $r) {
            $sci = $r['sci'];
            if (!isset($species[$sci])) {
                $species[$sci] = ['sci' => $sci, 'com' => $r['com'], 'total' => 0, 'hours' => []];
            }
            $species[$sci]['hours'][] = ['hour' => (int)$r['hour'], 'n' => (int)$r['n']];
            $species[$sci]['total'] += (int)$r['n'];
        }
        $species = array_values($species);
        usort($species, function ($a, $b) {
            return $b['total'] <=> $a['total'] ?: strcmp($a['sci'], $b['sci']);
        });
        // Sun lines cover the days that actually have detections in range,
        // so "All" on a young station doesn't stretch back 90 empty days.
        $sun = null;
        if (isset($_GET['sun'])) {
            $first = one($db, "SELECT MIN(Date) AS d FROM detections WHERE ".$range, [':d' => $date])['d'] ?? null;
            $sun = sunTimes($db, $CONF_PATH, is_string($first) ? $first : $date, $date);
        }
        birdnetRespond($db, $educatorScope, [
            'date'    => $date,
            'days'    => $days,
            'sun'     => $sun,
            'station_date' => $today,
            'is_today' => $date === $today,
            'anchor_hour' => $date === $today
                ? (int)(one($db, "SELECT CAST(strftime('%H','now','localtime') AS INT) AS h")['h'] ?? 23)
                : 23,
            'species' => $species,
            'as_of'   => date('c'),
        ]);
        break;
    }

    default:
        http_response_code(404);
        birdnetRespond($db, $educatorScope, ['error' => 'unknown action']);
}
