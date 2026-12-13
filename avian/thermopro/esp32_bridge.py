#!/usr/bin/env python3
"""Feed the collage weather badge from the ESP32 weather receiver.

The ESP32 (Arduino sketch tx29u_BreezePro_, http://weather-rx.local/) does
the radio work: La Crosse TX29U and Breeze Pro at 915 MHz, ThermoPro TP-60S,
AcuRite 592TXR and the AcuRite 00899 rain gauge at 433 MHz. Its /pibird.json
already uses the layout of the latest.json that thermopro_rx.py writes, so
this polls it and writes that same file, which avian/api/thermopro.php reads.

The rain gauge is not in /pibird.json; it is read from /json, and its running
total goes through the same rain-today tracker the Pi's own receiver uses.

The Pi listens to no radio in this mode. Install it with
    bash ~/BirdNET-Pi/avian/thermopro/install.sh --esp32
and go back to the Pi's own receiver (RXB6 / RTL-SDR) with --radio.

Run by hand to see what the badge will get:
    python3 esp32_bridge.py --print --once --out /tmp/test.json
"""

from __future__ import annotations

import argparse
import json
import os
import sys
import tempfile
import time
import urllib.parse
import urllib.request
from typing import Dict, Optional

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rain_today import RainToday  # noqa: E402

DEFAULT_URL = 'http://weather-rx.local/pibird.json'
DEFAULT_OUT = '/var/lib/avian-thermopro/latest.json'
KEEP_S = 6 * 3600          # forget a sensor not heard for 6 h
FETCH_TIMEOUT_S = 5
MAX_BODY = 64 * 1024


def write_json_atomic(path: str, payload: dict) -> None:
    directory = os.path.dirname(path) or '.'
    os.makedirs(directory, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix='.latest-', dir=directory)
    try:
        with os.fdopen(fd, 'w') as handle:
            json.dump(payload, handle, separators=(',', ':'))
        os.chmod(tmp, 0o644)
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


def fetch_json(url: str) -> dict:
    with urllib.request.urlopen(url, timeout=FETCH_TIMEOUT_S) as response:
        body = response.read(MAX_BODY + 1)
    if len(body) > MAX_BODY:
        raise ValueError('response too large')
    data = json.loads(body.decode('utf-8'))
    if not isinstance(data, dict):
        raise ValueError('not a JSON object')
    return data


def full_json_url(pibird_url: str) -> str:
    """http://host/pibird.json -> http://host/json (where the rain gauge is)."""
    parts = urllib.parse.urlsplit(pibird_url)
    return urllib.parse.urlunsplit((parts.scheme, parts.netloc, '/json', '', ''))


def _age(value) -> Optional[int]:
    return int(value) if isinstance(value, (int, float)) and 0 <= value < 10 * 365 * 86400 else None


def rain_entry(rain: object, now: int, tracker: RainToday) -> Optional[dict]:
    """The /json "rain" object (AcuRite 00899) as a badge sensor, or None."""
    if not isinstance(rain, dict):
        return None
    total = rain.get('rain_mm')
    if not isinstance(total, (int, float)) or not 0 <= total <= 1000000:
        return None
    sensor_id = rain.get('id')
    if not isinstance(sensor_id, int) or not 0 <= sensor_id <= 99999:
        return None
    age = _age(rain.get('age_s'))
    channel = 'R%d' % sensor_id
    entry = {
        'source': 'acurite',
        'channel': channel,
        'label': 'Rain gauge',
        'id': sensor_id,
        'temp_c': None,
        'humidity': None,
        'seen': now - (age or 0),
        'model': 'Acurite-00899',
        'receiver': 'esp32',
        'rain_total_mm': round(float(total), 2),
        'rain_today_mm': tracker.update('acurite-' + channel, float(total)),
    }
    if isinstance(rain.get('battery_ok'), bool):
        entry['battery_ok'] = rain['battery_ok']
    return entry


