<?php

namespace App\Support;

/**
 * Version de l'application déployée : numéro de version (fichier VERSION, ex. 2026.12.21-142 : date de construction
 * et numéro d'exécution du CI) et commit (fichier REVISION). Les deux fichiers sont écrits par le CI dans l'archive
 * de la release. En local (pas d'archive) : « dev » et le commit courant du dépôt git, s'il est lisible.
 */
class AppVersion
{
    private static ?array $cache = null;

    /** Numéro de version (ex. 2026.12.21-142), « dev » hors release. */
    public static function number(): string
    {
        return self::read()['number'];
    }

    /** Commit complet, ou null s'il est inconnu. */
    public static function revision(): ?string
    {
        return self::read()['revision'];
    }

    /** Commit abrégé (7 caractères), ou null. */
    public static function shortRevision(): ?string
    {
        $revision = self::revision();

        return $revision !== null ? substr($revision, 0, 7) : null;
    }

    /** Libellé affiché : « v2026.12.21-142 · 1c55554 ». */
    public static function label(): string
    {
        $number = self::number();
        $label = $number === 'dev' ? 'dev' : 'v'.$number;

        return self::shortRevision() !== null ? $label.' · '.self::shortRevision() : $label;
    }

    /** @return array{version: string, revision: ?string, label: string} */
    public static function toArray(): array
    {
        return ['version' => self::number(), 'revision' => self::revision(), 'label' => self::label()];
    }

    /** Relit les fichiers (tests). */
    public static function flush(): void
    {
        self::$cache = null;
    }

    /** @return array{number: string, revision: ?string} */
    private static function read(): array
    {
        return self::$cache ??= [
            'number' => self::file('VERSION') ?? 'dev',
            'revision' => self::file('REVISION') ?? self::gitHead(),
        ];
    }

    private static function file(string $name): ?string
    {
        $path = base_path($name);
        $value = is_file($path) ? trim((string) file_get_contents($path)) : '';

        return $value !== '' ? $value : null;
    }

    /** Commit courant du dépôt local (.git/HEAD), sans lancer git. */
    private static function gitHead(): ?string
    {
        $head = base_path('.git/HEAD');
        if (! is_file($head)) {
            return null;
        }
        $content = trim((string) file_get_contents($head));
        if (str_starts_with($content, 'ref: ')) {
            $ref = base_path('.git/'.substr($content, 5));
            $content = is_file($ref) ? trim((string) file_get_contents($ref)) : self::packedRef(substr($content, 5));
        }

        return preg_match('/^[0-9a-f]{40}$/', (string) $content) ? $content : null;
    }

    private static function packedRef(string $ref): ?string
    {
        $packed = base_path('.git/packed-refs');
        if (! is_file($packed)) {
            return null;
        }
        foreach (file($packed, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_ends_with($line, ' '.$ref)) {
                return strtok($line, ' ') ?: null;
            }
        }

        return null;
    }
}
