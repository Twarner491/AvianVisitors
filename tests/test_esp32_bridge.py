"""Tests for avian/thermopro/esp32_bridge.py (ESP32 weather receiver -> badge file)."""

import http.server
import json
import pathlib
import subprocess
import sys
import tempfile
import threading
import time
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'avian' / 'thermopro'))

import esp32_bridge  # noqa: E402
from rain_today import RainToday  # noqa: E402

PIBIRD = {
    'updated': 0, 'units': 'F', 'receiver': 'esp32', 'sensors': [
        {'source': 'thermopro', 'channel': '1', 'label': 'Channel 1', 'id': 118, 'temp_c': 19.6, 'humidity': 35,
         'seen': 0, 'age_s': 189, 'battery_flag': True, 'model': 'Thermopro-TX2', 'receiver': 'esp32'},
        {'source': 'lacrosse', 'channel': '40', 'label': 'La Crosse 40', 'id': 40, 'temp_c': 21.0, 'humidity': None,
         'seen': 0, 'age_s': 42366, 'battery_ok': True, 'model': 'LaCrosse-TX29IT', 'receiver': 'esp32'},
        {'source': 'lacrosse', 'channel': '8994842', 'label': 'La Crosse 8994842', 'id': 8994842, 'temp_c': 12.5,
         'humidity': 80, 'wind_avg_kmh': 6.4, 'wind_dir_deg': 270, 'seen': 0, 'age_s': 4,
         'model': 'LaCrosse-BreezePro', 'receiver': 'esp32'},
    ]}
FULL = {'version': 'v14', 'rain': {'model': 'AcuRite-00899', 'id': 1234, 'channel': 'A', 'battery_ok': True,
                                   'counter': 120, 'rain_in': 1.2, 'rain_mm': 30.48, 'age_s': 30}}


class BridgeUnitTest(unittest.TestCase):
    def test_full_json_url(self):
        self.assertEqual(esp32_bridge.full_json_url('http://weather-rx.local/pibird.json'), 'http://weather-rx.local/json')
        self.assertEqual(esp32_bridge.full_json_url('http://192.168.10.50:80/pibird.json'), 'http://192.168.10.50:80/json')

    def test_merge_stamps_seen_with_pi_clock(self):
        sensors = {}
        esp32_bridge.merge_readings(sensors, json.loads(json.dumps(PIBIRD)), 1_000_000)
        self.assertEqual(sorted(sensors), ['lacrosse-40', 'lacrosse-8994842', 'thermopro-1'])
        self.assertEqual(sensors['thermopro-1']['seen'], 1_000_000 - 189)
        self.assertNotIn('age_s', sensors['thermopro-1'])
        self.assertEqual(sensors['lacrosse-8994842']['wind_dir_deg'], 270)

    def test_older_reading_does_not_replace_newer(self):
        sensors = {'thermopro-1': {'source': 'thermopro', 'channel': '1', 'seen': 999_990, 'temp_c': 5.0}}
        esp32_bridge.merge_readings(sensors, json.loads(json.dumps(PIBIRD)), 1_000_000)
        self.assertEqual(sensors['thermopro-1']['temp_c'], 5.0)

    def test_rain_entry_tracks_today(self):
        with tempfile.TemporaryDirectory() as tmp:
            tracker = RainToday(str(pathlib.Path(tmp) / 'rain.json'))
            first = esp32_bridge.rain_entry(FULL['rain'], 1_000_000, tracker)
            self.assertEqual((first['source'], first['channel'], first['rain_today_mm']), ('acurite', 'R1234', 0.0))
            more = dict(FULL['rain'], rain_mm=31.75)
            second = esp32_bridge.rain_entry(more, 1_000_060, tracker)
            self.assertEqual((second['rain_today_mm'], second['rain_total_mm']), (1.27, 31.75))
            self.assertEqual(second['model'], 'Acurite-00899')

    def test_rain_entry_rejects_junk(self):
        tracker = RainToday(None)
        self.assertIsNone(esp32_bridge.rain_entry(None, 1, tracker))
        self.assertIsNone(esp32_bridge.rain_entry({'id': 'x', 'rain_mm': 1}, 1, tracker))
        self.assertIsNone(esp32_bridge.rain_entry({'id': 5, 'rain_mm': -1}, 1, tracker))


class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):  # noqa: N802
        body = json.dumps(PIBIRD if self.path == '/pibird.json' else FULL if self.path == '/json' else {}).encode()
        self.send_response(200 if self.path in ('/pibird.json', '/json') else 404)
        self.send_header('Content-Type', 'application/json')
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


class BridgeEndToEndTest(unittest.TestCase):
    def test_once_writes_badge_file(self):
        server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Handler)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        try:
            with tempfile.TemporaryDirectory() as tmp:
                out = pathlib.Path(tmp) / 'latest.json'
                url = 'http://127.0.0.1:%d/pibird.json' % server.server_address[1]
                result = subprocess.run([sys.executable, str(ROOT / 'avian/thermopro/esp32_bridge.py'), '--url', url,
                                         '--out', str(out), '--once'], capture_output=True, text=True, timeout=30)
                self.assertEqual(result.returncode, 0, result.stderr)
                data = json.loads(out.read_text())
                keys = [s['source'] + '-' + s['channel'] for s in data['sensors']]
                # lacrosse-40 was last heard 11.8 h ago, past the 6 h cut-off, so it is dropped.
                self.assertEqual(keys, ['acurite-R1234', 'lacrosse-8994842', 'thermopro-1'])
                self.assertLessEqual(abs(data['updated'] - time.time()), 5)
                self.assertTrue((pathlib.Path(tmp) / 'rain.json').exists())
        finally:
            server.shutdown()

    def test_unreachable_receiver_still_writes_and_fails_once(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = pathlib.Path(tmp) / 'latest.json'
            result = subprocess.run([sys.executable, str(ROOT / 'avian/thermopro/esp32_bridge.py'),
                                     '--url', 'http://127.0.0.1:9/pibird.json', '--out', str(out), '--once'],
                                    capture_output=True, text=True, timeout=30)
            self.assertEqual(result.returncode, 1)
            self.assertEqual(json.loads(out.read_text())['sensors'], [])
            self.assertIn('not reachable', result.stderr)


if __name__ == '__main__':
    unittest.main()
