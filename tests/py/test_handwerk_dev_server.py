"""Dev-Server der Handwerk-Vorlage über vendor/bin/cli start dev.

Neubau bei Änderungen an Inhalt, Quellen unter src/ und Unterordnern
von CONTENT_PATH; echter Build mit node_modules der Vorlage.

Gegenüber der Quelle (Gerüst, Demo-Site unter vorlagen/handwerk): Das
Projekt ist jetzt die Wurzel, die Vorlage liegt unter vorlage/ und
start dev läuft als vendor/bin/cli im temporären Projekt (helfer.py)
statt als scripts/site.py <site> start dev.
"""

import time
import unittest
from pathlib import Path

from helfer import (
    VORLAGE,
    Running,
    cli,
    cli_env,
    contains,
    free_port,
    make_project,
    port_open,
    read,
    run_cli,
    temp_dir,
    wait_for,
)

# Zeile von build site je Lauf des Handwerk-Befehls.
BUILD_LINE = "Befehl node:"


class HandwerkDevServerTest(unittest.TestCase):
    """Dev-Server der Handwerk-Vorlage über vendor/bin/cli start dev."""

    def setUp(self):
        base = temp_dir(self)
        self.app = make_project(base)
        self.template = self.app / VORLAGE
        self.log = Path(base) / "dev.log"
        self.home = self.app / "var/cache/html/home/de/index.html"

    def builds(self):
        return read(self.log).count(BUILD_LINE)

    def change(self, relative, old, new):
        path = self.template / relative
        text = path.read_text(encoding="utf-8")
        self.assertIn(old, text)
        path.write_text(text.replace(old, new, 1), encoding="utf-8")

    def assert_rebuild_with(self, marker):
        self.assertTrue(
            wait_for(lambda: contains(self.home, marker), 120),
            read(self.log),
        )

    def test_rebuilds_on_content_and_source_changes(self):
        built = run_cli(self.app, "build", "dev")
        self.assertEqual(
            0, built.returncode, built.stdout + built.stderr
        )
        self.assertFalse(contains(self.home, "DEV-MARKER-84461"))
        port = free_port()
        server = Running(
            cli(self.app, "start", "dev", "--port", str(port)),
            self.app,
            self.log,
            cli_env(self.app),
        )
        try:
            self.assertTrue(
                wait_for(
                    lambda: (
                        read(self.log).count("Vorlage-Watch aktiv") == 4
                    ),
                    60,
                ),
                read(self.log),
            )
            for name in [
                "src",
                "build",
                "build.mjs",
                "astro.config.mjs",
            ]:
                self.assertIn(
                    "Vorlage-Watch aktiv: "
                    f"{self.template.resolve() / name}",
                    read(self.log),
                )
            self.assertTrue(wait_for(lambda: port_open(port), 30))
            time.sleep(1)

            # Inhalt: Neubau mit den Site-Werten der Demo, danach Ruhe.
            before = self.builds()
            self.change(
                "fixtures/start.yaml",
                "Neue Sohlen für alte Lieblingsschuhe",
                "Neue Sohlen für alte Lieblingsschuhe DEV-MARKER-84461",
            )
            self.assert_rebuild_with("DEV-MARKER-84461")
            self.assertIn("Sohle und Naht Demo", read(self.home))
            self.assertNotIn("Testinstanz", read(self.home))
            self.assertTrue(
                wait_for(lambda: self.builds() > before, 30),
                read(self.log),
            )
            after = self.builds()
            time.sleep(10)
            self.assertEqual(after, self.builds(), read(self.log))

            # Quelle der Vorlage unter src/.
            self.change(
                "src/copy/de.ts",
                "Alle Rechte vorbehalten.",
                "Alle Rechte vorbehalten. SRC-MARKER-84461",
            )
            self.assert_rebuild_with("SRC-MARKER-84461")

            # Unterordner von CONTENT_PATH.
            self.assertTrue(
                wait_for(lambda: self.builds() > after, 30),
                read(self.log),
            )
            before = self.builds()
            work = (
                self.template
                / "fixtures/werkstuecke/sneaker-sohle.yaml"
            )
            work.write_text(
                work.read_text(encoding="utf-8") + "\n",
                encoding="utf-8",
            )
            self.assertTrue(
                wait_for(lambda: self.builds() > before, 120),
                read(self.log),
            )
        finally:
            server.stop()


if __name__ == "__main__":
    unittest.main()
