<p align="right">Deutsch | <a href="README.en.md">English</a></p>

---

# gaksash-craft-template

Handwerk-Vorlage (Astro) mit **Startseite, Leistungen, Werkstücken und
Kontakt** für kleine PHP-Shared-Hosting-Seiten, gezeigt an einem erfundenen
Schuh-Studio. Das Projekt bringt nur Vorlage, Demo-Inhalt und Pipeline-Werte
mit; Laufzeit (`blaumohn/gaksash-runtime`) und CLI (`blaumohn/gaksash-cli`)
kommen per Composer.

## Voraussetzungen

- PHP 8.2 mit `ext-dom`, Composer 2, git
- Node.js und npm (Astro-Build; `cli setup dev` installiert die Pakete unter
  `vorlage/`)
- Python 3 für `cli setup dev`
- Solange die Pakete `gaksash-cli` und `gaksash-runtime` nicht auf GitHub
  liegen: je ein lokaler Ordner mit beiden Paketen, angegeben in
  `GAKSASH_CLI_PATH` und `GAKSASH_RUNTIME_PATH`.

## Schnellstart

Lokal die Demo bauen:

```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" gaksash-craft-template
cd gaksash-craft-template
export GAKSASH_CLI_PATH=/pfad/zum/gaksash-cli
export GAKSASH_RUNTIME_PATH=/pfad/zur/gaksash-runtime
php scripts/lokale-quellen.php
COMPOSER=composer.lokal.json composer install
vendor/bin/cli setup dev
vendor/bin/cli build dev
```

`scripts/lokale-quellen.php` schreibt `composer.lokal.json`: die
`composer.json`, in der path-Einträge auf die beiden Ordner die vcs-Einträge
von CLI und Laufzeit ersetzen. Ohne
`GAKSASH_CLI_PATH` oder `GAKSASH_RUNTIME_PATH` endet das Skript mit Exit 1
und legt nichts an. `composer.lokal.json` und `composer.lokal.lock` sind
nicht eingecheckt.

Die gebaute Demo liegt danach in `var/cache/html` (Startseite, Leistungen,
Werkstücke, Kontakt, Sprachauswahl und Fehlerseiten in de und en); Skripte
und Bilder liegen in `public/_astro` und `public/media`. Zum Ansehen:

```bash
vendor/bin/cli start dev
```

Die Demo läuft dann auf <http://127.0.0.1:8080/>.

Hinweis: Die Datei `composer.lock` fehlt bewusst. Sie entsteht, sobald beide
Gerüst-Repos auf GitHub liegen und `composer install` ohne lokale Quellen
läuft.

## Tests

```bash
composer run test
```

Das Skript führt die PHP-Tests (`vendor/bin/phpunit -c tests/phpunit.xml`) und
die Python-Tests (`.venv/bin/python -m pytest -q tests/py`) aus. Die Tests
bauen die Vorlage mit der echten Laufzeit und brauchen daher vorab
`vendor/bin/cli setup dev` (legt auch `.venv` an).

`composer run lint:grenze` prüft die Grenze zwischen öffentlicher und interner
Laufzeit (Lage `vorlage`); `composer run test` führt sie vor den Tests aus.

## Eigene Instanz

- **Werte:** `pipeline-config/dev.yaml`, `preview.yaml` und `prod.yaml`
  tragen die Vorgaben je Phase. Fehlende Werte zeigt
  `vendor/bin/cli config preview init` als kommentierte Vorlage.
- **Inhalt:** `vorlage/fixtures/` ist der Demo-Inhalt (`CONTENT_PATH` in dev und
  preview). Für die eigene Seite einen eigenen Inhaltsordner anlegen und
  `CONTENT_PATH`, `CONTENT_LANGS` und `SITE_NAME` in `.local` oder in den
  Variablen der GitHub-Umgebung setzen; `prod.yaml` nennt diese drei bewusst
  nicht.
- **Vorlage:** `vorlage/` enthält die Astro-Quellen, den Build-Plan, die
  Inhaltsschemas und das Kontaktformular (`TEMPLATE_PATH`). Herkunft und
  Lizenz stehen in `vorlage/HERKUNFT.md` und `vorlage/LICENSE`.

## CI

Der Dev-Lauf der CI (Setup, Build, Tests, HTTP-Smoke, Link-Check) läuft im
Docker-Container des CLI-Pakets:

```bash
composer run ci:dev
```

`composer run ci:preview` startet den Preview-Lauf. Solange `gaksash-cli`
und `gaksash-runtime` nicht auf GitHub liegen, sind die lokalen Quellen
nötig (siehe Voraussetzungen); erst danach läuft `composer install` im
Container ohne sie.

## Deploy

Der Deploy über GitHub-Umgebungen kommt in einem späteren Schritt
(`cli deploy`); hier gibt es dazu noch keine Anleitung.
