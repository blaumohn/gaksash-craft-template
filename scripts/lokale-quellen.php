<?php

/**
 * Schreibt composer.lokal.json: composer.json plus path-Repositories für
 * die Pakete gaksash-cli und gaksash-runtime aus lokalen Ordnern.
 *
 * Nötig, solange beide Pakete nicht auf GitHub liegen. Aufruf:
 *
 *   GAKSASH_CLI_PATH=<Ordner> GAKSASH_RUNTIME_PATH=<Ordner> \
 *     php scripts/lokale-quellen.php
 *
 * Danach: COMPOSER=composer.lokal.json composer install
 *
 * Exit 0 bei Erfolg, Exit 1 bei fehlender oder ungültiger Angabe;
 * dann entsteht keine composer.lokal.json.
 */

const QUELLEN = [
    'GAKSASH_CLI_PATH' => 'blaumohn/gaksash-cli',
    'GAKSASH_RUNTIME_PATH' => 'blaumohn/gaksash-runtime',
];

/**
 * Fehlermeldung auf STDERR, Rückgabe 1.
 */
function fehler(string $text): int
{
    fwrite(STDERR, $text . "\n");
    return 1;
}

/**
 * Liest die Ordner aus der Umgebung; null mit Meldung bei Fehlern.
 *
 * @return array<string,string>|string Paket => Ordner, sonst Fehlertext
 */
function ordner_lesen(): array|string
{
    $ordner = [];
    foreach (QUELLEN as $variable => $paket) {
        $wert = getenv($variable);
        if ($wert === false || $wert === '') {
            return $variable . ' fehlt: Ordner von ' . $paket . ' angeben.';
        }
        $real = realpath($wert);
        if ($real === false || !is_file($real . '/composer.json')) {
            return $variable . ' zeigt auf keinen Paketordner mit composer.json: '
                . $wert;
        }
        $ordner[$paket] = $real;
    }
    return $ordner;
}

function main(): int
{
    $ordner = ordner_lesen();
    if (is_string($ordner)) {
        return fehler($ordner);
    }

    $wurzel = dirname(__DIR__);
    $quelle = file_get_contents($wurzel . '/composer.json');
    $config = $quelle === false ? null : json_decode($quelle, true);
    if (!is_array($config)) {
        return fehler('composer.json nicht lesbar oder kein gültiges JSON.');
    }

    // Die vcs-Einträge der lokal gelieferten Pakete entfallen: ihre
    // GitHub-Adressen gibt es noch nicht, Composer würde sie sonst abfragen.
    $vcs = array_values(array_filter(
        $config['repositories'] ?? [],
        static fn (array $repo): bool => !in_array(
            basename((string) ($repo['url'] ?? '')),
            array_map('basename', array_keys($ordner)),
            true
        ) || ($repo['type'] ?? '') !== 'vcs'
    ));

    $lokal = [];
    foreach ($ordner as $paket => $pfad) {
        $lokal[] = [
            'type' => 'path',
            'url' => $pfad,
            'options' => ['symlink' => false],
        ];
        foreach (['require', 'require-dev'] as $abschnitt) {
            if (isset($config[$abschnitt][$paket])) {
                $config[$abschnitt][$paket] = '*@dev';
            }
        }
    }
    $config['repositories'] = array_merge($lokal, $vcs);

    $json = json_encode(
        $config,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if ($json === false
        || file_put_contents($wurzel . '/composer.lokal.json', $json . "\n") === false
    ) {
        return fehler('composer.lokal.json konnte nicht geschrieben werden.');
    }
    echo "composer.lokal.json geschrieben.\n";
    return 0;
}

exit(main());
