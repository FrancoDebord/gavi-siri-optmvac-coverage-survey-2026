<?php

namespace App\Services\Export;

use App\Services\Dictionary\Dictionary;
use App\Services\Import\NormalizedSubmission;
use Carbon\CarbonInterface;

/**
 * Export d'un roster seul, avec les colonnes des requêtes de la base Access de traitement
 * (Processed_Coverage_2026.accdb : qryHH, qryHHRoster, qryHHCG, qryHHCGCH, qryHHSES), dans le même ordre :
 * - identifiants : HHID (KEY ODK Central de la soumission), CGID (KEY du caregiver), CHID (KEY de l'enfant) ;
 * - colonnes de libellés (ZS, Comm, Arron, Vill, SurveyStatus, CGRelHH, CGRelCH) : libellé du choix dans la langue de l'export, en anglais comme dans
 *   l'Access (libellé unique des CSV « from_file » pour la géographie ; « Dagla » pour la zone sanitaire Dassa-Glazoué) ;
 * - géopoint éclaté (current_location-Latitude…), colonnes système de Central (SubmissionDate, instanceID, instanceName) ;
 * - toute autre question à choix : code ODK, suivi d'une colonne de libellés ajoutée (« child_sex », « child_sex_fr ») ;
 * - toute autre colonne : valeur de la variable du même nom (vide si le formulaire ne l'a pas).
 * Données brutes (telles que reçues d'ODK, soumissions exclues comprises) ou nettoyées (corrections validées
 * appliquées, soumissions exclues écartées). CSV UTF-8 avec BOM, séparateur virgule, une ligne d'en-tête.
 */
class RosterExporter
{
    public const BASES = [
        'nettoyee' => 'Données corrigées (base nettoyée)',
        'brute' => 'Données brutes ODK (non corrigées)',
    ];

    /** Colonnes de libellé : nom de la colonne => variable dont elle donne le libellé du choix. */
    private const LABELS = [
        'ZS' => 'l1', 'Comm' => 'l2', 'Arron' => 'l3', 'Vill' => 'village', 'SurveyStatus' => 'household_survey_status',
        'CGRelHH' => 'cg_rel_hh', 'CGRelCH' => 'caregiver_relationship_to_child',
    ];

    /** Valeur de l'option « roster » pour exporter tous les rosters dans un seul ZIP. */
    public const ALL = 'tous';

    /** Langue des colonnes de libellés par défaut, comme dans la base Access. */
    public const LABEL_LANGUAGE = 'en';

    /**
     * Libellés propres à la base Access, absents du formulaire : nom court de la zone sanitaire Dassa-Glazoué
     * (l1.csv n'a qu'un libellé, « Dassa-Glazoué »). Variable => [code => libellé].
     */
    private const ACCESS_LABELS = ['l1' => ['2' => 'Dagla']];

    /** Colonnes système d'ODK Central : nom de la colonne => clé de DatasetExporter::systemValues(). */
    private const SYSTEM = ['SubmissionDate' => 'SubmissionDate', 'instanceID' => 'meta-instanceID', 'instanceName' => 'meta-instanceName'];

    private const GEO_PARTS = ['Latitude' => 0, 'Longitude' => 1, 'Altitude' => 2, 'Accuracy' => 3];

    /** Vaccins du carnet : quatre colonnes chacun (dose, date connue, date, invalide), plus la source pour le paludisme. */
    private const CARD_VACCINES = ['bcg', 'hepb', 'opv0', 'opv1', 'opv2', 'opv3', 'ipv1', 'ipv2', 'Penta1', 'Penta2', 'Penta3',
        'pcv1', 'pcv2', 'pcv3', 'mal1', 'mal2', 'mal3', 'mal4', 'rota1', 'rota2', 'rota3', 'meas1', 'meas2', 'MenA', 'YF'];

    private Dictionary $dictionary;

    private CarbonInterface $date;

    private string $choiceLanguage = self::LABEL_LANGUAGE;

