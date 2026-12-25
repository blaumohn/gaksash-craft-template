<?php

namespace Vorlage\Handwerk\Runtime;

use Gaksash\Runtime\Runtime\RuntimeAtomicWriter;

/**
 * Markierung „Angebot angenommen“: je Angebot eine Datei
 * var/state/angebote/<profil>.angenommen unter der App-Wurzel, mit dem
 * Zeitpunkt der Annahme als Inhalt. Einziger Zustand des Moduls.
 */
final class AngebotMarkierung
{
    public const DIR = 'var/state/angebote';
    private const SUFFIX = '.angenommen';

    public function __construct(private readonly string $appRoot)
    {
    }

    public function exists(string $profile): bool
    {
        return is_file($this->path($profile));
    }

    public function write(string $profile, string $zeitpunkt): void
    {
        (new RuntimeAtomicWriter())->writeText(
            $this->path($profile),
            $zeitpunkt . "\n"
        );
    }

    /** @return list<string> Profile mit Markierung, sortiert */
    public function profiles(): array
    {
        $profiles = [];
        $files = glob($this->appRoot . '/' . self::DIR . '/*' . self::SUFFIX);
        foreach ($files === false ? [] : $files as $file) {
            $profiles[] = basename($file, self::SUFFIX);
        }
        sort($profiles, SORT_STRING);
        return $profiles;
    }

    private function path(string $profile): string
    {
        return $this->appRoot . '/' . self::DIR . '/' . $profile
            . self::SUFFIX;
    }
}
