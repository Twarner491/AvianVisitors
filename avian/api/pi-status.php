<?php
// AvianVisitors - public Raspberry Pi health facade for the /PiStatus page.
// Fetched at /avian/api/pi-status.php (no actions; one JSON document).
//
// The site is public, so this endpoint is deliberately narrower than the
// admin-only birdnet-status.php: hardware health only. It never returns the
// hostname, IP addresses, MAC addresses, birdnet.conf values (lat/long, API
// keys), journal logs, or anything that can change state. Process names in
// the "top" list are command names only (no arguments, no paths).
//
// Everything is read from /proc and /sys, plus `vcgencmd` when present
// (the caddy user that runs php-fpm is in the video group, which is what
// vcgencmd needs). Each probe degrades to null instead of failing the page.

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');

// Path layout: /home/{USER}/BirdNET-Pi/avian/api/pi-status.php
$BIRDNETPI_DIR = dirname(__DIR__, 2);
$BIRDSONGS_DIR = dirname(__DIR__, 3) . '/BirdSongs';
$DB_PATH       = "$BIRDNETPI_DIR/scripts/birds.db";
$STREAM_DIR    = "$BIRDSONGS_DIR/StreamData";

function ps_read(string $path): ?string {
    if (!is_readable($path)) return null;
    $raw = @file_get_contents($path);
    return $raw === false ? null : $raw;
}

// Run a fixed argv (never a shell string) with a hard time limit.
function ps_run(array $argv, float $timeout = 2.0): ?string {
    if (!is_executable($argv[0])) return null;
    $pipes = [];
    $p = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($p)) return null;
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $out = '';
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $chunk = stream_get_contents($pipes[1]);
        if (is_string($chunk)) $out .= $chunk;
        $st = proc_get_status($p);
        if (!$st['running']) { $out .= (string)stream_get_contents($pipes[1]); break; }
        usleep(20000);
    }
    $st = proc_get_status($p);
    if ($st['running']) { proc_terminate($p); }
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    return trim($out);
}

function ps_find(array $candidates): ?string {
    foreach ($candidates as $c) if (is_executable($c)) return $c;
    return null;
}

// ---------- CPU ----------
function cpu_ticks(): array {
    $out = [];
    foreach (explode("\n", (string)ps_read('/proc/stat')) as $line) {
        if (!preg_match('/^(cpu\d*)\s+(.*)$/', $line, $m)) continue;
        $v = array_map('intval', preg_split('/\s+/', trim($m[2])));
        // user nice system idle iowait irq softirq steal
        $idle = ($v[3] ?? 0) + ($v[4] ?? 0);
        $total = array_sum(array_slice($v, 0, 8));
        $out[$m[1]] = [$idle, $total];
    }
    return $out;
}

function cpu_usage(): array {
    $a = cpu_ticks();
    usleep(250000);   // 1/4 s sample: short enough for a php-fpm worker
    $b = cpu_ticks();
    $pct = function (string $k) use ($a, $b): ?float {
        if (!isset($a[$k], $b[$k])) return null;
        $dt = $b[$k][1] - $a[$k][1];
        $di = $b[$k][0] - $a[$k][0];
        return $dt > 0 ? round(100 * (1 - $di / $dt), 1) : 0.0;
    };
    $cores = [];
    foreach (array_keys($b) as $k) {
        if ($k === 'cpu') continue;
        $i = (int)substr($k, 3);
        $cores[$i] = ['usage_pct' => $pct($k), 'freq_mhz' => null];
        $f = ps_read("/sys/devices/system/cpu/cpu$i/cpufreq/scaling_cur_freq");
        if ($f !== null) $cores[$i]['freq_mhz'] = (int)round((int)trim($f) / 1000);
    }
    ksort($cores);
    $minF = ps_read('/sys/devices/system/cpu/cpu0/cpufreq/cpuinfo_min_freq');
    $maxF = ps_read('/sys/devices/system/cpu/cpu0/cpufreq/cpuinfo_max_freq');
    $gov  = ps_read('/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor');
    return [
        'usage_pct' => $pct('cpu'),
        'cores'     => array_values($cores),
        'count'     => count($cores),
        'min_mhz'   => $minF !== null ? (int)round((int)trim($minF) / 1000) : null,
        'max_mhz'   => $maxF !== null ? (int)round((int)trim($maxF) / 1000) : null,
        'governor'  => $gov !== null ? trim($gov) : null,
        'load'      => sys_getloadavg() ?: null,
    ];
}

// ---------- temperature / power (vcgencmd) ----------
function thermal(): array {
    $zones = [];
    foreach (glob('/sys/class/thermal/thermal_zone*') ?: [] as $z) {
        $t = ps_read("$z/temp");
        if ($t === null || trim($t) === '') continue;
        $type = trim((string)ps_read("$z/type")) ?: basename($z);
        $zones[] = ['name' => $type, 'c' => round((int)trim($t) / 1000, 1)];
    }
    return $zones;
}

