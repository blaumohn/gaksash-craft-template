// Build der Handwerk-Vorlage für den command-Eintrag im Build-Plan.
//
// Aufruf durch das Gerüst (cwd = App-Root): node {template}/build.mjs;
// {template} ist die aufgelöste Vorlagenwurzel, der Ordnername ist frei.
// Liest nur BUILD_CONTENT_PATH, BUILD_LANGS, BUILD_BASE_PATH, BUILD_OUT_DIR,
// BUILD_PUBLIC_DIR und BUILD_SITE_NAME. Liest start.yaml, leistungen.yaml,
// oeffnungszeiten.yaml und werkstuecke/*.yaml (nicht rekursiv) unter
// BUILD_CONTENT_PATH (Schemas prüft das Gerüst vorher; hier: Text je
// Sprache, jeder tag höchstens einmal, leistung eines Werkstücks ist eine
// id aus leistungen.yaml, Bilddatei werkstuecke/bilder/<bild> liegt vor).
// Liest außerdem angebote/*.yaml (nicht rekursiv; fehlt der Ordner oder ist
// er leer, entstehen keine privaten Seiten): Dateiname aus a-z, 0-9 und -,
// Daten als ISO-Datum, Text je Sprache für jeden Posten und den Hinweis.
// Baut mit Astro (Programm-API, base = BUILD_BASE_PATH) unter
// BUILD_OUT_DIR je Sprache die Seiten home/<lang>/index.html,
// leistungen/<lang>/index.html und werkstuecke/<lang>/index.html, das
// Kontaktformular kontakt/<lang>/index.html mit Bestätigung
// kontakt/<lang>/gesendet.html, die Fehlerseite fehler/<lang>.html und
// die 404-Seite error-not-found.<lang>.html, dazu einmal die
// Sprachauswahl sprachauswahl.html und die Fehlerseite ohne Sprache
// fehler.html, die öffentliche Angebotsseite angebot/<lang>/index.html, die
// Bestätigung angebot/<lang>/angenommen.html (Laufzeit-Modul Angebot
// annehmen) und die Seite für ein ungültiges Token error-token-invalid.<lang>.html; je
// Angebot und Sprache die private Seite angebot/privat/<profil>.<lang>.html
// (angebot/privat/ wird vor jedem Lauf geleert, damit entfernte Angebote
// nicht bleiben). Die Angebotsdaten gehen nur über das virtuelle Modul
// virtual:handwerk/angebote an die private Seite, nicht an das Modul
// virtual:handwerk/site, das Komponenten mit Client-Skript importieren.
// Die Markierungen für Kontakt-Modul
// und Laufzeitseiten prüft das Gerüst nach dem Build, nicht dieses
// Skript. Legt die Assets unter BUILD_PUBLIC_DIR/_astro/ ab und kopiert
// die Bilder der Werkstücke byte-gleich nach
// BUILD_PUBLIC_DIR/media/werkstuecke/. Astro schreibt Ausgabe und Cache
// in einen temporären Ordner unter var/ des App-Roots.
// Fehler: Exit-Code 1 und Meldung auf stderr; fehlt eine Ausgabe von
// Astro, nennt die Meldung ihren Pfad unter dist/.