def merge_readings(sensors: Dict[str, dict], data: dict, now: int) -> None:
    """Add /pibird.json sensors, stamping "seen" with the Pi's clock."""
    for item in data.get('sensors', [])[:16]:
        if not isinstance(item, dict):
            continue
        reading = dict(item)
        key = '%s-%s' % (reading.get('source'), reading.get('channel'))
        age = _age(reading.pop('age_s', None))
        # The ESP32's clock may not be set yet; its "age" always is.
        if age is not None:
            reading['seen'] = now - age
        if not isinstance(reading.get('seen'), int) or reading['seen'] <= 0:
            continue
        old = sensors.get(key)
        if old is None or reading['seen'] >= old.get('seen', 0):
            sensors[key] = reading


def poll(args, rain_url: str, tracker: RainToday, sensors: Dict[str, dict], now: int) -> None:
    """One round: /pibird.json, then the rain gauge from /json. Raises when the receiver is unreachable."""
    merge_readings(sensors, fetch_json(args.url), now)
    if args.no_rain:
        return
    try:
        entry = rain_entry(fetch_json(rain_url).get('rain'), now, tracker)
    except (OSError, ValueError) as error:
        if args.echo:
            print('rain gauge: %s' % error, file=sys.stderr, flush=True)
        return
    if entry:
        sensors['acurite-' + entry['channel']] = entry


def print_round(sensors: Dict[str, dict], now: int) -> None:
    for key in sorted(sensors):
        s = sensors[key]
        temp = s.get('temp_c')
        extra = ''
        if s.get('wind_avg_kmh') is not None:
            extra += '  wind %.1f km/h from %s deg' % (s['wind_avg_kmh'], s.get('wind_dir_deg'))
        if s.get('rain_today_mm') is not None:
            extra += '  rain today %.2f mm (total %.2f mm)' % (s['rain_today_mm'], s['rain_total_mm'])
        print('%s  %-16s %6s C  %4s%%  heard %5d s ago%s' % (
            time.strftime('%H:%M:%S'), key, '--' if temp is None else '%.1f' % temp,
            '--' if s.get('humidity') is None else s['humidity'], now - s.get('seen', now), extra),
            flush=True)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split('\n')[0])
    parser.add_argument('--url', default=os.environ.get('ESP32_URL') or DEFAULT_URL,
                        help='the receiver\'s /pibird.json (use its IP address if .local does not resolve)')
    parser.add_argument('--out', default=DEFAULT_OUT, help='JSON file for the web badge')
    parser.add_argument('--interval', type=float, default=15.0, help='seconds between polls (default 15)')
    parser.add_argument('--units', choices=('F', 'C'), default='F', help='units shown on the collage')
    parser.add_argument('--no-rain', action='store_true', help='skip the rain gauge in /json')
    parser.add_argument('--print', dest='echo', action='store_true', help='print each round')
    parser.add_argument('--once', action='store_true', help='poll once and exit')
    args = parser.parse_args()

    rain_url = full_json_url(args.url)
    tracker = RainToday(os.path.join(os.path.dirname(args.out) or '.', 'rain.json'))
    sensors: Dict[str, dict] = {}
    failures = 0
    while True:
        now = int(time.time())
        try:
            poll(args, rain_url, tracker, sensors, now)
            if failures:
                print('%s  receiver back at %s' % (time.strftime('%H:%M:%S'), args.url), flush=True)
            failures = 0
        except (OSError, ValueError) as error:  # network down, receiver rebooting, bad JSON
            failures += 1
            if args.echo or failures in (1, 4, 40) or failures % 240 == 0:
                print('%s  weather receiver not reachable at %s: %s'
                      % (time.strftime('%H:%M:%S'), args.url, error), file=sys.stderr, flush=True)

        for key in [k for k, v in sensors.items() if now - v.get('seen', 0) > KEEP_S]:
            del sensors[key]
        payload = {'updated': now, 'units': args.units, 'sensors': [sensors[k] for k in sorted(sensors)]}
        try:
            write_json_atomic(args.out, payload)
        except OSError as error:
            print('Could not write %s: %s' % (args.out, error), file=sys.stderr, flush=True)
        if args.echo:
            print_round(sensors, now)
        if args.once:
            return 0 if not failures else 1
        time.sleep(max(2.0, args.interval))


if __name__ == '__main__':
    sys.exit(main())
