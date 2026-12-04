<?php

namespace App\Services\Import;

use App\Models\Household;
use App\Services\Dictionary\VariableMap as Map;
use Illuminate\Database\Eloquent\Model;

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

    /**
     * KEY / PARENT_KEY de l'élément visé par une query ou une correction : le ménage (chemin vide) ou le membre désigné
     * par son chemin (« cg[1]/smc_cov_hh_cg_child_2023[2] », « smc_cov_roster_2023[3] »). Caregivers et enfants sont
     * lus dans leurs tables (déjà chargées), les autres repeats dans raw_data. Le ménage n'a pas de PARENT_KEY.
     *
     * @param  array<string, array<string, array{key: string, parent_key: string}>>  $cache  index des chemins par ménage
     * @return array{odk_key: ?string, odk_parent_key: ?string}
     */
    public static function forMember(Household $household, ?string $path, array &$cache = []): array
    {
        $root = $household->odk_key ?: self::root($household->raw_data ?? [], (string) $household->submission_uuid);
        $path = trim((string) $path, '/');
        if ($path === '') {
            return ['odk_key' => $root, 'odk_parent_key' => null];
        }

        $member = self::tableMember($household, $path);
        if ($member?->odk_key) {
            return ['odk_key' => $member->odk_key, 'odk_parent_key' => $member->odk_parent_key];
        }

        $index = $cache[$household->id] ??= self::pathIndex($household->raw_data ?? [], $root);
        $keys = $index[$path] ?? null;

        return ['odk_key' => $keys['key'] ?? null, 'odk_parent_key' => $keys['parent_key'] ?? null];
    }

    /** Caregiver (« cg[i] ») ou enfant (« cg[i]/enfant[j] », « enfant[j] ») désigné par le chemin, sinon null. */
    private static function tableMember(Household $household, string $path): ?Model
    {
        $cgRepeat = Map::var('repeat_caregivers');
        $childRepeat = Map::var('repeat_enfants');
        $segments = array_map(fn ($s) => preg_match('/^(.+)\[(\d+)\]$/', $s, $m) ? [$m[1], (int) $m[2]] : [$s, 0], explode('/', $path));

        if ($segments[0][0] === $cgRepeat && $cgRepeat) {
            $caregiver = $household->caregivers->firstWhere('position', $segments[0][1]);
            if (! $caregiver || count($segments) === 1) {
                return $caregiver;
            }
            if (count($segments) === 2 && $segments[1][0] === $childRepeat) {
                return $household->children->where('caregiver_id', $caregiver->id)->firstWhere('position', $segments[1][1]);
            }

            return null;
        }
        if (count($segments) === 1 && $segments[0][0] === $childRepeat && $childRepeat) {
            return $household->children->whereNull('caregiver_id')->firstWhere('position', $segments[0][1]);
        }

        return null;
    }

    /**
     * Index des repeats par chemin court (noms de repeat et positions, sans les groupes) :
     * « uuid:x/section2/cg[1]/cg_consent/enfant[2] » → « cg[1]/enfant[2] ».
     *
     * @return array<string, array{key: string, parent_key: string}>
     */
    public static function pathIndex(array $raw, string $root): array
    {
        $byPath = [];
        foreach (self::index($raw, $root) as $keys) {
            $relative = str_starts_with($keys['key'], $root.'/') ? substr($keys['key'], strlen($root) + 1) : $keys['key'];
            $short = implode('/', array_filter(explode('/', $relative), fn ($s) => preg_match('/\[\d+\]$/', $s)));
            $byPath[$short] = $keys;
        }

        return $byPath;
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
