<?php

/**
 * Einstieg der Handwerk-Vorlage für ihr PHP zur Laufzeit: registriert den
 * Namensraum Vorlage\Handwerk\ für den PHP-Baum unter php/. Die Laufzeit
 * bindet diese Datei ein, wenn site.yaml in modules eine Klasse der
 * Vorlage nennt.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Vorlage\\Handwerk\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $path = __DIR__ . '/php/' . $relative . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
