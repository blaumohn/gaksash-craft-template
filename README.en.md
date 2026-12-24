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
- While `gaksash-cli` and `gaksash-runtime` are not on GitHub yet: a local
  folder for each package, given in `GAKSASH_CLI_PATH` and
  `GAKSASH_RUNTIME_PATH`.

## Quick start

Build the demo locally:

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

Note: There is deliberately no `composer.lock`. It appears once both
framework repos are on GitHub and `composer install` runs without local
sources.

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

`composer run ci:preview` starts the preview run. As long as `gaksash-cli`
and `gaksash-runtime` are not on GitHub, the local sources are required (see
Requirements); only after that does `composer install` work in the
container without them.

## Deploy

Deploying through GitHub environments comes in a later step (`cli deploy`);
there are no instructions for it here yet.
