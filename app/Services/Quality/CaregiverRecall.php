<?php

namespace App\Services\Quality;

use App\Models\DataQuery;
use App\Services\Import\NormalizedSubmission;

/**
 * Rappel du caregiver (déclarations de la mère ou du gardien : vaccins reçus, campagnes, traitements CPS) : jamais
 * corrigé dans les queries. Ce qu'elle déclare est conservé tel quel. Une query qui ne peut se résoudre qu'en
 * corrigeant le rappel est confirmée (valeur conservée) ; dans une query qui met plusieurs questions en cause, les
 * questions du rappel ne sont jamais proposées à la correction.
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
        'meas_rec', 'measmth9', 'measmth15', 'yfever_rec', 'rec_vacc', 'campaign_vaccs',
        'smc_treatment_number', 'treated_1_recall', 'treated_2_recall', 'treated_3_recall', 'treated_4_recall', 'treated_5_recall',
    ];

    /** Commentaire de la confirmation (historique de la query). */
    public const CONFIRMED = 'Valeur confirmée : déclaration du caregiver (rappel) conservée telle quelle. Les réponses du rappel ne sont pas corrigées.';

    public static function is(?string $variable): bool
    {
        return $variable !== null && in_array($variable, self::VARIABLES, true);
    }

    /**
     * Query qui ne peut se résoudre qu'en corrigeant le rappel : sa question est une réponse du rappel et aucune autre
     * question corrigeable n'est en cause.
     */
    public static function onlyRecall(DataQuery $query, NormalizedSubmission $clean): bool
    {
        return self::is($query->variable) && RelatedFields::for($query, $clean) === [];
    }
}
