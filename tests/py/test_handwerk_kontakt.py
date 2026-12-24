"""Kontaktformular der Handwerk-Vorlage im Dev-Lauf über HTTP.

Die gebaute Site liegt in einem temporären Projekt (helfer.py) und wird
vom PHP-Server mit dem Router des CLI-Pakets ausgeliefert. Der Test
holt das Formular, erzeugt eine CAPTCHA-Aufgabe, sendet das Formular
mit gültiger Lösung (Bestätigung) und danach so viele Sendungen, bis
CONTACT_MAX_POST im Zeitfenster erreicht ist; die nächste Sendung wird
abgewiesen (429). Das Projekt ist eine Kopie: Der Zähler unter var/ des
Projekts bleibt unberührt.

grenze-pruefen: erlaubt AppContext, ConfigCompiled (Die Lösung der
CAPTCHA-Aufgabe steht nur im Bild und im Speicher der Laufzeit; wie in
ConsumerServerTestCase::challenge() des Gerüsts erzeugt der Test die
Aufgabe im Projekt mit denselben Ordnern wie der Server.)
"""

import json
import shutil
import subprocess
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

from helfer import (
    ROOT,
    Running,
    cli_env,
    free_port,
    make_project,
    port_open,
    read,
    run_cli,
    temp_dir,
    wait_for,
)

PACKAGE = ROOT / "vendor/blaumohn/gaksash-cli"
INDEX_PHP = PACKAGE / "src/resources/project-public/index.php"
ROUTER = PACKAGE / "scripts/php-dev-server-router.php"
HOST = "127.0.0.1"
TIMEOUT = 30
# Erzeugt eine Aufgabe für den Absender 127.0.0.1 im Projekt argv[1].
CHALLENGE_PHP = r"""
require $argv[1] . '/vendor/autoload.php';
use Gaksash\Runtime\AppContext;
use Gaksash\Runtime\ConfigCompiled;
$root = $argv[1];
$context = AppContext::fromConfig(
    new ConfigCompiled($root),
    $root,
    dirname($root),
    ''
);
$hash = $context->ipHashService->hashIp('127.0.0.1');
$captcha = $context->captchaService->createChallenge($hash);
echo json_encode([$captcha['captcha_id'], $captcha['solution_text']]);
"""
FIELDS = {
    "name": "Erika Muster",
    "email": "erika@example.com",
    "telefon": "0221 123",
    "message": "Bitte den Absatz erneuern.",
}


class HandwerkKontaktTest(unittest.TestCase):
    """Formular, Bestätigung und Begrenzung am laufenden PHP-Server."""

    def setUp(self):
        base = temp_dir(self)
        self.app = make_project(base)
        built = run_cli(self.app, "build", "dev")
        self.assertEqual(0, built.returncode, built.stdout + built.stderr)
        (self.app / "public").mkdir(exist_ok=True)
        shutil.copy2(INDEX_PHP, self.app / "public/index.php")
        config = json.loads(
            (self.app / "var/config/config.json").read_text(
                encoding="utf-8"
            )
        )
        self.max_post = int(config["values"]["CONTACT_MAX_POST"])
        self.log = Path(base) / "php.log"
        port = free_port()
        server = Running(
            [
                "php",
                "-S",
                f"{HOST}:{port}",
                "-t",
                str(self.app / "public"),
                str(ROUTER),
            ],
            self.app,
            self.log,
            cli_env(self.app),
        )
        self.addCleanup(server.stop)
        self.assertTrue(
            wait_for(lambda: port_open(port), 30), read(self.log)
        )
        self.base_url = f"http://{HOST}:{port}"

    def challenge(self):
        """Neue CAPTCHA-Aufgabe: Kennung und Lösung."""
        done = subprocess.run(
            ["php", "-r", CHALLENGE_PHP, str(self.app)],
            cwd=self.app,
            capture_output=True,
            text=True,
            timeout=TIMEOUT,
            check=False,
        )
        self.assertEqual(0, done.returncode, done.stdout + done.stderr)
        captcha_id, solution = json.loads(done.stdout)
        return captcha_id, solution

    def request(self, path, fields=None):
        """Status und Text der Antwort; Fehlerstatus ohne Ausnahme."""
        data = None
        if fields is not None:
            data = urllib.parse.urlencode(fields).encode()
        req = urllib.request.Request(
            f"{self.base_url}{path}",
            data=data,
            headers={"Accept-Language": "de"},
        )
        try:
            with urllib.request.urlopen(req, timeout=TIMEOUT) as answer:
                return answer.status, answer.read().decode("utf-8")
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode("utf-8")

    def send(self, answer=None):
        """Formular senden; ohne answer mit der gültigen Lösung einer
        neuen Aufgabe."""
        captcha_id, solution = self.challenge()
        return self.request(
            "/kontakt",
            {
                **FIELDS,
                "captcha_id": captcha_id,
                "captcha_answer": solution if answer is None else answer,
            },
        )

    def test_valid_solution_confirms_then_limit_rejects(self):
        status, form = self.request("/kontakt")
        self.assertEqual(200, status, form)
        self.assertIn('name="captcha_id"', form)

        # Sendung 1: gültige Lösung, Bestätigung mit den Eingaben.
        status, body = self.send()
        self.assertEqual(200, status, body)
        self.assertIn("Vielen Dank", body)
        self.assertIn(FIELDS["name"], body)

        # Sendungen 2 bis CONTACT_MAX_POST: noch nicht begrenzt; die
        # falsche Lösung wird als ungültig abgelehnt (400).
        for number in range(2, self.max_post + 1):
            with self.subTest(sendung=number):
                status, body = self.send("falsch")
                self.assertEqual(400, status, body)

        # Die nächste Sendung wird abgewiesen, auch mit gültiger Lösung.
        status, body = self.send()
        self.assertEqual(429, status, body)
        self.assertIn("Zu viele Anfragen", body)
        self.assertNotIn("Vielen Dank", body)


if __name__ == "__main__":
    unittest.main()
