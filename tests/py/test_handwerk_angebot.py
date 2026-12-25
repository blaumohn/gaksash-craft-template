"""Handwerk-Vorlage: Angebot als private Token-Seite, Builds in einer
temporären Kopie des Projekts (helfer.py) mit dem echten vendor/bin/cli.

Die Auslieferung mit Token prüft der Feature-Test der Runtime
(tests/Feature/HandwerkRuntimeFeatureTest.php); hier: Dateien des Builds,
Fehlerfälle des Inhalts und die Reste nach dem Entfernen eines Angebots.
Das Gerüst lehnt einen fehlenden oder leeren Ordner angebote/ vor dem
Build ab (CommandContentValidator); die Vorlage selbst baut dann ohne
private Seiten, was der Test über den Aufruf von build.mjs zeigt.
"""

import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

import yaml
from helfer import make_project, run_cli

VORLAGE = "vorlage"
HTML = Path("var/cache/html")
LANGS = ("de", "en")
PROFIL = "demo-kundin"
PRIVAT = HTML / "angebot/privat"


def read_yaml(path):
    return yaml.safe_load(path.read_text(encoding="utf-8"))


def money(cents, lang):
    amount = f"{cents / 100:,.2f}"
    if lang == "de":
        swapped = amount.replace(",", "_").replace(".", ",")
        return swapped.replace("_", ".") + " €"
    return "€" + amount


def text_of(html):
    text = re.sub(r"<[^>]+>", " ", html)
    text = text.replace("&amp;", "&").replace("\u00a0", " ")
    return " ".join(text.replace("\u202f", " ").split())


