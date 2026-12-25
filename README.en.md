<p align="right"><a href="README.md">Deutsch</a> | English</p>

---

# gaksash-craft-template

Craft business template (Astro) with a **home page, services, work examples
and contact page** for small PHP shared-hosting sites, shown with an invented
shoe studio. The project only holds the template, demo content and pipeline
values; the runtime (`blaumohn/gaksash-runtime`) and the CLI
(`blaumohn/gaksash-cli`) come in through Composer.

## Requirements

- PHP 8.2 with `ext-dom`, Composer 2, git
- Node.js and npm (Astro build; `cli setup dev` installs the packages under
  `vorlage/`)
- Python 3 for `cli setup dev`
- For work on the CLI or the runtime (optional): a local folder for each
  package, given in `GAKSASH_CLI_PATH` and `GAKSASH_RUNTIME_PATH`. Without
  them Composer fetches both from GitHub.

## Quick start

Build the demo locally (here with local sources for CLI and runtime; without
them drop the two `export` lines and `php scripts/lokale-quellen.php`, and run
`composer install` without `COMPOSER=…`):

```bash
git clone "$REPLACE_WITH_REPOSITORY_URL" gaksash-craft-template
cd gaksash-craft-template
export GAKSASH_CLI_PATH=/path/to/gaksash-cli
export GAKSASH_RUNTIME_PATH=/path/to/gaksash-runtime
php scripts/lokale-quellen.php
COMPOSER=composer.lokal.json composer install
vendor/bin/cli setup dev
vendor/bin/cli build dev
```

`scripts/lokale-quellen.php` writes `composer.lokal.json`: the
`composer.json` in which path entries for the two folders replace the vcs
entries of the CLI and the runtime. Without `GAKSASH_CLI_PATH` or
`GAKSASH_RUNTIME_PATH` the script exits with 1 and creates nothing.
`composer.lokal.json` and `composer.lokal.lock` are not checked in.

The built demo then sits in `var/cache/html` (home page, services, work
examples, contact, language selection and error pages in de and en); scripts
and images sit in `public/_astro` and `public/media`. To view it:

```bash
vendor/bin/cli start dev
```

The demo then runs at <http://127.0.0.1:8080/>.

Note: There is deliberately no `composer.lock`; `composer install` resolves
the packages when it runs.

## Tests

```bash
composer run test
```

The script runs the PHP tests (`vendor/bin/phpunit -c tests/phpunit.xml`) and
the Python tests (`.venv/bin/python -m pytest -q tests/py`). The tests build
the template with the real runtime and therefore need
`vendor/bin/cli setup dev` beforehand (it also creates `.venv`).

`composer run lint:grenze` checks the public/internal boundary of the runtime
(layout `vorlage`); `composer run test` runs it before the tests.

## Quotes

Each customer gets a private quote at `/angebot?token=…`. Without a token,
`/angebot` only shows an explanation page; an invalid or expired token gives
403 with an error page.

1. **Create the file:** `vorlage/fixtures/angebote/<profile>.yaml` (template:
   `demo-kundin.yaml`; the name consists of `a-z`, `0-9` and `-` and is also
   the token profile). Required fields: `kunde` (customer), `datum` (date),
   `gueltig_bis` (valid until; ISO dates in quotes, e.g. `"2026-12-31"`) and
   `posten` (items) with `text` per language from `CONTENT_LANGS`, `menge`
   (quantity, whole number from 1) and `einzelpreis` (unit price) in cents;
   `hinweis` (note) per language is optional. The folder `angebote/` needs at
   least one file, otherwise the CLI rejects the build.
2. **Build:** `vendor/bin/cli build dev` checks the file against
   `build/schemas/angebot.schema.json` and writes the private page
   `angebot/privat/<profile>.<lang>.html` per language into the HTML cache. A
   removed quote disappears with the next build.
3. **Issue a token:** `vendor/bin/cli token dev add <profile> --ttl-days=30`
   prints the token; for a profile without a page the command reports "hat
   keine Seite". Send the link `/angebot?token=<token>` to the customer.
4. **Publish:** `vendor/bin/cli publish <pipeline>` builds and uploads the
   pages to the host without a deploy; then issue the token there (`token
   <pipeline> add <profile>`).

The quote data only appears in the private page, never in `public/`, in
scripts or on public pages. All demo data is made up.

**Notes on publishing**

- `cli publish` removes HTML pages from the host that are no longer in the
  build: a quote removed locally is then no longer reachable, even with a
  valid token. This applies from gaksash-runtime 637cec3 onwards; after
  `composer update blaumohn/gaksash-runtime` deploy once. Additionally, the
  profile's token can be blocked on the host, e.g. to block a quote at once:
  `vendor/bin/cli token <pipeline> list <profile>` shows the grants,
  `vendor/bin/cli token <pipeline> revoke <profile> <hash-prefix-or-label>`
  removes them.
- An existing `hinweis` (note) needs a text in every language from
  `CONTENT_LANGS`, otherwise the build aborts.

### Accepting a quote online

The private page has an "Accept quote" button. It sends a form by POST to
`/angebot/annehmen`; a small script appends the token and language of the
current address to the target (the finished page does not know the token).
Without JavaScript the form stays hidden; the page shows a hint per language
and the way to the contact page.

