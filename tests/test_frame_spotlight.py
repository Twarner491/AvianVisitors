import contextlib
import importlib.util
import io
import json
import pathlib
import re
import sys
import tempfile
import types
import unittest
from datetime import datetime
from unittest import mock

from PIL import Image


ROOT = pathlib.Path(__file__).resolve().parents[1]
CROW = {"sci": "Corvus brachyrhynchos", "com": "American Crow", "n": 20}
JUNCO = {"sci": "Junco hyemalis", "com": "Dark-eyed Junco", "n": 3}
ROBIN = {"sci": "Turdus migratorius", "com": "American Robin", "n": 8}
HOUR = 3600
BIRD_TEXT = {"shoot_title": "{scientific_name}", "shoot_subtitle": "{name}",
             "shoot_caption": "{about}", "shoot_footnote": "{last_heard}"}


def load(name, path):
    spec = importlib.util.spec_from_file_location(name, ROOT / path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class Response:
    def __init__(self, data):
        self.data = data

    def read(self, limit):
        return json.dumps(self.data).encode()[:limit]

    def __enter__(self):
        return self

    def __exit__(self, *_args):
        return False


class Route:
    def __init__(self, payload):
        self.request = types.SimpleNamespace(
            url="http://station/avian/api/birdnet-api.php?action=recent&hours=24", headers={})
        self.payload = payload
        self.result = None

    def fetch(self, **_kwargs):
        return types.SimpleNamespace(ok=True, status=200, json=lambda: self.payload)

    def fulfill(self, **kwargs):
        self.result = kwargs


class FrameSpotlightTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        api = types.ModuleType("playwright.sync_api")
        api.TimeoutError = TimeoutError
        api.sync_playwright = lambda: None
        with mock.patch.dict(sys.modules, {"playwright.sync_api": api}):
            cls.shoot = load("spotlight_shoot", "frame/shoot.py")
        cls.display = load("spotlight_display", "frame/display.py")
        cls.bundle_runtime = load("spotlight_bundle_runtime", "frame/bundle_runtime.py")

    def setUp(self):
        for patcher in (
            mock.patch.dict(sys.modules, {"bundle_runtime": self.bundle_runtime}),
            mock.patch.object(self.bundle_runtime, "active_bundle", return_value=None),
        ):
            patcher.start()
            self.addCleanup(patcher.stop)

    def config(self, **updates):
        cfg = dict(self.display.DEFAULTS, shoot=True, shoot_style="spotlight", spotlight_minutes=60)
        cfg.update(updates)
        return cfg

    def run_at(self, now, cfg, state, species=(ROBIN, CROW, JUNCO)):
        """Run one timer cycle at `now`; return the species rendered, or None.
        self.placed records which layout placed the image."""
        rendered = []
        self.placed = []

        def place(name):
            return lambda image, *_args: self.placed.append(name) or image

        def obtain(_cfg, chosen, _bundle=None, *, capture=None):
            rendered.append(chosen)
            return Image.new("RGB", (20, 20))

        def save(_path, sig, when):
            state.update(signature=sig, last_refresh=when)

        with mock.patch.object(self.display.time, "time", return_value=now), \
                mock.patch.object(self.display, "load_state", return_value=dict(state)), \
                mock.patch.object(self.display, "fetch_species", return_value=[dict(s) for s in species]), \
                mock.patch.object(self.display, "obtain_image", side_effect=obtain), \
                mock.patch.object(self.display, "fit_panel", side_effect=lambda image: image), \
                mock.patch.object(self.display, "mat_and_center", side_effect=place("mat_and_center")), \
                mock.patch.object(self.display, "place_spotlight", side_effect=place("place_spotlight")), \
                mock.patch.object(self.display, "push_panel"), \
                mock.patch.object(self.display, "save_state", side_effect=save), \
                contextlib.redirect_stdout(io.StringIO()):
            self.assertTrue(self.display.run(cfg))
        return rendered[0] if rendered else None

    def test_each_bird_takes_a_turn_in_name_order(self):
        species = [ROBIN, CROW, JUNCO]
        turns = [self.display.spotlight(species, hour * HOUR, HOUR) for hour in range(4)]
        self.assertEqual(turns, [[CROW], [JUNCO], [ROBIN], [CROW]])

    def test_empty_window_or_zero_period_passes_species_through(self):
        self.assertEqual(self.display.spotlight([], 0, HOUR), [])
        self.assertEqual(self.display.spotlight([ROBIN, CROW], HOUR, 0), [ROBIN, CROW])

    def test_period_validates_the_spotlight_settings(self):
        self.assertEqual(self.display.spotlight_period(self.config(spotlight_minutes=30)), 1800)
        for minutes in (0, -1, True, "60"):
            with self.subTest(minutes=minutes), self.assertRaises(ValueError):
                self.display.spotlight_period(self.config(spotlight_minutes=minutes))
        with self.assertRaisesRegex(ValueError, "render mode"):
            self.display.spotlight_period(self.config(shoot=False, image_url="https://frame.example/frame.png"))
        with self.assertRaisesRegex(ValueError, "shoot_style"):
            self.display.spotlight_period(self.config(shoot_style="poster"))
        with self.assertRaisesRegex(ValueError, "unknown placeholder: nmae"):
            self.display.spotlight_period(self.config(shoot_title="{nmae}"))

    def test_collage_is_the_default_and_rejects_bird_placeholders(self):
        self.assertEqual(self.display.spotlight_period(dict(self.display.DEFAULTS)), 0)
        self.assertEqual(self.display.spotlight_period(self.config(shoot_style="collage", spotlight_minutes=0)), 0)
        with self.assertRaisesRegex(ValueError, "shoot_style"):
            self.display.spotlight_period(self.config(shoot_style="collage", shoot_title="{name}"))

    def test_example_config_spotlight_block_works_when_uncommented(self):
        example = (ROOT / "frame/config.example.toml").read_text()
        collage, spotlight = example.split("# Or show one bird at a time", 1)
        collage = re.sub(r"(?m)^shoot_(style|title|subtitle) = .*\n", "", collage)
        spotlight = re.sub(r"(?m)^# (shoot_\w+ = )", r"\1", spotlight)
        cfg = dict(self.display.DEFAULTS, **self.display.tomllib.loads(collage + "#" + spotlight))
        self.assertEqual(self.display.spotlight_period(cfg), 1800)
        self.assertEqual({key: cfg[key] for key in BIRD_TEXT}, BIRD_TEXT)
        self.assertFalse(cfg["bird_names"])

    def test_image_mode_spotlight_fails_before_fetching(self):
        cfg = self.config(shoot=False, image_url="https://frame.example/frame.png")
        with mock.patch.object(self.display, "fetch_species") as fetch, \
                contextlib.redirect_stderr(io.StringIO()):
            self.assertFalse(self.display.run(cfg))
        fetch.assert_not_called()

    def test_recent_handler_keeps_only_the_spotlit_bird(self):
        route = Route({"species": [dict(CROW), dict(ROBIN)], "hours": 24})
        capture = {}
        self.shoot._make_api_handler(0.04, 24, None, capture=capture, only={ROBIN["sci"]})(route)
        self.assertEqual(json.loads(route.result["body"])["species"], [ROBIN])
        self.assertEqual(capture["species"], [ROBIN])

    def render_look(self, birds=(ROBIN,), **updates):
        """The look options obtain_image hands to shoot."""
        calls = []

        def shoot(_url, out, **options):
            calls.append(options)
            Image.new("RGB", (20, 20)).save(out)

        cache = tempfile.TemporaryDirectory()
        self.addCleanup(cache.cleanup)
        cfg = self.config(cache=cache.name, **updates)
        with mock.patch.dict(sys.modules, {"shoot": types.SimpleNamespace(shoot=shoot)}), \
                mock.patch.object(self.display, "datetime", wraps=datetime) as clock:
            clock.now.return_value = datetime(2026, 5, 4, 9, 0)
            self.display.obtain_image(cfg, list(birds))
        return calls[0]

    def test_spotlight_fills_the_text_lines_from_the_bird(self):
        robin = dict(ROBIN, last_seen="2026-05-04 07:42:10")
        with mock.patch.object(self.display, "bird_about", return_value="A thrush.") as about:
            options = self.render_look([robin], **BIRD_TEXT)
        about.assert_called_once_with(mock.ANY, ROBIN["sci"])
        self.assertEqual(options["only"], {ROBIN["sci"]})
        self.assertEqual((options["title"], options["subtitle"]), (ROBIN["sci"], ROBIN["com"]))
        self.assertEqual(options["spotlight"], {"caption": "A thrush.", "footnote": "Last heard today at 7:42 AM",
                                                "column": self.display.SPOTLIGHT_COLUMN})
        self.assertEqual(options["collage_vh"], self.display.SPOTLIGHT_COLLAGE_VH)

    def test_spotlight_takes_plain_and_mixed_text_without_a_lookup(self):
        with mock.patch.object(self.display, "bird_about") as about:
            options = self.render_look(shoot_title="Garden", shoot_subtitle="Today: {name}")
        about.assert_not_called()
        self.assertEqual((options["title"], options["subtitle"]), ("Garden", "Today: American Robin"))
        self.assertEqual((options["spotlight"]["caption"], options["spotlight"]["footnote"]), ("", ""))

    def test_a_line_missing_its_fact_is_left_out(self):
        with mock.patch.object(self.display, "bird_about", return_value=None):
            options = self.render_look(shoot_caption="About: {about}", shoot_footnote="{last_heard}")
        self.assertEqual((options["spotlight"]["caption"], options["spotlight"]["footnote"]), ("", ""))

    def test_bird_names_means_the_same_in_both_styles(self):
        for style in ("collage", "spotlight"):
            for names in (True, False):
                with self.subTest(style=style, names=names):
                    self.assertIs(self.render_look(shoot_style=style, bird_names=names)["bird_names"], names)

    def test_collage_style_keeps_the_configured_titles(self):
        options = self.render_look(shoot_style="collage", shoot_title="Garden", shoot_subtitle="Today")
        self.assertEqual((options["title"], options["subtitle"]), ("Garden", "Today"))
        self.assertNotIn("spotlight", options)
        self.assertIsNone(options["only"])

    def test_empty_window_keeps_the_page_titles(self):
        options = self.render_look([], **BIRD_TEXT)
        self.assertEqual((options["title"], options["subtitle"]), (None, None))
        self.assertNotIn("spotlight", options)

    def test_last_heard_reads_today_yesterday_then_the_date(self):
        now = datetime(2026, 5, 4, 9, 0)
        cases = {
            "2026-05-04 13:05:00": "Last heard today at 1:05 PM",
            "2026-05-03 23:59:59": "Last heard yesterday at 11:59 PM",
            "2026-04-28 06:00:00": "Last heard Apr 28",
            None: None,
            "soon": None,
        }
        for seen, label in cases.items():
            with self.subTest(seen=seen):
                self.assertEqual(self.display.last_heard(seen, now), label)

    def test_first_sentence_keeps_abbreviations_and_closing_quotes(self):
        cases = {
            "The robin breeds across the U.S. and Canada. It sings at dawn.":
                "The robin breeds across the U.S. and Canada.",
            'It is called the "wild duck." Males have green heads.': 'It is called the "wild duck."',
            "  One sentence\nwith a break.  ": "One sentence with a break.",
        }
        for lead, sentence in cases.items():
            with self.subTest(lead=lead):
                self.assertEqual(self.display.first_sentence(lead), sentence)

    def test_bird_about_reads_the_mic_proxy_in_local_mode(self):
        lead = {"paragraphs": ["The American robin is a thrush. It is migratory."], "extract": "ignored"}
        cfg = self.config(base_url="http://station/", basic_user="birder", basic_pass="secret")
        with mock.patch.object(self.display.urllib.request, "urlopen", return_value=Response(lead)) as urlopen:
            self.assertEqual(self.display.bird_about(cfg, ROBIN["sci"]), "The American robin is a thrush.")
        request = urlopen.call_args.args[0]
        self.assertEqual(request.full_url, "http://station/avian/api/wiki.php?format=6&sci=Turdus%20migratorius")
        self.assertTrue(request.get_header("Authorization").startswith("Basic "))

    def test_bird_about_reads_wikipedia_in_birdweather_mode(self):
        cfg = self.config(species_source="birdweather", zip="94107", basic_user="birder")
        summary = {"extract": "The American robin is a thrush. It is migratory."}
        with mock.patch.object(self.display.urllib.request, "urlopen", return_value=Response(summary)) as urlopen:
            self.assertEqual(self.display.bird_about(cfg, ROBIN["sci"]), "The American robin is a thrush.")
        request = urlopen.call_args.args[0]
        self.assertEqual(request.full_url, "https://en.wikipedia.org/api/rest_v1/page/summary/Turdus_migratorius")
        self.assertIsNone(request.get_header("Authorization"))

    def test_bird_about_is_none_when_the_source_fails_or_is_empty(self):
        for outcome in (OSError("offline"), Response({"error": "invalid sci"}), Response({"paragraphs": []})):
            with self.subTest(outcome=outcome), contextlib.redirect_stderr(io.StringIO()), \
                    mock.patch.object(self.display.urllib.request, "urlopen", side_effect=[outcome]):
                self.assertIsNone(self.display.bird_about(self.config(), ROBIN["sci"]))

    def spotlight_page(self, *blocks):
        page = Image.new("RGB", (1200, 1600), (236, 234, 223))
        for block in blocks:
            page.paste((0, 0, 0), block)
        return page

    def ink_box(self, image):
        """Ink bounds at the frame's own threshold, so resampling fringe doesn't count."""
        diff = self.display.ImageChops.difference(image, Image.new("RGB", image.size, (236, 234, 223)))
        return diff.convert("L").point(lambda p: 255 if p > 34 else 0).getbbox()

    def test_spotlight_column_spans_the_opening_less_the_margin(self):
        column = round(1200 * self.display.SPOTLIGHT_COLUMN)
        page = self.spotlight_page(((1200 - column) // 2, 300, (1200 + column) // 2, 340),  # a full line of text
                                   (450, 400, 750, 700))                                       # the bird
        box_w, _box_h = self.display.opening_size(0.7071)
        ink = self.ink_box(self.display.place_spotlight(page, 0.0, 0.7071))
        self.assertAlmostEqual(ink[2] - ink[0], box_w - 2 * self.display.SPOTLIGHT_MARGIN, delta=2)
        self.assertAlmostEqual((ink[0] + ink[2]) / 2, 600, delta=1)

    def test_tall_spotlight_shrinks_to_fit_the_opening(self):
        page = self.spotlight_page((500, 0, 700, 1600))
        _box_w, box_h = self.display.opening_size(0.7071)
        ink = self.ink_box(self.display.place_spotlight(page, 0.0, 0.7071))
        self.assertAlmostEqual(ink[3] - ink[1], box_h - 2 * self.display.SPOTLIGHT_MARGIN, delta=2)

    def test_each_style_has_its_own_placement(self):
        for style, birds, placement in (("spotlight", [ROBIN], "place_spotlight"), ("spotlight", [], "mat_and_center"),
                                        ("collage", [ROBIN], "mat_and_center")):
            with self.subTest(style=style, birds=birds):
                self.run_at(9 * HOUR, self.config(shoot_style=style), {"signature": None, "last_refresh": 0}, birds)
                self.assertEqual(self.placed, [placement])

    def test_spotlight_redraws_when_the_turn_passes(self):
        cfg = self.config()
        state = {"signature": None, "last_refresh": 0}
        self.assertEqual(self.run_at(9 * HOUR, cfg, state), [CROW])
        self.assertEqual(state["signature"], self.display.signature([CROW]))
        self.assertIsNone(self.run_at(9 * HOUR + 900, cfg, state))
        self.assertEqual(self.run_at(10 * HOUR, cfg, state), [JUNCO])

    def test_missing_species_list_keeps_the_previous_image(self):
        cfg = self.config()
        with mock.patch.object(self.display, "load_state", return_value={}), \
                mock.patch.object(self.display, "fetch_species", side_effect=OSError("mic offline")), \
                mock.patch.object(self.display, "push_panel") as push, \
                contextlib.redirect_stderr(io.StringIO()):
            self.assertFalse(self.display.run(cfg, force=True))
        push.assert_not_called()


if __name__ == "__main__":
    unittest.main()