import { existsSync } from 'node:fs';
import {
  copyFile,
  cp,
  mkdir,
  mkdtemp,
  readdir,
  readFile,
  rm,
  symlink,
} from 'node:fs/promises';
import { basename, dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';

const ROOT = dirname(fileURLToPath(import.meta.url));
const VIRTUAL_ID = 'virtual:handwerk/site';
const VIRTUAL_ANGEBOTE_ID = 'virtual:handwerk/angebote';
const ASSETS = '_astro';
const START_FILE = 'start.yaml';
const LEISTUNGEN_FILE = 'leistungen.yaml';
const OEFFNUNGSZEITEN_FILE = 'oeffnungszeiten.yaml';
const WERKSTUECKE_DIR = 'werkstuecke';
const BILDER_DIR = 'bilder';
const ANGEBOTE_DIR = 'angebote';
/** Private Seiten unter BUILD_OUT_DIR: angebot/privat/<profil>.<lang>.html. */
const ANGEBOT_PRIVAT_DIR = join('angebot', 'privat');
const PROFIL_NAME = /^[a-z0-9-]+$/;
const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;
/** Ziel der Werkstückbilder unter BUILD_PUBLIC_DIR (public-Ausgabe media/). */
const MEDIA_WERKSTUECKE = join('media', 'werkstuecke');
/**
 * Ausgaben der Vorlage: Datei unter Astros dist/ → Datei unter
 * BUILD_OUT_DIR; {lang} steht für jede Sprache aus BUILD_LANGS.
 */
const PAGES = [
  ['{lang}/index.html', 'home/{lang}/index.html'],
  ['{lang}/leistungen/index.html', 'leistungen/{lang}/index.html'],
  ['{lang}/werkstuecke/index.html', 'werkstuecke/{lang}/index.html'],
  ['{lang}/kontakt/index.html', 'kontakt/{lang}/index.html'],
  ['{lang}/kontakt/gesendet/index.html', 'kontakt/{lang}/gesendet.html'],
  ['{lang}/fehler/index.html', 'fehler/{lang}.html'],
  ['{lang}/nicht-gefunden/index.html', 'error-not-found.{lang}.html'],
  ['{lang}/token-ungueltig/index.html', 'error-token-invalid.{lang}.html'],
  ['{lang}/angebot/index.html', 'angebot/{lang}/index.html'],
  ['{lang}/angebot/angenommen/index.html', 'angebot/{lang}/angenommen.html'],
];
/** Einmalige Ausgaben ohne Sprache: Datei unter dist/ → BUILD_OUT_DIR. */
const SINGLE_PAGES = [
  ['sprachauswahl/index.html', 'sprachauswahl.html'],
  ['fehler/index.html', 'fehler.html'],
];

class BuildError extends Error {}

function env(name) {
  const value = process.env[name];
  if (value === undefined || value.trim() === '') {
    throw new BuildError(`Umgebungsvariable ${name} fehlt oder ist leer`);
  }
  return value;
}

function parseLangs(raw) {
  const langs = [];
  for (const part of raw.split(',')) {
    const lang = part.trim().toLowerCase();
    if (lang !== '' && !langs.includes(lang)) {
      langs.push(lang);
    }
  }
  if (langs.length === 0) {
    throw new BuildError('BUILD_LANGS enthält keine Sprache');
  }
  return langs;
}

async function readContent(contentPath, name) {
  const file = join(contentPath, name);
  let text;
  try {
    text = await readFile(file, 'utf8');
  } catch (error) {
    throw new BuildError(`${file}: nicht lesbar (${error.message})`);
  }
  let data;
  try {
    data = parse(text);
  } catch (error) {
    throw new BuildError(`${file}: kein gültiges YAML (${error.message})`);
  }
  if (data === null || typeof data !== 'object' || Array.isArray(data)) {
    throw new BuildError(`${file}: kein Mapping auf oberster Ebene`);
  }
  return { file, data };
}

/**
 * Jeder übersetzbare Text braucht einen Text je Sprache aus BUILD_LANGS.
 * fields: Liste aus [Feldname für die Meldung, Zuordnung Sprache → Text].
 */
function checkTexts(file, fields, langs) {
  for (const [name, texts] of fields) {
    if (texts === null || typeof texts !== 'object') {
      throw new BuildError(`${file}: Feld ${name} fehlt`);
    }
    for (const lang of langs) {
      const value = texts[lang];
      if (typeof value !== 'string' || value.trim() === '') {
        throw new BuildError(
          `${file}: Feld ${name}: kein Text für Sprache ${lang}`
        );
      }
    }
  }
}

function listOf({ file, data }, key) {
  const list = data[key];
  if (!Array.isArray(list)) {
    throw new BuildError(`${file}: Feld ${key} ist keine Liste`);
  }
  return list;
}

function checkStart(start, langs) {
  const hero = start.data.hero ?? {};
  checkTexts(
    start.file,
    [
      ['hero.titel', hero.titel],
      ['hero.text', hero.text],
    ],
    langs
  );
}

function checkLeistungen(leistungen, langs) {
  const fields = listOf(leistungen, 'leistungen').flatMap((item, index) => {
    const name = `leistungen[${item?.id ?? index}]`;
    return [
      [`${name}.titel`, item?.titel],
      [`${name}.text`, item?.text],
    ];
  });
  checkTexts(leistungen.file, fields, langs);
}

/** Jeder tag höchstens einmal; ein Hinweis braucht jede Sprache. */
function checkOeffnungszeiten(oeffnungszeiten, langs) {
  const seen = new Set();
  for (const item of listOf(oeffnungszeiten, 'tage')) {
    const tag = item?.tag;
    if (seen.has(tag)) {
      throw new BuildError(
        `${oeffnungszeiten.file}: tag ${tag} kommt mehrfach vor`
      );
    }
    seen.add(tag);
  }
  if (oeffnungszeiten.data.hinweis !== undefined) {
    checkTexts(
      oeffnungszeiten.file,
      [['hinweis', oeffnungszeiten.data.hinweis]],
      langs
    );
  }
}

/**
 * Werkstücke: je Datei *.yaml direkt in werkstuecke/ ein Eintrag mit id
 * aus dem Dateinamen, sortiert nach Dateiname wie beim Gerüst.
 */
async function readWerkstuecke(contentPath) {
  const dir = join(contentPath, WERKSTUECKE_DIR);
  let entries;
  try {
    entries = await readdir(dir, { withFileTypes: true });
  } catch (error) {
    throw new BuildError(`${dir}/: nicht lesbar (${error.message})`);
  }
  const names = entries
    .filter(entry => entry.isFile() && entry.name.endsWith('.yaml'))
    .map(entry => entry.name)
    .sort();
  const werkstuecke = [];
  for (const name of names) {
    const content = await readContent(dir, name);
    werkstuecke.push({ ...content, id: name.slice(0, -'.yaml'.length) });
  }
  return werkstuecke;
}

/**
 * Text je Sprache, leistung ist eine id aus leistungen.yaml, die
 * Bilddatei liegt unter werkstuecke/bilder/. Liefert je Werkstück den
 * Weg der Bildquelle.
 */
function checkWerkstuecke(werkstuecke, leistungen, contentPath, langs) {
  const ids = new Set(
    listOf(leistungen, 'leistungen').map(item => item?.id)
  );
  const bilder = join(contentPath, WERKSTUECKE_DIR, BILDER_DIR);
  return werkstuecke.map(({ file, data }) => {
    checkTexts(
      file,
      [
        ['titel', data.titel],
        ['beschreibung', data.beschreibung],
        ['bild_alt', data.bild_alt],
      ],
      langs
    );
    if (data.leistung !== undefined && !ids.has(data.leistung)) {
      throw new BuildError(
        `${file}: leistung ${data.leistung} ist keine id aus ${LEISTUNGEN_FILE}`
      );
    }
    const source = join(bilder, String(data.bild));
    if (!existsSync(source)) {
      throw new BuildError(
        `${file}: Bild ${data.bild} fehlt (erwartet: ${source})`
      );
    }
    return source;
  });
}

/** Bilder byte-gleich nach BUILD_PUBLIC_DIR/media/werkstuecke/. */
async function copyBilder(sources, publicDir) {
  const target = join(publicDir, MEDIA_WERKSTUECKE);
  await mkdir(target, { recursive: true });
  for (const source of sources) {
    await copyFile(source, join(target, basename(source)));
  }
}

/**
 * Angebote: je Datei *.yaml direkt in angebote/ ein Eintrag mit profil aus
 * dem Dateinamen, sortiert nach Dateiname. Ohne Ordner: keine Angebote.
 */
async function readAngebote(contentPath) {
  const dir = join(contentPath, ANGEBOTE_DIR);
  let entries;
  try {
    entries = await readdir(dir, { withFileTypes: true });
  } catch (error) {
    if (error.code === 'ENOENT') {
      return [];
    }
    throw new BuildError(`${dir}/: nicht lesbar (${error.message})`);
  }
  const names = entries
    .filter(entry => entry.isFile() && entry.name.endsWith('.yaml'))
    .map(entry => entry.name)
    .sort();
  const angebote = [];
  for (const name of names) {
    const content = await readContent(dir, name);
    angebote.push({ ...content, profil: name.slice(0, -'.yaml'.length) });
  }
  return angebote;
}

/** Ein ISO-Datum JJJJ-MM-TT, das es im Kalender gibt. */
function isCalendarDate(value) {
  const match = ISO_DATE.exec(String(value));
  if (match === null) {
    return false;
  }
  const date = new Date(`${value}T00:00:00Z`);
  return (
    !Number.isNaN(date.getTime()) &&
    date.toISOString().slice(0, 10) === String(value)
  );
}

/**
 * Dateiname aus a-z, 0-9 und -, Daten als Kalenderdatum, Text je Sprache
 * für jeden Posten und den Hinweis (falls vorhanden).
 */
function checkAngebote(angebote, langs) {
  for (const { file, data, profil } of angebote) {
    if (!PROFIL_NAME.test(profil)) {
      throw new BuildError(
        `${file}: Dateiname ${profil}.yaml: nur a-z, 0-9 und - erlaubt`
      );
    }
    for (const field of ['datum', 'gueltig_bis']) {
      if (!isCalendarDate(data[field])) {
        throw new BuildError(
          `${file}: Feld ${field}: kein gültiges Datum (JJJJ-MM-TT)`
        );
      }
    }
    const fields = listOf({ file, data }, 'posten').map((posten, index) => [
      `posten[${index}].text`,
      posten?.text,
    ]);
    if (data.hinweis !== undefined) {
      fields.push(['hinweis', data.hinweis]);
    }
    checkTexts(file, fields, langs);
  }
}

function checkCopy(langs) {
  for (const lang of langs) {
    if (!existsSync(join(ROOT, 'src', 'copy', `${lang}.ts`))) {
      throw new BuildError(
        `Vorlage ohne Beschriftungen für Sprache ${lang} (src/copy/${lang}.ts)`
      );
    }
  }
}

/** Kopiert dist/<source> nach BUILD_OUT_DIR/<target>. */
async function copyPage(dist, source, outDir, target) {
  const page = join(dist, source);
  if (!existsSync(page)) {
    throw new BuildError(`Astro hat ${source} nicht erzeugt`);
  }
  const file = join(outDir, target);
  await mkdir(dirname(file), { recursive: true });
  await cp(page, file);
}

/**
 * Vite-Plugin: stellt Name, Sprachen und Inhalt als Modul
 * virtual:handwerk/site bereit, die Angebote getrennt davon als Modul
 * virtual:handwerk/angebote (nur die private Seite importiert es).
 */
function sitePlugin(site, angebote) {
  const modules = new Map([
    [VIRTUAL_ID, site],
    [VIRTUAL_ANGEBOTE_ID, angebote],
  ]);
  return {
    name: 'handwerk-site',
    resolveId(id) {
      return modules.has(id) ? `\0${id}` : undefined;
    },
    load(id) {
      const value = modules.get(id.slice(1));
      return id.startsWith('\0') && value !== undefined
        ? `export default ${JSON.stringify(value)};`
        : undefined;
    },
  };
}

/**
 * Kopiert je Angebot und Sprache dist/<lang>/angebot/privat/<profil>/
 * index.html nach BUILD_OUT_DIR/angebot/privat/<profil>.<lang>.html.
 * Der Ordner wird vorher geleert: Der Befehls-Builder des Gerüsts löscht
 * nur die in outputs erklärten Dateien, nicht diese zusätzlichen.
 */
async function copyPrivatePages(dist, outDir, angebote, langs) {
  await rm(join(outDir, ANGEBOT_PRIVAT_DIR), { recursive: true, force: true });
  for (const { profil } of angebote) {
    for (const lang of langs) {
      await copyPage(
        dist,
        join(lang, 'angebot', 'privat', profil, 'index.html'),
        outDir,
        join(ANGEBOT_PRIVAT_DIR, `${profil}.${lang}.html`)
      );
    }
  }
}

async function main() {
  const contentPath = env('BUILD_CONTENT_PATH');
  const langs = parseLangs(env('BUILD_LANGS'));
  const basePath = env('BUILD_BASE_PATH');
  const outDir = env('BUILD_OUT_DIR');
  const publicDir = env('BUILD_PUBLIC_DIR');
  const siteName = env('BUILD_SITE_NAME');

  const start = await readContent(contentPath, START_FILE);
  const leistungen = await readContent(contentPath, LEISTUNGEN_FILE);
  const oeffnungszeiten = await readContent(contentPath, OEFFNUNGSZEITEN_FILE);
  checkStart(start, langs);
  checkLeistungen(leistungen, langs);
  checkOeffnungszeiten(oeffnungszeiten, langs);
  const werkstuecke = await readWerkstuecke(contentPath);
  const bilder = checkWerkstuecke(werkstuecke, leistungen, contentPath, langs);
  const angebote = await readAngebote(contentPath);
  checkAngebote(angebote, langs);
  checkCopy(langs);
  const site = {
    name: siteName,
    langs,
    start: start.data,
    leistungen: leistungen.data.leistungen,
    oeffnungszeiten: oeffnungszeiten.data,
    werkstuecke: werkstuecke.map(({ id, data }) => ({ id, ...data })),
  };

  // Astro verschiebt Dateien aus einem Ordner unter dem Arbeitsordner in
  // outDir (rename, gleiches Dateisystem) und legt ihn unter <cwd>/.astro
  // an, wenn outDir nicht unter dem Arbeitsordner liegt. Arbeitsordner und
  // outDir liegen daher in einem temporären Ordner neben BUILD_PUBLIC_DIR
  // (var/cache des App-Roots), der danach entfernt wird.
  const workBase = dirname(publicDir);
  await mkdir(workBase, { recursive: true });
  const work = await mkdtemp(join(workBase, 'handwerk-astro-'));
  const dist = join(work, 'dist');
  try {
    // Das Prerender-Bundle in outDir importiert Pakete der Vorlage; Node
    // findet sie über node_modules im Elternordner.
    await symlink(join(ROOT, 'node_modules'), join(work, 'node_modules'), 'dir');
    process.chdir(work);
    process.env.ASTRO_TELEMETRY_DISABLED = '1';
    const { build } = await import('astro');
    await build({
      root: ROOT,
      base: basePath,
      outDir: dist,
      cacheDir: join(work, 'cache'),
      logLevel: 'warn',
      vite: {
        plugins: [
          sitePlugin(
            site,
            angebote.map(({ profil, data }) => ({ profil, ...data }))
          ),
        ],
      },
    });

    const pages = [
      ...PAGES.flatMap(([source, target]) =>
        langs.map(lang => [
          source.replaceAll('{lang}', lang),
          target.replaceAll('{lang}', lang),
        ])
      ),
      ...SINGLE_PAGES,
    ];
    for (const [source, target] of pages) {
      await copyPage(dist, source, outDir, target);
    }
    await copyPrivatePages(dist, outDir, angebote, langs);
    const assets = join(dist, ASSETS);
    if (!existsSync(assets)) {
      throw new BuildError(`Astro hat keine Assets unter ${ASSETS}/ erzeugt`);
    }
    await cp(assets, join(publicDir, ASSETS), { recursive: true });
    await copyBilder(bilder, publicDir);
  } finally {
    await rm(work, { recursive: true, force: true });
  }
}

try {
  await main();
  process.exit(0);
} catch (error) {
  const message =
    error instanceof BuildError
      ? error.message
      : `Astro-Build fehlgeschlagen: ${error?.stack ?? error}`;
  process.stderr.write(`build.mjs: ${message}\n`);
  process.exit(1);
}
