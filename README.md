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
- Für die Entwicklung an CLI oder Laufzeit (optional): je ein lokaler Ordner
  mit beiden Paketen, angegeben in `GAKSASH_CLI_PATH` und
  `GAKSASH_RUNTIME_PATH`. Ohne sie holt Composer beide von GitHub.

## Schnellstart

Lokal die Demo bauen (hier mit lokalen Quellen für CLI und Laufzeit; ohne sie
entfallen die beiden `export`-Zeilen und `php scripts/lokale-quellen.php`, und
`composer install` läuft ohne `COMPOSER=…`):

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

Hinweis: Die Datei `composer.lock` fehlt bewusst; `composer install` löst die
Pakete beim Aufruf auf.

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

## Angebote

Je Kundin oder Kunde gibt es einen privaten Kostenvoranschlag unter
`/angebot?token=…`. Ohne Token zeigt `/angebot` nur eine Erklärseite, ein
ungültiges oder abgelaufenes Token ergibt 403 mit einer Fehlerseite.

1. **Datei anlegen:** `vorlage/fixtures/angebote/<profil>.yaml` (Vorlage:
   `demo-kundin.yaml`; der Name besteht aus `a-z`, `0-9` und `-` und ist
   zugleich das Token-Profil). Pflichtfelder: `kunde`, `datum`, `gueltig_bis`
   (ISO-Datum in Anführungszeichen, z. B. `"2026-12-31"`) und `posten` mit
   `text` je Sprache aus `CONTENT_LANGS`, `menge` (ganze Zahl ab 1) und
   `einzelpreis` in Cent; `hinweis` je Sprache ist freiwillig. Der Ordner
   `angebote/` braucht mindestens eine Datei, sonst lehnt die CLI den Build
   ab.
2. **Bauen:** `vendor/bin/cli build dev` prüft die Datei gegen
   `build/schemas/angebot.schema.json` und erzeugt je Sprache die private
   Seite `angebot/privat/<profil>.<lang>.html` im HTML-Cache. Ein entferntes
   Angebot verschwindet beim nächsten Build wieder.
3. **Token ausstellen:** `vendor/bin/cli token dev add <profil> --ttl-days=30`
   gibt das Token aus; ohne Seite für das Profil meldet der Befehl „hat keine
   Seite“. Den Link `/angebot?token=<token>` schickt man der Kundin oder dem
   Kunden.
4. **Veröffentlichen:** `vendor/bin/cli publish <pipeline>` baut und lädt die
   Seiten ohne Deploy auf den Host; danach das Token dort ausstellen (`token
   <pipeline> add <profil>`).

Die Angebotsdaten stehen nur in der privaten Seite, nie in `public/`, in
Skripten oder auf öffentlichen Seiten. Alle Daten der Demo sind erfunden.

**Hinweise zum Veröffentlichen**

- `cli publish` entfernt auf dem Host HTML-Seiten, die nicht mehr im Build
  sind: Ein lokal entferntes Angebot ist danach auch mit gültigem Token nicht
  mehr abrufbar. Das gilt ab gaksash-runtime 637cec3; nach
  `composer update blaumohn/gaksash-runtime` einmal deployen. Zusätzlich lässt
  sich das Token des Profils auf dem Host sperren, etwa um ein Angebot sofort
  zu sperren: `vendor/bin/cli token <pipeline> list <profil>` zeigt die
  Freigaben, `vendor/bin/cli token <pipeline> revoke <profil>
  <hash-präfix-oder-label>` entfernt sie.
- Ein vorhandener `hinweis` braucht einen Text in jeder Sprache aus
  `CONTENT_LANGS`, sonst bricht der Build ab.

### Angebot online annehmen

Auf der privaten Seite steht ein Knopf „Angebot annehmen“. Er sendet ein
Formular per POST an `/angebot/annehmen`; ein kleines Skript hängt dafür
Token und Sprache der aktuellen Adresse an das Ziel an (die fertige Seite
kennt das Token nicht). Ohne JavaScript bleibt das Formular verborgen, die
Seite zeigt je Sprache einen Hinweis und den Weg zum Kontakt.

Das Modul `vorlage/php/Runtime/AngebotModule.php` (erklärt in
`vorlage/build/site.yaml`) nutzt nur öffentliche Namen der Laufzeit:

- Die Anfrage braucht ein gültiges Token (sonst 403 mit der Fehlerseite) und
  ein Profil mit privater Seite; die Ratengrenze ist `CONTACT_MAX_POST` je
  `RATE_LIMIT_WINDOW_SECONDS` (darüber 429).
- Bei der ersten Annahme geht eine Mail an `MAIL_TO_EMAIL` mit Profil und
  Zeitpunkt; danach entsteht die Markierung
  `var/state/angebote/<profil>.angenommen`. Die Antwort ist die Bestätigung
  `angebot/<lang>/angenommen.html`. Eine zweite Annahme zeigt dieselbe
  Bestätigung ohne weitere Mail.
