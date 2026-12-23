<?php
// Weather at the listening station, for the More view's Period Total card.
// Reached only through birdnet-api.php?action=weather (Caddy does not serve
// this file directly).
//
// The Pi asks Open-Meteo (free, no API key) for the weather at its own
// LATITUDE/LONGITUDE from birdnet.conf. The coordinates are rounded to two
// decimals (about 1 km) before they leave the Pi, and they are never put in
// the JSON this returns: only temperatures, rain, wind and sky.
//
//   ?action=weather&from=YYYY-MM-DD&to=YYYY-MM-DD
//     current - conditions now (temperature, sky, wind, humidity)
//     days    - one row per station-local day from..to (high, low, rain,
//               strongest wind, the day's main weather)
//
// Units are US (F, mph, inches) unless birdnet.conf has WEATHER_UNITS=metric.
// Answers are cached on the Pi (current: 10 minutes, days: 15 minutes for a
// range that includes today, 6 hours otherwise), and an old cached answer is
// used if Open-Meteo can't be reached.

declare(strict_types=1);

const AVIAN_WEATHER_FORECAST = 'https://api.open-meteo.com/v1/forecast';
const AVIAN_WEATHER_HISTORY = 'https://historical-forecast-api.open-meteo.com/v1/forecast';
const AVIAN_WEATHER_RESPONSE_MAX = 524288;
const AVIAN_WEATHER_MAX_DAYS = 800;      // this year + all of last year
const AVIAN_WEATHER_RECENT_DAYS = 60;    // older days come from the history host

function avian_weather_cache_dir(): string {
    $override = getenv('AV_WEATHER_CACHE');
    $dir = is_string($override) && $override !== ''
        ? $override
        : rtrim(sys_get_temp_dir(), '/') . '/avian-weather';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

// GET a JSON document from Open-Meteo, through a small file cache. Returns
// the decoded array, or null when there is neither a fresh answer nor an
// old cached one.
function avian_weather_get(string $url, int $ttl): ?array {
    $file = avian_weather_cache_dir() . '/' . sha1($url) . '.json';
    $cached = null;
    if (is_file($file)) {
        $decoded = json_decode((string)@file_get_contents($file), true);
        if (is_array($decoded)) {
            $cached = $decoded;
            if (time() - (int)@filemtime($file) < $ttl) return $cached;
        }
    }
    if (getenv('AV_WEATHER_OFFLINE') === '1' || !function_exists('curl_init')) return $cached;
    $handle = curl_init($url);
    if ($handle === false) return $cached;
    $body = '';
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'BirdNET-Pi AvianVisitors',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > AVIAN_WEATHER_RESPONSE_MAX) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
        curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
    }
    $completed = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $decoded = $completed === true ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($decoded) || !empty($decoded['error'])) return $cached;
    // Write then rename, so a reader never sees half a file.
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $body) !== false) @rename($tmp, $file);
    return $decoded;
}

// WMO weather codes (what Open-Meteo returns) as a few words.
function avian_weather_sky(?int $code): ?string {
    if ($code === null) return null;
    return match (true) {
        $code === 0 => 'clear',
        $code === 1 => 'mostly clear',
        $code === 2 => 'partly cloudy',
        $code === 3 => 'overcast',
        $code === 45 || $code === 48 => 'fog',
        $code >= 51 && $code <= 57 => 'drizzle',
        $code >= 61 && $code <= 67 => 'rain',
        $code >= 71 && $code <= 77 => 'snow',
        $code >= 80 && $code <= 82 => 'showers',
        $code === 85 || $code === 86 => 'snow showers',
        $code >= 95 => 'thunderstorms',
        default => null,
    };
}