The module `vorlage/php/Runtime/AngebotModule.php` (declared in
`vorlage/build/site.yaml`) only uses public names of the runtime:

- The request needs a valid token (otherwise 403 with the error page) and a
  profile with a private page; the rate limit is `CONTACT_MAX_POST` per
  `RATE_LIMIT_WINDOW_SECONDS` (above that: 429).
- On the first acceptance a mail goes to `MAIL_TO_EMAIL` with the profile and
  the time; then the marker `var/state/angebote/<profile>.angenommen` is
  written. The answer is the confirmation `angebot/<lang>/angenommen.html`. A
  second acceptance shows the same confirmation without another mail.
- If the mail fails, no marker is written; the customer sees an error page
  (500) and can try again, and the error is in the log.
- Operations see the state in the files under `var/state/angebote/` in the
  active app folder on the host, or through the task `angebot_status`: it
  returns the accepted profiles, sorted, one per line. The CLI has no command
  for it yet; put the task file `var/tasks/<timestamp>-angebot_status.ini`
  (`[task]`, `type=angebot_status`, `task_id=<id>`) on the host, call
  `/tasks/dispatch` and read `var/tasks/results/<id>.result`.
- The markers survive a deploy: a following deploy copies
  `var/state/angebote` into the new app folder. `angebot_status` keeps listing
  earlier acceptances, and accepting again sends no second mail. This applies
  with the CLI from commit f7f767e (after `composer update
  blaumohn/gaksash-cli`); on the first deploy with this CLI the existing
  markers are already carried over.
- One gap remains: an acceptance made exactly between the copy and the switch
  can be lost. The mail is the binding proof of an acceptance, so keep it.

## Your own instance

- **Values:** `pipeline-config/dev.yaml`, `preview.yaml` and `prod.yaml`
  hold the defaults per stage. Missing values are shown as a commented
  template by `vendor/bin/cli config preview init`.
- **Content:** `vorlage/fixtures/` is the demo content (`CONTENT_PATH` in dev
  and preview). For your own site create your own content folder and set
  `CONTENT_PATH`, `CONTENT_LANGS` and `SITE_NAME` in `.local` or in the
  variables of the GitHub environment; `prod.yaml` deliberately does not name
  these three.
- **Template:** `vorlage/` holds the Astro sources, the build plan, the
  content schemas and the contact form (`TEMPLATE_PATH`). Origin and licence
  are in `vorlage/HERKUNFT.md` and `vorlage/LICENSE`.

## CI

The dev run of the CI (setup, build, tests, HTTP smoke, link check) runs in
the Docker container of the CLI package:

```bash
composer run ci:dev
```

`composer run ci:preview` starts the preview run. The container fetches the
packages from GitHub as given in `composer.json`; `composer.lokal.json` has no
effect there.

## Deploy

A push to the `preview` or `prod` branch starts
`.github/workflows/deploy.yml`; the workflow calls `vendor/bin/cli deploy`
with the branch name. It can also be started by hand (`workflow_dispatch`)
and then counts as a first deploy. The file comes from the CLI package and is
not edited by hand.

**Set-up:**

1. In GitHub under *Settings → Environments* create the environments
   `preview` and `prod` (named like the branches).
2. In each environment set the values: secrets under *Secrets*, the rest
   under *Variables*.

**Values per environment:** What `pipeline-config/preview.yaml` and
`prod.yaml` already set is not needed on GitHub. Still missing:

- Variables: `APP_ROOT_URL`, `MAIL_TO_EMAIL`, `SMTP_HOST`, `SMTP_USER`,
  `SMTP_FROM_EMAIL`, `SFTP_SERVER_DIR`.
- Secrets: `SMTP_PASS`, `SFTP_HOST`, `SFTP_USER`, `SFTP_PASS`,
  `SSH_KNOWN_HOST_LINE`.

Hosts, users, target and addresses (`SMTP_HOST`, `SMTP_USER`,
`SMTP_FROM_EMAIL`, `MAIL_TO_EMAIL`, `SFTP_HOST`, `SFTP_USER`,
`SFTP_SERVER_DIR`, `SSH_KNOWN_HOST_LINE`) may also be secrets; the workflow
then takes the secret, otherwise the variable. Passwords (`SMTP_PASS`,
`SFTP_PASS`) are secrets only.

**Differences:** `preview` already brings `SITE_NAME`, `CONTENT_PATH` and
`CONTENT_LANGS` (demo content). For `prod` set these three in the `prod`
environment yourself, `SITE_NAME` as a variable. Each environment also needs
its own target folder: `SFTP_SERVER_DIR` may be the same in `preview` and
`prod` (e.g. `/`) if each environment has its own SFTP user with its own start
folder. Only with the same user are separate folders needed, otherwise one
deploy overwrites the other.

**Missing required value:** If a value the pipeline requires is missing, the
deploy aborts in the Setup step before anything is uploaded, and names the
value.

**Refreshing the workflow:** After updating the CLI (`composer update
blaumohn/gaksash-cli`) copy the template again and commit the change:

```bash
cp vendor/blaumohn/gaksash-cli/src/resources/github/deploy.yml \
  .github/workflows/deploy.yml
```
