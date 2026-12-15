<?php

namespace App\Services\Quality;

use App\Services\Cleaning\CorrectionApplier;
use App\Services\Cleaning\SubmissionPaths;
use App\Services\Dictionary\Dictionary;
use App\Services\Dictionary\VariableMap as Map;
use App\Services\Import\NormalizedSubmission;
use App\Services\Quality\Expression\ExpressionEvaluator;
use InvalidArgumentException;
use Throwable;

/**
 * Dose du carnet notée par erreur (âge minimal, ordre ou intervalle des doses) : réponse « non reçue, confirmé sur le
 * carnet ». La question « Vaccin … reçu ? » passe à Non et les questions qui ne s'affichent plus dans le formulaire
 * (date connue ?, date, motif de date manquante, source…) sont vidées, d'après leurs conditions d'affichage.
 * Seul motif admis : vérifié sur le carnet.
 */
final class DoseNotReceived
{
    /** Règles où la dose peut être déclarée non reçue (OBS_18 : HepB de naissance tardive, non faite à la naissance). */
    public const RULES = ['VAC_MIN_AGE', 'VAC_DOSE_ORDER', 'VAC_DOSE_INTERVAL', 'OBS_18'];

    /** Libellé du choix « non reçue » propre à une règle (sinon « … n'a pas été reçu (confirmé sur le carnet) »). */
    public const LABELS = [
        'OBS_18' => 'La HepB n\'a pas été administrée à la naissance (confirmé sur le carnet)',
    ];

    /** Seul motif admis. */
    public const REASON = 'carnet';

    /** Réponse « Non » à la question « Vaccin … reçu ? ». */
    public const NO = '0';

    /**
     * Vaccin dont la question est la date (ex. meas2date → RR 2, question « reçu ? » meas2), sinon null.
     *
     * @return array{code: string, label: string, status: string}|null
     */
    public static function dose(string $dateVariable): ?array
    {
        foreach (config('gavi.vaccines') as $code => $vaccine) {
            if (Map::vaccineDate($code) === $dateVariable) {
                return ['code' => $code, 'label' => $vaccine['label'], 'status' => $vaccine['var']];
            }
        }

        return null;
    }

    /**
     * Corrections qui déclarent la dose non reçue pour l'enfant ($path) : la question « reçu ? » à Non, puis les
     * questions qui ne s'affichent plus, vidées (seulement celles qui ont une valeur). Vide si la dose n'est pas
     * notée reçue.
     *
     * @return list<array{variable: string, current: ?string, new_value: ?string}>
     */
    public static function changes(NormalizedSubmission $clean, string $status, ?string $path): array
    {
        $value = fn (string $variable) => self::value($clean, $variable, $path);
        if ((string) $value($status) !== '1') {
            return [];
        }
        $dictionary = Dictionary::current();
        $repeat = $dictionary->variable($status)['repeat_name'] ?? null;
        $changes = [$status => ['variable' => $status, 'current' => CorrectionApplier::normalize($value($status)), 'new_value' => self::NO]];
        $overrides = [$status => self::NO];

        // Questions qui ne s'affichent plus : réévaluées jusqu'à ce que plus rien ne change (date connue → date…). Une
        // question masquée sans réponse est suivie aussi (ses propres dépendantes peuvent en avoir une).
        do {
            $changed = false;
            foreach ($dictionary->variables() as $name => $definition) {
                $name = (string) $name;
                $relevant = trim((string) ($definition['relevant'] ?? ''));
                if (array_key_exists($name, $overrides) || $relevant === '' || ($definition['repeat_name'] ?? null) !== $repeat || ! $dictionary->isInput($definition)
                    || ! self::references($relevant, array_keys($overrides))) {
                    continue;
                }
                $evaluator = new ExpressionEvaluator(fn (string $v) => array_key_exists($v, $overrides) ? $overrides[$v] : $value($v));
                try {
                    if ($evaluator->evaluateBool($relevant)) {
                        continue;
                    }
                } catch (Throwable) {
                    continue;
                }
                if (($current = CorrectionApplier::normalize($value($name))) !== null) {
                    $changes[$name] = ['variable' => $name, 'current' => $current, 'new_value' => null];
                }
                $overrides[$name] = null;
                $changed = true;
            }
        } while ($changed);

        return array_values($changes);
    }

    /** L'expression utilise-t-elle une de ces variables ? */
    private static function references(string $expression, array $variables): bool
    {
        preg_match_all('/\$\{(\w+)\}/', $expression, $m);

        return array_intersect($m[1], $variables) !== [];
    }

    /** Valeur pour le membre, sinon pour ses parents (caregiver, ménage). */
    private static function value(NormalizedSubmission $clean, string $variable, ?string $path): mixed
    {
        while (true) {
            try {
                $value = SubmissionPaths::get($clean, $variable, $path);
            } catch (InvalidArgumentException) {
                $value = null;
            }
            if ($value !== null || $path === null || $path === '') {
                return $value;
            }
            $path = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : null;
        }
    }
}