function avian_weather_units(string $confPath): array {
    $metric = false;
    if (is_readable($confPath) && !is_dir($confPath)) {
        foreach ((array)@file($confPath, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\s*(?:export\s+)?WEATHER_UNITS\s*=\s*["\']?(\w+)/', (string)$line, $m) === 1) {
                $metric = strtolower($m[1]) === 'metric';
            }
        }
    }
    return $metric
        ? ['query' => [], 'temp' => '°C', 'wind' => 'km/h', 'rain' => 'mm']
        : ['query' => ['temperature_unit' => 'fahrenheit', 'wind_speed_unit' => 'mph',
                       'precipitation_unit' => 'inch'],
           'temp' => '°F', 'wind' => 'mph', 'rain' => 'in'];
}

function avian_weather_days(array $base, string $host, string $from, string $to, int $ttl): array {
    $query = $base + [
        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,wind_speed_10m_max',
        'start_date' => $from,
        'end_date' => $to,
    ];
    $json = avian_weather_get($host . '?' . http_build_query($query), $ttl);
    $d = is_array($json['daily'] ?? null) ? $json['daily'] : [];
    $num = static fn($v) => is_numeric($v) ? round((float)$v, 2) : null;
    $out = [];
    foreach ((array)($d['time'] ?? []) as $i => $date) {
        if (!is_string($date)) continue;
        $code = $d['weather_code'][$i] ?? null;
        $out[$date] = [
            'date' => $date,
            'hi' => $num($d['temperature_2m_max'][$i] ?? null),
            'lo' => $num($d['temperature_2m_min'][$i] ?? null),
            'rain' => $num($d['precipitation_sum'][$i] ?? null),
            'wind' => $num($d['wind_speed_10m_max'][$i] ?? null),
            'code' => is_numeric($code) ? (int)$code : null,
            'sky' => avian_weather_sky(is_numeric($code) ? (int)$code : null),
        ];
    }
    return $out;
}

function avian_weather_respond(string $confPath, array $get): void {
    header('Cache-Control: public, max-age=300');
    $reply = static function (int $status, array $body): void {
        http_response_code($status);
        echo json_encode($body);
    };
    $lat = publicConfigNumber($confPath, 'LATITUDE', -90, 90);
    $lon = publicConfigNumber($confPath, 'LONGITUDE', -180, 180);
    if ($lat === null || $lon === null || ($lat == 0.0 && $lon == 0.0)) {
        $reply(200, ['available' => false, 'reason' => 'station location not set']);
        return;
    }
    $date = static function ($v): ?DateTimeImmutable {
        if (!is_string($v) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $v) !== 1) return null;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
        return ($d && $d->format('Y-m-d') === $v) ? $d : null;
    };
    $from = $date($get['from'] ?? null);
    $to = $date($get['to'] ?? null);
    if ($from === null || $to === null || $from > $to
        || $from < new DateTimeImmutable('2022-01-01', new DateTimeZone('UTC'))
        || (int)$from->diff($to)->days >= AVIAN_WEATHER_MAX_DAYS) {
        $reply(400, ['error' => 'from and to must be YYYY-MM-DD, 2022 or later, from <= to']);
        return;
    }
    $units = avian_weather_units($confPath);
    $base = [
        'latitude' => number_format($lat, 2, '.', ''),
        'longitude' => number_format($lon, 2, '.', ''),
        'timezone' => 'auto',
    ] + $units['query'];

    // Conditions now.
    $now = avian_weather_get(AVIAN_WEATHER_FORECAST . '?' . http_build_query($base + [
        'current' => 'temperature_2m,apparent_temperature,relative_humidity_2m,weather_code,'
                   . 'wind_speed_10m,wind_gusts_10m,precipitation,is_day',
    ]), 600);
    $current = null;
    if (is_array($now['current'] ?? null)) {
        $c = $now['current'];
        $code = is_numeric($c['weather_code'] ?? null) ? (int)$c['weather_code'] : null;
        $current = [
            'time' => is_string($c['time'] ?? null) ? $c['time'] : null,
            'temp' => is_numeric($c['temperature_2m'] ?? null) ? round((float)$c['temperature_2m'], 1) : null,
            'feels' => is_numeric($c['apparent_temperature'] ?? null) ? round((float)$c['apparent_temperature'], 1) : null,
            'humidity' => is_numeric($c['relative_humidity_2m'] ?? null) ? (int)$c['relative_humidity_2m'] : null,
            'wind' => is_numeric($c['wind_speed_10m'] ?? null) ? round((float)$c['wind_speed_10m'], 1) : null,
            'gust' => is_numeric($c['wind_gusts_10m'] ?? null) ? round((float)$c['wind_gusts_10m'], 1) : null,
            'rain' => is_numeric($c['precipitation'] ?? null) ? round((float)$c['precipitation'], 2) : null,
            'is_day' => !empty($c['is_day']),
            'code' => $code,
            'sky' => avian_weather_sky($code),
        ];
    }

    // Day by day. Recent days (and today, which is still partly forecast)
    // come from the forecast host; older ones from the history host, which
    // keeps the same model's past runs back to 2022.
    $recent = $to->modify('-' . AVIAN_WEATHER_RECENT_DAYS . ' days');
    $days = [];
    if ($from < $recent) {
        $days += avian_weather_days($base, AVIAN_WEATHER_HISTORY,
            $from->format('Y-m-d'), $recent->modify('-1 day')->format('Y-m-d'), 21600);
    }
    $recentFrom = $from > $recent ? $from : $recent;
    $days += avian_weather_days($base, AVIAN_WEATHER_FORECAST,
        $recentFrom->format('Y-m-d'), $to->format('Y-m-d'), 900);
    ksort($days);

    $reply(200, [
        'available' => $current !== null || $days !== [],
        'units' => ['temp' => $units['temp'], 'wind' => $units['wind'], 'rain' => $units['rain']],
        'current' => $current,
        'days' => array_values($days),
        'source' => 'Open-Meteo',
        'as_of' => date('c'),
    ]);
}