- Scheitert die Mail, entsteht keine Markierung; die Kundin sieht eine
  Fehlerseite (500) und kann es erneut versuchen, der Fehler steht im Log.
- Den Stand sieht der Betrieb an den Dateien in `var/state/angebote/` im
  aktiven App-Ordner des Hosts oder über die Aufgabe `angebot_status`: Sie
  liefert die angenommenen Profile, sortiert, eines je Zeile. Die CLI hat dafür
  noch keinen Befehl; die Aufgabendatei
  `var/tasks/<Zeitstempel>-angebot_status.ini` (`[task]`, `type=angebot_status`,
  `task_id=<Kennung>`) legt man auf dem Host ab, ruft `/tasks/dispatch` auf und
  liest `var/tasks/results/<Kennung>.result`.
- Die Markierungen überstehen einen Deploy: Ein Folge-Deploy übernimmt
  `var/state/angebote` in den neuen App-Ordner. `angebot_status` nennt frühere
  Annahmen weiter, und eine erneute Annahme sendet keine zweite Mail. Das gilt
  mit der CLI ab Commit f7f767e (nach `composer update
  blaumohn/gaksash-cli`); beim ersten Deploy mit dieser CLI werden die
  vorhandenen Markierungen schon übernommen.
- Eine Lücke bleibt: Eine Annahme genau zwischen Übernahme und Wechsel kann
  verloren gehen. Der verbindliche Nachweis einer Annahme ist die Mail; sie
  daher aufbewahren.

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

`composer run ci:preview` startet den Preview-Lauf. Der Container holt die
Pakete nach `composer.json` von GitHub; `composer.lokal.json` wirkt dort nicht.

## Deploy

Ein Push auf den Zweig `preview` oder `prod` startet
`.github/workflows/deploy.yml`; der Workflow ruft `vendor/bin/cli deploy`
mit dem Zweignamen auf. Von Hand lässt er sich ebenfalls starten
(`workflow_dispatch`) und gilt dann als erster Deploy. Die Datei stammt aus
dem CLI-Paket und wird nicht von Hand geändert.

**Einrichten:**

1. In GitHub unter *Settings → Environments* die Umgebungen `preview` und
   `prod` anlegen (Namen wie die Zweige).
2. In jeder Umgebung die Werte setzen: Geheimnisse unter *Secrets*, der Rest
   unter *Variables*.

**Werte je Umgebung:** Was `pipeline-config/preview.yaml` und `prod.yaml`
schon setzen, ist auf GitHub nicht nötig. Es fehlen:

- Variablen: `APP_ROOT_URL`, `MAIL_TO_EMAIL`, `SMTP_HOST`, `SMTP_USER`,
  `SMTP_FROM_EMAIL`, `SFTP_SERVER_DIR`.
- Geheimnisse: `SMTP_PASS`, `SFTP_HOST`, `SFTP_USER`, `SFTP_PASS`,
  `SSH_KNOWN_HOST_LINE`.

Host, Benutzer, Ziel und Adressen (`SMTP_HOST`, `SMTP_USER`,
`SMTP_FROM_EMAIL`, `MAIL_TO_EMAIL`, `SFTP_HOST`, `SFTP_USER`,
`SFTP_SERVER_DIR`, `SSH_KNOWN_HOST_LINE`) dürfen auch Geheimnisse sein; der
Workflow nimmt dann das Geheimnis, sonst die Variable. Passwörter
(`SMTP_PASS`, `SFTP_PASS`) nur als Geheimnis.

**Unterschiede:** `preview` bringt `SITE_NAME`, `CONTENT_PATH` und
`CONTENT_LANGS` (Demo-Inhalt) schon mit. Für `prod` setzt man diese drei in
der Umgebung `prod` selbst, `SITE_NAME` als Variable. Außerdem braucht jede
Umgebung einen eigenen Zielordner: `SFTP_SERVER_DIR` darf in `preview` und
`prod` gleich sein (z. B. `/`), wenn jede Umgebung einen eigenen
SFTP-Benutzer mit eigenem Startordner hat. Nur bei gleichem Benutzer braucht
es getrennte Ordner, sonst überschreibt ein Deploy den anderen.

**Fehlender Pflichtwert:** Fehlt ein Wert, den die Pipeline verlangt, bricht
der Deploy im Schritt Setup ab, bevor etwas hochgeladen wird, und nennt den
Wert.

**Workflow auffrischen:** Nach einem Update der CLI (`composer update
blaumohn/gaksash-cli`) die Vorlage neu kopieren und die Änderung einchecken:

```bash
cp vendor/blaumohn/gaksash-cli/src/resources/github/deploy.yml \
  .github/workflows/deploy.yml
```