// get_throttled bit meanings (Raspberry Pi firmware).
const THROTTLE_BITS = [
    0  => ['under_voltage',   'now'],
    1  => ['freq_capped',     'now'],
    2  => ['throttled',       'now'],
    3  => ['soft_temp_limit', 'now'],
    16 => ['under_voltage',   'since_boot'],
    17 => ['freq_capped',     'since_boot'],
    18 => ['throttled',       'since_boot'],
    19 => ['soft_temp_limit', 'since_boot'],
];

function firmware(): array {
    $vc = ps_find(['/usr/bin/vcgencmd', '/opt/vc/bin/vcgencmd']);
    $out = ['available' => $vc !== null, 'throttled' => null, 'volts' => null,
            'arm_mhz' => null, 'gpu_temp_c' => null, 'pmic_temp_c' => null];
    if ($vc === null) return $out;

    $thr = ps_run([$vc, 'get_throttled']);
    if ($thr !== null && preg_match('/throttled=(0x[0-9a-fA-F]+)/', $thr, $m)) {
        $bits = hexdec($m[1]);
        $flags = ['now' => [], 'since_boot' => []];
        foreach (THROTTLE_BITS as $bit => [$name, $when]) {
            $flags[$when][$name] = (bool)($bits & (1 << $bit));
        }
        $out['throttled'] = ['raw' => $m[1], 'now' => $flags['now'], 'since_boot' => $flags['since_boot']];
    }
    $v = ps_run([$vc, 'measure_volts', 'core']);
    if ($v !== null && preg_match('/volt=([\d.]+)V/', $v, $m)) $out['volts'] = (float)$m[1];
    $c = ps_run([$vc, 'measure_clock', 'arm']);
    if ($c !== null && preg_match('/=(\d+)/', $c, $m)) $out['arm_mhz'] = (int)round((int)$m[1] / 1e6);
    $t = ps_run([$vc, 'measure_temp']);
    if ($t !== null && preg_match("/temp=([\d.]+)/", $t, $m)) $out['gpu_temp_c'] = (float)$m[1];
    // Pi 5 only: the power-management chip's own sensor.
    $pt = ps_run([$vc, 'measure_temp', 'pmic']);
    if ($pt !== null && preg_match("/temp=([\d.]+)/", $pt, $m)) $out['pmic_temp_c'] = (float)$m[1];
    return $out;
}

// ---------- memory / disk ----------
function memory(): array {
    $info = (string)ps_read('/proc/meminfo');
    $kb = function (string $k) use ($info): int {
        return preg_match('/^' . $k . ':\s+(\d+)/m', $info, $m) ? (int)$m[1] * 1024 : 0;
    };
    $total = $kb('MemTotal'); $avail = $kb('MemAvailable');
    $swapT = $kb('SwapTotal'); $swapF = $kb('SwapFree');
    return [
        'total_bytes'     => $total,
        'used_bytes'      => $total - $avail,
        'available_bytes' => $avail,
        'cached_bytes'    => $kb('Cached') + $kb('Buffers'),
        'used_pct'        => $total ? round(($total - $avail) / $total * 100, 1) : null,
        'swap_total_bytes'=> $swapT,
        'swap_used_bytes' => $swapT - $swapF,
        'swap_used_pct'   => $swapT ? round(($swapT - $swapF) / $swapT * 100, 1) : null,
    ];
}

function disk(string $label, string $path): ?array {
    if (!is_dir($path)) return null;
    $t = @disk_total_space($path); $f = @disk_free_space($path);
    if (!$t) return null;
    return [
        'label'       => $label,
        'total_bytes' => (int)$t,
        'free_bytes'  => (int)$f,
        'used_pct'    => round(($t - $f) / $t * 100, 1),
    ];
}

// ---------- network (byte counters only; no addresses) ----------
function network(): array {
    $ifs = [];
    foreach (array_slice(explode("\n", (string)ps_read('/proc/net/dev')), 2) as $line) {
        if (!preg_match('/^\s*([^:\s]+):\s*(.*)$/', $line, $m)) continue;
        $name = $m[1];
        if ($name === 'lo' || preg_match('/^(docker|veth|br-|virbr)/', $name)) continue;
        $v = preg_split('/\s+/', trim($m[2]));
        $state = trim((string)ps_read("/sys/class/net/$name/operstate"));
        // Skip idle placeholder interfaces (never up, never carried traffic).
        if ($state !== 'up' && (int)($v[0] ?? 0) === 0 && (int)($v[8] ?? 0) === 0) continue;
        $ifs[$name] = [
            'name'     => $name,
            'kind'     => is_dir("/sys/class/net/$name/wireless") ? 'wifi' : 'wired',
            'up'       => $state === 'up',
            'rx_bytes' => (int)($v[0] ?? 0),
            'tx_bytes' => (int)($v[8] ?? 0),
            'signal_dbm' => null,
            'link_quality' => null,
        ];
    }
    // /proc/net/wireless: "wlan0: 0000   58.  -52.  -256 ..."
    foreach (array_slice(explode("\n", (string)ps_read('/proc/net/wireless')), 2) as $line) {
        if (!preg_match('/^\s*([^:\s]+):\s+\S+\s+([\d.]+)\s+(-?[\d.]+)/', $line, $m)) continue;
        if (!isset($ifs[$m[1]])) continue;
        $ifs[$m[1]]['link_quality'] = (int)round((float)$m[2] / 70 * 100);
        $ifs[$m[1]]['signal_dbm']   = (int)round((float)$m[3]);
    }
    return array_values($ifs);
}

