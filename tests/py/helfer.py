"""Kleine Helfer für die Python-Tests der Handwerk-Vorlage.

Ein temporäres Projekt ist eine Kopie der Projektdateien (ohne vendor,
node_modules, var, public, .venv und Git-Daten); vendor und die
node_modules der Vorlage sind Symlinks auf die Installation im Projekt.
Der Befehl ist vendor/bin/cli mit APP_PROJECT_ROOT auf die Kopie.
"""

import os
import shutil
import signal
import socket
import subprocess
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
VORLAGE = "vorlage"
NODE_MODULES = ROOT / VORLAGE / "node_modules"
CLI = ROOT / "vendor/bin/cli"
# Ohne Kopie: in der Projektwurzel diese Einträge, überall die Ordner
# der Abhängigkeiten und Zwischenstände.
TOP_SKIPPED = (".git", ".venv", ".local", ".ki-dev", "vendor", "var", "public")
EVERYWHERE_SKIPPED = ("node_modules", ".astro", ".phpunit.result.cache")
# Pflicht-Abhängigkeiten, ohne die kein echter Build läuft.
HINT = "einmal vorab: vendor/bin/cli setup dev"


def require_deps():
    """Fehlt node_modules der Vorlage oder vendor, schlägt der Test fehl
    (ein Überspringen gäbe es nicht: keine übersprungenen Tests)."""
    for path in (NODE_MODULES, ROOT / "vendor/autoload.php"):
        if not path.exists():
            raise AssertionError(f"{path} fehlt; {HINT}")


def free_port():
    """Freien TCP-Port auf 127.0.0.1 ermitteln und wieder freigeben."""
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def port_open(port):
    try:
        with socket.create_connection(("127.0.0.1", port), 1):
            return True
    except OSError:
        return False


def wait_for(predicate, timeout=15.0):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if predicate():
            return True
        time.sleep(0.1)
    return False


def read(path):
    """Inhalt von path; leer, solange ein Build die Datei ersetzt."""
    try:
        return Path(path).read_text(encoding="utf-8")
    except FileNotFoundError:
        return ""


def contains(path, text):
    return text in read(path)


def _ignore(directory, names):
    skipped = list(EVERYWHERE_SKIPPED)
    if Path(directory) == ROOT:
        skipped += TOP_SKIPPED
    return [name for name in names if name in skipped]


def make_project(base):
    """Temporäres Projekt unter base/app; liefert dessen Pfad."""
    require_deps()
    app = Path(base) / "app"
    shutil.copytree(ROOT, app, ignore=_ignore, symlinks=True)
    (app / "vendor").symlink_to(ROOT / "vendor")
    (app / VORLAGE / "node_modules").symlink_to(NODE_MODULES)
    # start dev läuft über Python des Projekts.
    (app / ".venv").symlink_to(ROOT / ".venv")
    return app


def cli_env(app):
    env = dict(os.environ)
    for name in ("TEMPLATE_PATH", "PYTHONPATH"):
        env.pop(name, None)
    env["APP_PROJECT_ROOT"] = str(app)
    return env


def cli(app, *args):
    """vendor/bin/cli im Projekt app; Argumente als Liste."""
    return [str(app / "vendor/bin/cli"), *args]


def run_cli(app, *args, timeout=300):
    return subprocess.run(
        cli(app, *args),
        cwd=app,
        env=cli_env(app),
        capture_output=True,
        text=True,
        timeout=timeout,
        check=False,
    )


class Running:
    """Startet einen Befehl in eigener Prozessgruppe und beendet sie."""

    def __init__(self, cmd, cwd, log, env):
        # Schließt stop(); die Datei lebt so lange wie der Prozess.
        self._log = open(log, "w", encoding="utf-8")  # noqa: SIM115
        self.proc = subprocess.Popen(
            cmd,
            cwd=cwd,
            env=env,
            stdout=self._log,
            stderr=subprocess.STDOUT,
            start_new_session=True,
        )

    def stop(self):
        if self.proc.poll() is None:
            os.killpg(self.proc.pid, signal.SIGTERM)
            try:
                self.proc.wait(timeout=10)
            except subprocess.TimeoutExpired:
                os.killpg(self.proc.pid, signal.SIGKILL)
                self.proc.wait(timeout=10)
        self._log.close()


def temp_dir(case):
    """Temporäres Verzeichnis, nach dem Test von case aufgeräumt."""
    tmp = tempfile.TemporaryDirectory()
    case.addCleanup(tmp.cleanup)
    return tmp.name
