<?php

namespace App\Services\Dictionary;

/**
 * Choix du pays de l'enquête (gavi.country, « bj ») : le formulaire est commun au Bénin et à la Guinée. Écarte les
 * choix dont la colonne « country » désigne un autre pays, puis, de proche en proche, ce qui en dépend (communes,
 * arrondissements, villages et agents des zones écartées). Un choix sans pays ni parent est gardé.
 */
class CountryChoices
{
    /** Liste => [colonne du parent, liste du parent], du haut vers le bas. */
    private const PARENTS = [
        'l2.csv' => ['l1', 'l1.csv'],
        'l3.csv' => ['l2', 'l2.csv'],
        'l4.csv' => ['l3', 'l3.csv'],
        'village.csv' => ['parent', 'l3.csv'],
        'l1_fieldworkers.csv' => ['L1', 'l1.csv'],
    ];

    /**
     * @template T of array{list_name: string, name: string, extra?: ?array}
     *
     * @param  list<T>  $choices
     * @param  list<string>  $usedLists  listes utilisées par une question : jamais vidées par la colonne « country »
     *                                   (pays désigné autrement que par gavi.country)
     * @return list<T>
     */
    public static function filter(array $choices, ?string $country, array $usedLists = []): array
    {
        if (! $country) {
            return $choices;
        }
        $lists = [];
        foreach ($choices as $i => $choice) {
            $lists[$choice['list_name']][$i] = $choice;
        }

        foreach ($lists as $list => $rows) {
            $kept = array_filter($rows, function (array $c) use ($list, $country) {
                $of = $list === 'countries.csv' ? $c['name'] : trim((string) ($c['extra']['country'] ?? ''));

                return $of === '' || strcasecmp((string) $of, $country) === 0;
            });
            $lists[$list] = $kept || ! in_array($list, $usedLists, true) ? $kept : $rows;
        }

        foreach (self::PARENTS as $list => [$column, $parentList]) {
            if (empty($lists[$list]) || empty($lists[$parentList])) {
                continue;
            }
            $parents = array_map(strval(...), array_column($lists[$parentList], 'name'));
            $lists[$list] = array_filter($lists[$list], function (array $c) use ($column, $parents) {
                $parent = trim((string) ($c['extra'][$column] ?? ''));

                return $parent === '' || in_array($parent, $parents, true);
            });
        }

        $kept = array_replace(...array_values($lists) ?: [[]]);
        ksort($kept);

        return array_values($kept);
    }
}