    public function __construct(?Dictionary $dictionary = null)
    {
        $this->dictionary = $dictionary ?? Dictionary::current();
        $this->date = now();
    }

    /** Langue des libellés affichés à côté des codes : « fr » ou « en » (par défaut, comme l'Access). */
    public function withChoiceLabels(string $language): self
    {
        $this->choiceLanguage = $language;

        return $this;
    }

    public function on(CarbonInterface $date): self
    {
        $this->date = $date;

        return $this;
    }

    /**
     * Rosters exportables : nom de la requête Access => libellé, table de l'export (« menages » ou nom du repeat), description.
     *
     * @return array<string, array{label: string, table: string, description: string}>
     */
    public static function rosters(): array
    {
        return [
            'qryHH' => ['label' => 'Liste des ménages', 'table' => 'menages', 'description' => 'Une ligne par soumission (tous statuts d\'enquête)'],
            'qryHHRoster' => ['label' => 'Roster des membres du ménage', 'table' => 'smc_cov_roster_2023', 'description' => 'Une ligne par membre du ménage'],
            'qryHHCG' => ['label' => 'Roster des caregivers', 'table' => 'cg', 'description' => 'Une ligne par caregiver'],
            'qryHHCGCH' => ['label' => 'Roster des enfants', 'table' => 'smc_cov_hh_cg_child_2023', 'description' => 'Une ligne par enfant : vaccins (carnet et rappel), CPS'],
            'qryHHSES' => ['label' => 'Roster SES', 'table' => 'SES', 'description' => 'Une ligne par ménage ayant participé : statut socio-économique'],
        ];
    }

