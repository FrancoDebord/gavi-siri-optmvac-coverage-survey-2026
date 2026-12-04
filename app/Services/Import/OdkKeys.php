<?php

namespace App\Services\Import;

/**
 * Identifiants ODK Central d'une soumission et de ses rosters, au format des exports CSV de Central :
 *
 * - ménage    : KEY = identifiant logique de la soumission (__id), stable même après une modification sur Central
 *               (contrairement à meta/instanceID et à l'instanceName) ;
 * - caregiver : KEY = « {KEY ménage}/section2/cg[1] », PARENT_KEY = KEY du ménage ;
 * - enfant    : KEY = « {KEY caregiver}/cg_consent/smc_cov_hh_cg_child_2023[1] », PARENT_KEY = KEY du caregiver.
 *
 * Tout est calculé depuis la soumission brute (households.raw_data) : JSON OData (synchro API) ou ligne d'export
 * tabulaire (import de fichiers, où KEY / PARENT_KEY sont déjà présents).
 */
final class OdkKeys
{
    /** KEY du ménage. */
    public static function root(array $raw, string $fallback): string
    {
        $key = $raw['__id'] ?? $raw['row']['KEY'] ?? null;

        return is_scalar($key) && (string) $key !== '' ? (string) $key : $fallback;
    }

    /** meta/instanceID de la version courante : change à chaque modification sur Central. */
    public static function instanceId(array $raw): ?string
    {
        $id = $raw['meta']['instanceID'] ?? $raw['row']['meta-instanceID'] ?? $raw['meta/instanceID'] ?? null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /**
     * Instances de repeat, indexées par l'identifiant gardé dans repeat_key (__id OData, ou KEY pour un import de fichier).
     *
     * @return array<string, array{key: string, parent_key: string}>
     */
    public static function index(array $raw, string $root): array
    {
        $index = [];
        if (isset($raw['row']) && is_array($raw['row'])) {
            self::walkTabular($raw['repeats'] ?? [], $root, $index);
        } else {
            self::walkOdata($raw, $root, $root, $index);
        }

        return $index;
    }

    /** JSON OData : les objets sont des groupes (ils allongent le chemin), les listes d'objets des repeats. */
    private static function walkOdata(array $node, string $prefix, string $parent, array &$index): void
    {
        foreach ($node as $name => $value) {
            $name = (string) $name;
            if (! is_array($value) || $value === [] || str_starts_with($name, '__') || str_contains($name, '@odata')) {
                continue;
            }
            if (array_is_list($value)) {
                if (! is_array($value[0])) {
                    continue; // select_multiple ou coordonnées
                }
                foreach ($value as $i => $item) {
                    $key = $prefix.'/'.$name.'['.($i + 1).']';
                    if (isset($item['__id']) && is_scalar($item['__id'])) {
                        $index[(string) $item['__id']] = ['key' => $key, 'parent_key' => $parent];
                    }
                    self::walkOdata($item, $key, $key, $index);
                }

                continue;
            }
            if (isset($value['type'], $value['coordinates'])) {
                continue; // géopoint GeoJSON
            }
            self::walkOdata($value, $prefix.'/'.$name, $parent, $index);
        }
    }

    /** Export tabulaire : chaque instance porte déjà son KEY, son parent est l'instance qui la contient. */
    private static function walkTabular(array $repeats, string $parent, array &$index): void
    {
        foreach ($repeats as $instances) {
            foreach (is_array($instances) ? $instances : [] as $instance) {
                $key = $instance['key'] ?? null;
                if (! is_scalar($key) || (string) $key === '') {
                    continue;
                }
                $index[(string) $key] = ['key' => (string) $key, 'parent_key' => $parent];
                self::walkTabular($instance['repeats'] ?? [], (string) $key, $index);
            }
        }
    }
}
