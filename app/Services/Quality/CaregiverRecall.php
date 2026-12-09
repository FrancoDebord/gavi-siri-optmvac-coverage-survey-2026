<?php

namespace App\Services\Quality;

use App\Models\DataQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * Rappel du caregiver (déclarations de la mère ou du gardien : vaccins reçus, traitements CPS) : jamais
 * corrigé dans les queries. Ce qu'elle déclare est conservé tel quel : les queries qui portent sur une question du
 * rappel sont clôturées ensemble (RecallConfirmation, valeur conservée) ; dans une query qui met plusieurs questions
 * en cause, les questions du rappel ne sont jamais proposées à la correction.
 */
final class CaregiverRecall
{
    /** Questions du rappel du formulaire (section « rappel » des vaccins et rappel des traitements CPS). */
    public const VARIABLES = [
        'rec_ever_vacc', 'bcg_rec', 'hepb_rec',
        'opv_rec', 'opv0_rec', 'opv1_rec', 'opv2_rec', 'opv3_rec', 'opvipv',
        'penta_rec', 'penta1_rec', 'penta2_rec', 'penta3_rec',
        'pcv_rec', 'pcv1_rec', 'pcv2_rec', 'pcv3_rec',
        'rota_rec', 'rota1_rec', 'rota2_rec', 'rota3_rec',
        'rtss_rec', 'rtss1_rec', 'rtss2_rec', 'rtss3_rec', 'rtss4_rec',
        'meas_rec', 'measmth9', 'measmth15', 'yfever_rec', 'rec_vacc',
        'smc_treatment_number', 'treated_1_recall', 'treated_2_recall', 'treated_3_recall', 'treated_4_recall', 'treated_5_recall',
    ];

    /**
     * Règles qui opposent le rappel à l'âge ou à la carte, portées par une autre question (âge, revue « 3 doses de
     * VAP ») : clôturées avec les queries du rappel (MAJ_32 « dose impossible pour l'âge », MAJ_34 « 3 doses de VAP »).
     */
    public const RULES = ['MAJ_32', 'MAJ_34'];

    /** Commentaire de la confirmation (historique de la query). */
    public const CONFIRMED = 'Valeur confirmée : déclaration du caregiver (rappel) conservée telle quelle. Les réponses du rappel ne sont pas corrigées.';

    public static function is(?string $variable): bool
    {
        return $variable !== null && in_array($variable, self::VARIABLES, true);
    }

    /**
     * Queries non résolues qui portent sur le rappel : question du rappel, ou règle opposant le rappel à l'âge ou à la carte.
     *
     * @return Builder<DataQuery>
     */
    public static function openQueries(): Builder
    {
        return DataQuery::whereNotIn('status', [DataQuery::STATUS_VALIDATED, DataQuery::STATUS_UNRESOLVABLE])
            ->where(fn (Builder $q) => $q->whereIn('variable', self::VARIABLES)->orWhereIn('rule_code', self::RULES));
    }
}