    /** Colonnes d'un roster, dans l'ordre de la requête Access. */
    public static function columns(string $roster): array
    {
        return match ($roster) {
            'qryHH' => ['HHID', 'l1', 'ZS', 'l2', 'Comm', 'l3', 'Arron', 'village', 'Vill', 'visit_num', 'household_survey_status', 'SurveyStatus',
                'today', 'start', 'end', 'SubmissionDate', 'fieldworker', 'household', 'current_location-Latitude', 'current_location-Longitude',
                'current_location-Altitude', 'sp_other_status', 'c_low', 'c_high', 'num_slept_last_night', 'num_bednets', 'hh_caregivers_num',
                'instanceID', 'instanceName'],
            'qryHHRoster' => ['HHID', 'rost_num', 'person_number', 'person_initials', 'age_group', 'person_sex', 'person_slept_last_night',
                'person_caregiver', 'bednet_number'],
            'qryHHCG' => ['HHID', 'CGID', 'familynumber', 'participation_agreed', 'firstname', 'caregiver_sex', 'age_years', 'caregiver_marital_status',
                'cg_rel_hh', 'CGRelHH', 'lived_in_village_6_months', 'date_moved', 'caregiver_num_children', 'vacc_att', 'heard_mvac',
                'where_heard_mvac', 'sp_where_other', 'how_many_doses'],
            'qryHHCGCH' => [
                'HHID', 'CGID', 'CHID', 'include_smc_aged_children', 'child_num', 'caregiver_relationship_to_child', 'CGRelCH',
                'child_sleep_usually', 'child_sleep_last_night', 'child_sex', 'child_dob_documented', 'child_dob', 'child_dob_caregiver_known',
                'child_dob_reported', 'child_years', 'child_months', 'calc_dob_months', 'calc_reported_months', 'child_age_reported',
                'age_months_est', 'age_as_string', 'sleep_under_bn_last_night', 'ch_type_of_net', 'receive_vaccine', 'ever_card', 'see_card',
                'why_no_card', 'specify_why_no_card', 'card_version', 'spec_other_card', 'orignal_card',
                ...collect(self::CARD_VACCINES)->flatMap(fn ($v) => [$v, "{$v}dat_known", "{$v}date", "{$v}Invalid", ...(str_starts_with($v, 'mal') ? ["{$v}_source"] : [])])->all(),
                'version_advice1_en', 'version_advice1_fr', 'version_advice2', 'num_images', 'chb_image1', 'chb_image2', 'chb_image3', 'chb_image4',
                'recall_required', 'campaign_vaccs', 'bcg_rec', 'bcg_scar', 'hepb_rec', 'opv_rec', 'reserved_name_for_field_list_labels_432',
                'opv0_rec', 'opv1_rec', 'opv2_rec', 'opv3_rec', 'opvipv', 'penta_rec', 'reserved_name_for_field_list_labels_440',
                'penta1_rec', 'penta2_rec', 'penta3_rec', 'pcv_rec', 'reserved_name_for_field_list_labels_446', 'pcv1_rec', 'pcv2_rec', 'pcv3_rec',
                'rota_rec', 'rota1_rec', 'rota2_rec', 'rota3_rec', 'rtss_rec', 'reserved_name_for_field_list_labels_458',
                'rtss1_rec', 'rtss2_rec', 'rtss3_rec', 'rtss4_rec', 'meas_rec', 'measmth9', 'measmth15', 'yfever_rec', 'rec_vacc',
                'all_y1_doses', 'why_not_all_y1', 'three_MV_doses', 'why_not_three', 'all_y2_doses', 'why_not_all_y2', 'other_y2_reason',
                'fourth_MV_dose', 'why_no_fourth_dose', 'other_dose4_reason', 'about_the_smc_campaign', 'child_got_smc', 'child_given_smc_card',
                'child_still_have_card', 'child_id', 'card_photograph', 'reverse_side', 'card_image_reverse',
                'treated_1', 'date_avail_1', 'date_1', 'treated_2', 'date_avail_2', 'date_2', 'treated_3', 'date_avail_3', 'date_3',
                'treated_4', 'date_avail_4', 'date_4', 'last_cycle_card', 'last_cycle_ord', 'treated_5', 'date_avail_5', 'date_5',
                'lbl_check_smc_treats', 'lbl_how_many_SMC', 'smc_treatment_number', 'lbl_mother_recall',
                'treated_1_recall', 'treated_2_recall', 'treated_3_recall', 'treated_4_recall', 'treated_5_recall', 'CHW_vacc_check',
            ],
            'qryHHSES' => ['HHID', 'external_assistance', 'assistance_relationship', 'lbl_average_external_income', 'will_share', 'loc_curr_amount',
                'lbl_irs', 'irs_last_year', 'hh_assets', 'own_livestock', 'lbl_livestock_enumeration', 'poultry', 'cattle', 'sheep', 'goats',
                'horses', 'donkeys', 'pigs', 'camels', 'household_goods', 'radiocassettecd', 'iron_bed', 'bicycle', 'horse_or_donkey_cart', 'tv',
                'motorbike', 'mobile_phones', 'smart_phone', 'car', 'lbl_characteristics', 'rented_house', 'house_owned', 'mud_walls',
                'cement_walls', 'mud_and_cement_walls', 'painted_house', 'tin_tile_roof', 'thatched_roof', 'cement_floor', 'mud_floor',
                'piped_water', 'electricity', 'flush_toilet', 'pit_latrine', 'solar_panel', 'lbl_cooking_fuel', 'collect_firewood',
                'buy_firewood', 'gas', 'electricity_fuel', 'crop_residues', 'charcoal', 'kerosene', 'lbl_end_economic_note'],
        };
    }

    /** Colonnes écrites : celles de la requête Access, chaque code sans colonne de libellés étant suivi de la sienne. */
    public function header(string $roster): array
    {
        return collect(self::columns($roster))->flatMap(fn (string $column) => $this->needsLabel($column) ? [$column, "{$column}_{$this->choiceLanguage}"] : [$column])->all();
    }

    /** Question à choix sans colonne de libellés dans la requête Access (l1 a ZS, village a Vill…). */
    private function needsLabel(string $column): bool
    {
        return ! in_array($column, self::LABELS, true) && ! empty($this->dictionary->variable($column)['list_name']);
    }