// ---------- system ----------
function os_name(): ?string {
    $raw = (string)ps_read('/etc/os-release');
    return preg_match('/^PRETTY_NAME="?([^"\n]*)"?/m', $raw, $m) ? $m[1] : null;
}

function top_processes(int $n = 6): array {
    $ps = ps_find(['/usr/bin/ps', '/bin/ps']);
    if ($ps === null) return [];
    $raw = ps_run([$ps, '-eo', 'comm=,pcpu=,pmem=,rss=', '--sort=-pcpu']);
    if ($raw === null) return [];
    $out = [];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^(.+?)\s+([\d.]+)\s+([\d.]+)\s+(\d+)$/', trim($line), $m)) continue;
        if ($m[1] === 'ps') continue;   // that's us asking
        $out[] = ['name' => substr($m[1], 0, 32), 'cpu_pct' => (float)$m[2],
                  'mem_pct' => (float)$m[3], 'rss_bytes' => (int)$m[4] * 1024];
        if (count($out) >= $n) break;
    }
    return $out;
}

// Up/down only - no logs, no restart. These are the station's own units.
const STATION_UNITS = [
    'birdnet_recording'  => 'Recording',
    'birdnet_analysis'   => 'Analysis',
    'birdnet_stats'      => 'Stats',
    'birdnet_log'        => 'Log',
    'livestream'         => 'Live stream',
    'spectrogram_viewer' => 'Spectrogram',
    'caddy'              => 'Web server',
];

function services(): array {
    $sc = ps_find(['/usr/bin/systemctl', '/bin/systemctl']);
    if ($sc === null) return [];
    $raw = ps_run(array_merge([$sc, 'is-active'], array_keys(STATION_UNITS)));
    if ($raw === null) return [];
    $states = explode("\n", $raw);
    $out = [];
    $i = 0;
    foreach (STATION_UNITS as $unit => $label) {
        $out[] = ['unit' => $unit, 'label' => $label, 'state' => (trim($states[$i++] ?? '') ?: 'unknown')];
    }
    return $out;
}

function recorder(string $streamDir, string $db): array {
    $newest = null;
    if (is_dir($streamDir)) {
        foreach (@scandir($streamDir) ?: [] as $f) {
            if (!preg_match('/\.(wav|mp3|raw)$/i', $f)) continue;
            $m = (int)@filemtime("$streamDir/$f");
            if ($newest === null || $m > $newest) $newest = $m;
        }
    }
    return [
        'newest_audio_age_s' => $newest !== null ? time() - $newest : null,
        'db_modified_age_s'  => is_file($db) ? time() - (int)filemtime($db) : null,
        'db_size_bytes'      => is_file($db) ? (int)filesize($db) : null,
    ];
}

$up = ps_read('/proc/uptime');
$upSec = $up !== null ? (int)(float)explode(' ', trim($up))[0] : null;
$model = ps_read('/proc/device-tree/model');

echo json_encode([
    'board' => [
        'model'   => $model !== null ? rtrim($model, "\0\n") : null,
        'os'      => os_name(),
        'kernel'  => php_uname('r'),
        'arch'    => php_uname('m'),
        'uptime_s'=> $upSec,
        'boot'    => $upSec !== null ? date('c', time() - $upSec) : null,
    ],
    'cpu'       => cpu_usage(),
    'thermal'   => thermal(),
    'firmware'  => firmware(),
    'memory'    => memory(),
    // Recordings usually sit on the same card as the system; only list the
    // BirdSongs folder separately when it's on its own drive.
    'disks'     => array_values(array_filter([
        disk('System (SD card)', '/'),
        (is_dir($BIRDSONGS_DIR) && (@stat($BIRDSONGS_DIR)['dev'] ?? 0) !== (@stat('/')['dev'] ?? 0))
            ? disk('Bird recordings', $BIRDSONGS_DIR) : null,
    ])),
    'network'   => network(),
    'processes' => [
        'count' => count(glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: []),
        'top'   => top_processes(),
    ],
    'services'  => services(),
    'station'   => recorder($STREAM_DIR, $DB_PATH),
    'as_of'     => date('c'),
], JSON_UNESCAPED_SLASHES);