class HandwerkAngebotTest(unittest.TestCase):
    """Angebot der Demo und Fehlerfälle in einem temporären Projekt."""

    @classmethod
    def setUpClass(cls):
        cls._base = tempfile.TemporaryDirectory()
        cls.app = make_project(cls._base.name)
        cls.fixtures = cls.app / VORLAGE / "fixtures"
        cls.offer = read_yaml(cls.fixtures / f"angebote/{PROFIL}.yaml")

    @classmethod
    def tearDownClass(cls):
        cls._base.cleanup()

    def build(self, content=None):
        args = ["build", "dev"]
        if content is not None:
            args += ["--overrides", '{"CONTENT_PATH": "%s"}' % content]
        result = run_cli(self.app, *args)
        return result.returncode, result.stdout + result.stderr

    def content_copy(self, name):
        """Kopie des Demo-Inhalts im App-Root."""
        content = self.app / name
        shutil.rmtree(content, ignore_errors=True)
        shutil.copytree(self.fixtures, content)
        self.addCleanup(shutil.rmtree, content, ignore_errors=True)
        return content

    def changed_offer(self, name, change, file=f"{PROFIL}.yaml"):
        """Inhalt mit geändertem Angebot (change ändert die Daten)."""
        content = self.content_copy(name)
        target = content / "angebote" / file
        data = read_yaml(content / f"angebote/{PROFIL}.yaml")
        change(data)
        target.write_text(
            yaml.safe_dump(data, allow_unicode=True), encoding="utf-8"
        )
        return content, target

    def private(self, profil, lang):
        return self.app / PRIVAT / f"{profil}.{lang}.html"

    def test_demo_build_writes_private_page_per_language_with_sum(self):
        code, output = self.build()
        self.assertEqual(0, code, output)
        total = sum(p["menge"] * p["einzelpreis"] for p in self.offer["posten"])
        for lang in LANGS:
            with self.subTest(lang=lang):
                html = self.private(PROFIL, lang).read_text(encoding="utf-8")
                self.assertRegex(html, rf'<html[^>]*\slang="{lang}"')
                shown = text_of(html)
                self.assertIn(self.offer["kunde"], shown)
                for posten in self.offer["posten"]:
                    self.assertIn(posten["text"][lang], shown)
                    self.assertIn(money(posten["einzelpreis"], lang), shown)
                self.assertIn(money(total, lang), shown)
                self.assertRegex(
                    html, r'<meta name="robots" content="noindex, nofollow"'
                )
                self.assertIn(self.offer["hinweis"][lang], shown)
                public = self.app / HTML / f"angebot/{lang}/index.html"
                self.assertRegex(
                    public.read_text(encoding="utf-8"),
                    rf'<html[^>]*\slang="{lang}"',
                )
                token = self.app / HTML / f"error-token-invalid.{lang}.html"
                self.assertTrue(token.is_file())

    def test_demo_offer_is_visibly_invented(self):
        self.assertIn("erfunden", self.offer["kunde"])
        for lang in LANGS:
            self.assertRegex(
                self.offer["hinweis"][lang], r"erfunden|made up"
            )

    def test_offer_data_stays_out_of_public_and_public_pages(self):
        code, output = self.build()
        self.assertEqual(0, code, output)
        secrets = [self.offer["kunde"], PROFIL]
        for posten in self.offer["posten"]:
            secrets += list(posten["text"].values())
        files = [
            path
            for base in (self.app / "public", self.app / HTML)
            for path in base.rglob("*")
            if path.is_file() and (self.app / PRIVAT) not in path.parents
        ]
        self.assertGreater(len(files), 10)
        for path in files:
            content = path.read_text(encoding="utf-8", errors="replace")
            for secret in secrets:
                with self.subTest(file=str(path), secret=secret):
                    self.assertNotIn(secret, content)

    def test_item_without_english_text_fails_build(self):
        def change(data):
            del data["posten"][1]["text"]["en"]

        content, target = self.changed_offer("inhalt-posten-ohne-en", change)
        self.private(PROFIL, "de").unlink(missing_ok=True)
        code, output = self.build(content)
        self.assertNotEqual(0, code, output)
        self.assertIn(str(target), output)
        self.assertRegex(output, r"posten\[1\]\.text: kein Text für Sprache en\b")
        self.assertFalse(self.private(PROFIL, "de").exists())

    def test_schema_violation_is_reported_with_file_and_field(self):
        def change(data):
            data["posten"][0]["menge"] = 0

        content, target = self.changed_offer("inhalt-menge-null", change)
        code, output = self.build(content)
        self.assertEqual(1, code, output)
        self.assertIn("angebot.schema.json", output)
        self.assertIn(str(target), output)
        self.assertIn("menge", output)
        self.assertNotIn("Befehl node", output)

    def test_unknown_field_is_reported_before_build(self):
        def change(data):
            data["rabatt"] = 10

        content, target = self.changed_offer("inhalt-rabatt", change)
        code, output = self.build(content)
        self.assertEqual(1, code, output)
        self.assertIn(str(target), output)
        self.assertIn("rabatt", output)
        self.assertNotIn("Befehl node", output)

    def test_impossible_date_fails_build_with_file_and_field(self):
        def change(data):
            data["gueltig_bis"] = "2026-02-30"

        content, target = self.changed_offer("inhalt-datum", change)
        code, output = self.build(content)
        self.assertNotEqual(0, code, output)
        self.assertIn(str(target), output)
        self.assertRegex(output, r"Feld gueltig_bis: kein gültiges Datum")

    def test_file_name_outside_profile_alphabet_fails_build(self):
        content = self.content_copy("inhalt-dateiname")
        target = content / "angebote/Kunde_X.yaml"
        shutil.copy(content / f"angebote/{PROFIL}.yaml", target)
        code, output = self.build(content)
        self.assertNotEqual(0, code, output)
        self.assertIn(str(target), output)
        self.assertIn("Dateiname", output)

    def test_removed_offer_file_leaves_no_private_page(self):
        content = self.content_copy("inhalt-zweites-angebot")
        second = content / "angebote/zweite-kundin.yaml"
        shutil.copy(content / f"angebote/{PROFIL}.yaml", second)
        code, output = self.build(content)
        self.assertEqual(0, code, output)
        for lang in LANGS:
            self.assertTrue(self.private("zweite-kundin", lang).is_file())
        second.unlink()
        code, output = self.build(content)
        self.assertEqual(0, code, output)
        for lang in LANGS:
            self.assertFalse(self.private("zweite-kundin", lang).exists())
            self.assertTrue(self.private(PROFIL, lang).is_file())

    def test_missing_or_empty_offer_folder_builds_without_private_pages(self):
        for name, empty in (("ohne-ordner", False), ("leerer-ordner", True)):
            with self.subTest(case=name):
                content = self.content_copy(f"inhalt-{name}")
                shutil.rmtree(content / "angebote")
                if empty:
                    (content / "angebote").mkdir()
                # Das Gerüst prüft den erklärten Ordner vor dem Build.
                code, output = self.build(content)
                self.assertNotEqual(0, code, output)
                self.assertIn("angebote", output)
                # Die Vorlage selbst baut ohne private Seiten.
                out = Path(self._base.name) / f"out-{name}"
                public = Path(self._base.name) / f"cache-{name}/public"
                stale = out / "angebot/privat/alt.de.html"
                stale.parent.mkdir(parents=True)
                stale.write_text("alt", encoding="utf-8")
                result = subprocess.run(
                    ["node", str(self.app / VORLAGE / "build.mjs")],
                    cwd=self.app,
                    env={
                        **os.environ,
                        "BUILD_CONTENT_PATH": str(content),
                        "BUILD_LANGS": "de,en",
                        "BUILD_BASE_PATH": "/",
                        "BUILD_OUT_DIR": str(out),
                        "BUILD_PUBLIC_DIR": str(public),
                        "BUILD_SITE_NAME": "Demo",
                    },
                    capture_output=True,
                    text=True,
                    timeout=300,
                    check=False,
                )
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertTrue((out / "angebot/de/index.html").is_file())
                self.assertFalse(stale.exists())
                self.assertEqual([], list((out / "angebot/privat").glob("*")))


if __name__ == "__main__":
    unittest.main()