    /** Nom du fichier : nom de la requête Access, base et date de l'export (qryHHCG_nettoyee_AAAAMMJJ.csv). */
    public function fileName(string $roster, string $base): string
    {
        return "{$roster}_{$base}_".$this->date->format('Ymd').'.csv';
    }

    /**
     * Écrit tous les rosters dans $dir (un CSV chacun).
     *
     * @return array<string, array{rows: int, description: string}>
     */
    public function writeAll(string $dir, string $base): array
    {
        return collect(array_keys(self::rosters()))->reduce(fn (array $files, string $roster) => $files + $this->write($dir, $roster, $base), []);
    }

    /**
     * Écrit le roster dans $dir.
     *
     * @param  string  $base  « brute » ou « nettoyee »
     * @return array<string, array{rows: int, description: string}> fichier (relatif à $dir) => lignes et description
     */
    public function write(string $dir, string $roster, string $base): array
    {
        $info = self::rosters()[$roster];
        $columns = $this->header($roster);
        $file = $this->fileName($roster, $base);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $handle = fopen("{$dir}/{$file}", 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        $this->put($handle, $columns);

        $exporter = new DatasetExporter($this->dictionary);
        $n = 0;
        $exporter->eachRow($base === 'nettoyee', [$info['table']], function (string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root) use ($handle, $columns, $exporter, &$n) {
            $system = $row['path'] === null ? $exporter->systemValues($s, $raw, $root, $row, $keys) : [];
            $this->put($handle, array_map(fn ($column) => $this->value($column, $table, $row, $keys, $root, $system), $columns));
            $n++;
        });
        fclose($handle);

        $label = $base === 'nettoyee' ? 'corrections validées appliquées, soumissions exclues écartées' : 'telles que reçues d\'ODK, soumissions exclues comprises';

        return [$file => ['rows' => $n, 'description' => "{$info['label']} ({$roster}) – {$info['description']} ; données {$label}"]];
    }

    private function value(string $column, string $table, array $row, array $keys, string $root, array $system): ?string
    {
        $data = $row['data'];
        $suffix = "_{$this->choiceLanguage}";
        $coded = str_ends_with($column, $suffix) ? substr($column, 0, -strlen($suffix)) : null;
        if ($coded !== null && $this->needsLabel($coded)) {
            return $this->dictionary->choiceText($coded, DatasetExporter::odkValue($data[$coded] ?? null, null), $this->choiceLanguage);
        }

        return match (true) {
            $column === 'HHID' => $root,
            $column === 'CHID' => $keys[$row['path']] ?? null,
            // Caregiver : sa propre KEY ; enfant : KEY du caregiver parent.
            $column === 'CGID' => $keys[$table === 'cg' ? $row['path'] : (string) $row['parent']] ?? null,
            isset(self::LABELS[$column]) => $this->label(self::LABELS[$column], $data[self::LABELS[$column]] ?? null),
            isset(self::SYSTEM[$column]) => DatasetExporter::odkValue($system[self::SYSTEM[$column]] ?? null, null),
            (bool) preg_match('/^(.+)-(Latitude|Longitude|Altitude|Accuracy)$/', $column, $m) => DatasetExporter::odkValue($data[$m[1]] ?? null, self::GEO_PARTS[$m[2]]),
            default => DatasetExporter::odkValue($data[$column] ?? null, null),
        };
    }

    /** Libellé du choix d'une variable, dans la langue de l'export (vide si la valeur est vide ou hors liste). */
    private function label(string $variable, mixed $value): ?string
    {
        $list = $this->dictionary->variable($variable)['list_name'] ?? null;
        if ($list === null || $value === null || $value === '') {
            return null;
        }

        $language = $this->choiceLanguage;

        return ($language === self::LABEL_LANGUAGE ? self::ACCESS_LABELS[$variable][(string) $value] ?? null : null)
            ?? $this->dictionary->choiceLabelIn($list, (string) $value, $language);
    }

    private function put($handle, array $row): void
    {
        fputcsv($handle, array_map(fn ($v) => $v === null ? '' : (string) $v, $row), ',', '"', '');
    }
}
