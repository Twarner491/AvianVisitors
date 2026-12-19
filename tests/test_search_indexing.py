import pathlib
import re
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[1]


class SearchIndexingTests(unittest.TestCase):
    def test_generated_site_sends_noindex_for_every_response(self):
        script = (ROOT / "scripts/update_caddyfile.sh").read_text(encoding="utf-8")
        site = script.split("http:// {", 1)[1]
        # An unmatched site-level header covers pages, files, API replies and 404s.
        self.assertRegex(site, re.compile(r'^  header X-Robots-Tag "noindex, nofollow"\r?$', re.M))

    def test_robots_txt_does_not_block_the_noindex_header(self):
        # A crawler blocked by robots.txt never sees noindex, so listed pages linger.
        for robots in (ROOT / "homepage/robots.txt", ROOT / "robots.txt"):
            if robots.exists():
                self.assertNotRegex(
                    robots.read_text(encoding="utf-8"), r"(?im)^\s*Disallow:\s*/\s*$"
                )


if __name__ == "__main__":
    unittest.main()
