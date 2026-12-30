<?php

namespace App\Services\Export;

use App\Models\DataCorrection;
use App\Models\DataQuery;
use App\Models\Household;
use App\Models\QualityRule;
use App\Models\QueryEvent;
use App\Services\Cleaning\CorrectionApplier;
use App\Services\Cleaning\SourceSnapshot;
use App\Services\Dictionary\Dictionary;
use App\Services\Import\NormalizedSubmission;
use App\Services\Import\OdkKeys;
use Carbon\CarbonInterface;

/**
 * Écrit les jeux de données en CSV :
 * - base brute : chaque soumission telle que reçue d'ODK (y compris les soumissions exclues) ;
 * - base nettoyée : source + corrections validées, soumissions exclues écartées ;
 * toutes deux au format de l'export CSV d'ODK Central, plus une colonne de libellés par question à choix (une table pour les ménages, une par repeat, liées par
 * KEY / PARENT_KEY ; toutes les variables du dictionnaire ; UTF-8 sans BOM) ;
 * - registre des corrections, queries et leur historique, observations de supervision, dictionnaire
 *   (UTF-8 avec BOM, séparateur virgule, une ligne d'en-tête).
 */
class DatasetExporter
{
    private Dictionary $dictionary;

    /** Date de l'export, reprise dans le nom des fichiers (aujourd'hui par défaut). */
    private CarbonInterface $date;

    /** Noms de colonnes précédés du chemin des groupes (option d'ODK Central) ; par défaut, nom de la variable seul. */
    private bool $groupPaths = false;

    private ?string $choiceLanguage = null;

    public function __construct(?Dictionary $dictionary = null)
    {
        $this->dictionary = $dictionary ?? Dictionary::current();
        $this->date = now();
    }

    /** Conserver le chemin des groupes dans les noms de colonnes (« section2-cg-cg_consent-firstname »). */
    public function withGroupPaths(bool $groupPaths = true): self
    {
        $this->groupPaths = $groupPaths;

        return $this;
    }

    /**
     * Ajoute à côté de chaque colonne de codes ODK une colonne de libellés, en français (« fr ») ou en anglais (« en ») :
     * « child_sex » (code) puis « child_sex_fr » (libellé). Sans langue : colonnes d'ODK Central seules.
     */
    public function withChoiceLabels(?string $language): self
    {
        $this->choiceLanguage = $language;

        return $this;
    }

    /** Date de l'export utilisée dans le nom des fichiers. */
    public function on(CarbonInterface $date): self
    {
        $this->date = $date;

        return $this;
    }

    /** Colonnes de la table principale d'un export CSV d'ODK Central, avant et après les variables du formulaire. */
    public const ODK_HEAD = ['SubmissionDate'];

    public const ODK_TAIL = ['KEY', 'SubmitterID', 'SubmitterName', 'AttachmentsPresent', 'AttachmentsExpected', 'Status', 'ReviewState', 'DeviceID', 'Edits', 'FormVersion'];

    /** Colonnes ajoutées par ODK Central à la fin de chaque table de repeat. */
    public const ODK_REPEAT_TAIL = ['PARENT_KEY', 'KEY'];

    /** Colonnes d'un géopoint, éclaté par ODK Central (« current_location-Latitude »…). */
    private const GEO_PARTS = ['Latitude', 'Longitude', 'Altitude', 'Accuracy'];

    /**
     * Base brute ou nettoyée, au format de l'export CSV d'ODK Central (noms de groupes retirés, sauf withGroupPaths() ;
     * choix multiples non éclatés) : une table pour les ménages et une par repeat, chacune avec toutes les variables du
     * dictionnaire de son niveau, dans l'ordre du formulaire, et les colonnes système de Central (SubmissionDate, meta-*,
     * KEY, PARENT_KEY…). La base nettoyée a exactement la même structure, corrections validées appliquées et
     * soumissions exclues écartées ; les informations propres à la plateforme sont dans le registre des corrections.
     *
     * @return array<string, array{rows: int, description: string}> fichier (relatif à $dir) => lignes et description
     */
    public function writeBase(string $dir, string $kind): array
    {
        $clean = $kind === 'nettoyee';
        $layout = $this->exportLayout();

        $handles = [];
        $counts = [];
        foreach ($layout as $table => $columns) {
            $handles[$table] = $this->openOdk("{$dir}/".$this->fileName($table, $kind), array_column($columns, 'label'));
            $counts[$table] = 0;
        }

        // Repeats absents du dictionnaire écartés.
        $this->eachRow($clean, array_keys($layout), function (string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root) use (&$counts, $handles, $layout) {
            $system = $this->systemValues($s, $raw, $root, $row, $keys);
            $this->putOdk($handles[$table], array_map(fn ($column) => $column['system']
                ? ($system[$column['header']] ?? null)
                : (empty($column['choice'])
                    ? self::odkValue($row['data'][$column['variable']] ?? null, $column['part'])
                    : $this->choiceText($column['variable'], $row['data'][$column['variable']] ?? null)), $layout[$table]));
            $counts[$table]++;
        });
        foreach ($handles as $handle) {
            fclose($handle);
        }

        $label = $clean ? 'base nettoyée (corrections validées appliquées)' : 'base brute (telle que reçue d\'ODK)';

        return collect($counts)->mapWithKeys(fn ($n, $table) => [$this->fileName($table, $kind) => [
            'rows' => $n,
            'description' => $table === 'menages' ? "Ménages – {$label} : une ligne par soumission, format CSV d'ODK Central" : "Repeat « {$table} » – {$label} : une ligne par membre, format CSV d'ODK Central",
        ]])->all();
    }

    /**
     * Parcourt chaque ligne de chaque table, soumission par soumission (ordre d'arrivée) : données brutes telles que
     * reçues d'ODK, soumissions exclues comprises, ou, avec $clean, corrections validées appliquées et soumissions
     * exclues écartées. $keys donne la KEY ODK Central de chaque chemin de repeat déjà parcouru ('' => KEY de la
     * soumission) : les membres d'un repeat parent sont toujours parcourus avant ceux de ses repeats enfants.
     *
     * @param  list<string>|null  $tables  tables à parcourir (toutes si null)
     * @param  callable(string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root): void  $emit
     * @param  bool  $withExcluded  base nettoyée : garder aussi les soumissions exclues (repérables par DataCorrection::EXCLUSION dans $s->data)
     * @param  list<int>|null  $householdIds  seulement ces ménages (tous si null)
     */
    public function eachRow(bool $clean, ?array $tables, callable $emit, bool $withExcluded = false, ?array $householdIds = null): void
    {
        $applier = new CorrectionApplier;
        ($clean && ! $withExcluded ? Household::query() : Household::withoutGlobalScope('included'))
            ->when($householdIds !== null, fn ($q) => $q->whereIn('id', $householdIds ?: [0]))
            ->orderBy('id')
            ->chunk(200, function ($chunk) use ($clean, $applier, $tables, $emit) {
                foreach ($chunk as $household) {
                    $source = SourceSnapshot::of($household);
                    $s = $clean ? $applier->apply($source)[0] : $source;
                    $raw = $household->raw_data ?? [];
                    $root = $household->odk_key ?: OdkKeys::root($raw, $s->uuid);
                    $paths = null;
                    $keys = ['' => $root];
                    foreach ($this->flatten($s) as $table => $rows) {
                        $wanted = $tables === null || in_array($table, $tables, true);
                        foreach ($rows as $row) {
                            if ($row['path'] !== null) {
                                $paths ??= OdkKeys::pathIndex($raw, $root);
                                $keys[$row['path']] = $paths[$row['path']]['key'] ?? $this->repeatKey($keys[(string) $row['parent']] ?? $root, $row['path'], $row['parent']);
                            }
                            if ($wanted) {
                                $emit($table, $row, $keys, $s, $raw, $root);
                            }
                        }
                    }
                }
            });
    }

    /**
     * Colonnes de chaque table, comme ODK Central les écrit : nom de la variable (« firstname », « instanceID ») ou,
     * avec withGroupPaths(), chemin des groupes et repeats séparés par « - » (« section2-cg-cg_consent-firstname »,
     * « meta-instanceID ») ; géopoint en quatre colonnes, notes comprises (Central les exporte, vides).
     * « header » est le nom avec groupes (clé interne), « label » le nom écrit dans le fichier.
     *
     * @return array<string, list<array{header: string, label: string, variable: ?string, part: ?int, system: bool}>>
     */
    public function odkLayout(): array
    {
        $system = fn (array $headers) => array_map(fn ($h) => ['header' => $h, 'variable' => null, 'part' => null, 'system' => true], $headers);
        $fields = ['menages' => []];
        foreach ($this->dictionary->repeatNames() as $repeat) {
            $fields[$repeat] = [];
        }
        $audit = [];
        foreach ($this->dictionary->variables() as $name => $variable) {
            if (in_array($variable['base_type'], ['begin group', 'end group', 'begin repeat', 'end repeat'], true)) {
                continue;
            }
            if ($variable['base_type'] === 'audit') {
                $audit = [['header' => 'meta-audit', 'variable' => $name, 'part' => null, 'system' => false]]; // pyxform la place dans meta

                continue;
            }
            $header = ($variable['group_path'] ? str_replace('/', '-', $variable['group_path']).'-' : '').$name;
            $table = $variable['repeat_name'] ?: 'menages';
            if ($variable['base_type'] === 'geopoint') {
                foreach (self::GEO_PARTS as $i => $part) {
                    $fields[$table][] = ['header' => "{$header}-{$part}", 'variable' => $name, 'part' => $i, 'system' => false];
                }

                continue;
            }
            $fields[$table][] = ['header' => $header, 'variable' => $name, 'part' => null, 'system' => false];
        }

        $meta = ['meta-instanceID'];
        if (! empty($this->dictionary->formVersion?->settings['instance_name'])) {
            $meta[] = 'meta-instanceName';
        }
        $layout = [];
        foreach ($fields as $table => $columns) {
            $layout[$table] = array_map(fn ($column) => $column + ['label' => $this->groupPaths ? $column['header']
                : ($column['system'] && ! str_starts_with($column['header'], 'meta-') ? $column['header'] : $this->withoutGroups($column))],
                $table === 'menages'
                    ? [...$system(self::ODK_HEAD), ...$columns, ...$audit, ...$system($meta), ...$system(self::ODK_TAIL)]
                    : [...$columns, ...$system(self::ODK_REPEAT_TAIL)]);
        }

        return $layout;
    }

    /** Nom d'une colonne sans les groupes : nom de la variable (« instanceID » pour « meta-instanceID »), suffixe du géopoint gardé. */
    private function withoutGroups(array $column): string
    {
        if ($column['variable'] === null || $column['header'] === 'meta-audit') {
            return substr($column['header'], strrpos($column['header'], '-') + 1);
        }

        return $column['variable'].($column['part'] !== null ? '-'.self::GEO_PARTS[$column['part']] : '');
    }

    /** Valeurs des colonnes système de Central pour une ligne (soumission ou membre de repeat). */
    public function systemValues(NormalizedSubmission $s, array $raw, string $root, array $row, array $keys): array
    {
        if ($row['path'] !== null) {
            return ['KEY' => $keys[$row['path']], 'PARENT_KEY' => $keys[(string) $row['parent']] ?? $root];
        }
        $odata = is_array($raw['__system'] ?? null) ? $raw['__system'] : [];
        $tabular = is_array($raw['row'] ?? null) ? $raw['row'] : [];
        $pick = fn (string $odataKey, string $column) => $odata[$odataKey] ?? $tabular[$column] ?? null;

        return [
            // Valeur de Central telle que reçue (UTC, millisecondes) ; date normalisée de la plateforme à défaut.
            'SubmissionDate' => $pick('submissionDate', 'SubmissionDate') ?? $s->submittedAt,
            'meta-instanceID' => OdkKeys::instanceId($raw) ?? $row['data']['instanceID'] ?? $s->uuid,
            'meta-instanceName' => $raw['meta']['instanceName'] ?? $tabular['meta-instanceName'] ?? $row['data']['instanceName'] ?? null,
            'KEY' => $root,
            'SubmitterID' => $pick('submitterId', 'SubmitterID'),
            'SubmitterName' => $pick('submitterName', 'SubmitterName') ?? $s->submitter,
            'AttachmentsPresent' => $pick('attachmentsPresent', 'AttachmentsPresent'),
            'AttachmentsExpected' => $pick('attachmentsExpected', 'AttachmentsExpected'),
            'Status' => $pick('status', 'Status'),
            'ReviewState' => $s->reviewState ?? $pick('reviewState', 'ReviewState'),
            'DeviceID' => $pick('deviceId', 'DeviceID'),
            'Edits' => $pick('edits', 'Edits'),
            'FormVersion' => $s->formVersion ?? $pick('formVersion', 'FormVersion'),
        ];
    }

    /**
     * KEY d'un membre de repeat absent de la soumission brute (repli) : KEY du parent, groupes intermédiaires, repeat
     * et rang, comme Central (« uuid:x/section2/cg[1] », « …/cg[1]/cg_consent/smc_cov_hh_cg_child_2023[2] »).
     */
    private function repeatKey(string $parentKey, string $path, ?string $parentPath): string
    {
        $segment = $parentPath === null ? $path : substr($path, strlen($parentPath) + 1);
        $repeat = preg_replace('/\[\d+\]$/', '', $segment);
        $parentRepeat = $parentPath === null ? null : preg_replace('/\[\d+\]$/', '', basename($parentPath));
        $groups = array_values(array_filter(explode('/', (string) ($this->dictionary->group($repeat)['group_path'] ?? ''))));
        if ($parentRepeat !== null && ($at = array_search($parentRepeat, $groups, true)) !== false) {
            $groups = array_slice($groups, $at + 1);
        }

        return implode('/', [$parentKey, ...$groups, $segment]);
    }

    /**
     * Nom du fichier d'une table : celui de l'export CSV d'ODK Central, préfixé de « app_ », de la base et de la date
     * de l'export — app_brute_AAAAMMJJ_<id du formulaire>.csv / app_nettoyee_AAAAMMJJ_<id du formulaire>.csv pour les
     * ménages, app_brute_AAAAMMJJ_<id du formulaire>-<nom du repeat>.csv / app_nettoyee_… pour chaque repeat.
     *
     * @param  string  $kind  « brute » ou « nettoyee »
     */
    public function fileName(string $table, string $kind): string
    {
        $form = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($this->dictionary->formVersion?->form_id ?: 'formulaire'));
        $base = $kind === 'nettoyee' ? 'nettoyee' : 'brute';

        return "app_{$base}_".$this->date->format('Ymd').'_'.$form.($table === 'menages' ? '' : '-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $table)).'.csv';
    }

    /**
     * Tables d'une soumission : « menages » (variables hors repeats) et une table par repeat.
     *
     * @return array<string, list<array{path: ?string, parent: ?string, data: array}>>
     */
    public function flatten(NormalizedSubmission $s): array
    {
        $data = $s->data;
        unset($data[DataCorrection::EXCLUSION], $data['__repeats']);
        $tables = ['menages' => [['path' => null, 'parent' => null, 'data' => $data]]];
        $walk = function (array $repeats, string $parent) use (&$walk, &$tables) {
            foreach ($repeats as $name => $instances) {
                foreach (array_values($instances) as $i => $instance) {
                    $path = ltrim($parent.'/'.$name.'['.($i + 1).']', '/');
                    $tables[$name][] = ['path' => $path, 'parent' => $parent === '' ? null : $parent, 'data' => $instance['data'] ?? []];
                    $walk($instance['repeats'] ?? [], $path);
                }
            }
        };
        $walk($s->repeats, '');

        return $tables;
    }

    /** @return array<string, array{rows: int, description: string}> */
    public function writeRegistry(string $dir): array
    {
        $handle = $this->open("{$dir}/registre_corrections.csv", ['correction', 'submission_uuid', 'id_menage', 'query', 'variable', 'membre', 'odk_key', 'odk_parent_key', 'valeur_odk', 'libelle_odk', 'valeur_avant', 'libelle_avant', 'valeur_apres', 'libelle_apres',
            'motif', 'reference_source', 'commentaire', 'statut', 'propose_par', 'propose_le', 'decide_par', 'decide_le', 'signature', 'commentaire_decision', 'remplacee_par', 'appliquee_le']);
        $n = 0;
        DataCorrection::with(['household:id,household_code', 'proposer:id,name', 'decider:id,name'])->orderBy('id')->chunk(500, function ($rows) use ($handle, &$n) {
            foreach ($rows as $c) {
                $this->put($handle, ['C-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT), $c->submission_uuid, $c->household?->household_code, $c->data_query_id ? DataQuery::codeFor($c->data_query_id) : null,
                    $c->variable, $c->instance_path, $c->odk_key, $c->odk_parent_key, $c->source_value, $this->choiceText($c->variable, $c->source_value), $c->old_value, $this->choiceText($c->variable, $c->old_value),
                    $c->new_value, $this->choiceText($c->variable, $c->new_value), $c->reasonLabel(), $c->source_reference, $c->comment, $c->statusLabel(),
                    $c->proposer?->name, $c->proposed_at?->toIso8601String(), $c->decider?->name, $c->decided_at?->toIso8601String(), $c->signed ? 'oui' : 'non', $c->decision_comment,
                    $c->superseded_by ? 'C-'.str_pad((string) $c->superseded_by, 6, '0', STR_PAD_LEFT) : null, $c->applied_at?->toIso8601String()]);
                $n++;
            }
        });
        fclose($handle);

        return ['registre_corrections.csv' => ['rows' => $n, 'description' => 'Registre des corrections (piste d\'audit) : valeur ODK, valeur remplacée, nouvelle valeur, motif, auteur, décision, signature']];
    }

    /** @return array<string, array{rows: int, description: string}> */
    public function writeQueries(string $dir): array
    {
        $files = [];
        foreach ([QualityRule::KIND_QUERY => 'queries', QualityRule::KIND_OBSERVATION => 'observations_supervision'] as $kind => $name) {
            $handle = $this->open("{$dir}/{$name}.csv", ['code', 'regle', 'libelle', 'severite', 'statut', 'resolution', 'submission_uuid', 'id_menage', 'variable', 'membre', 'odk_key', 'odk_parent_key',
                'valeur_observee', 'libelle_observe', 'attendu', 'message', 'assignee_a', 'echeance', 'reponse_par', 'reponse_le', 'validee_par', 'detectee_le', 'resolue_le', 'fermee_le', 'fermeture_automatique']);
            $n = 0;
            DataQuery::withoutGlobalScope('kind')->where('kind', $kind)->with(['assignee:id,name', 'responder:id,name', 'validator:id,name'])->orderBy('id')
                ->chunk(500, function ($rows) use ($handle, &$n) {
                    foreach ($rows as $q) {
                        $this->put($handle, [DataQuery::codeFor($q->id), $q->rule_code, $q->label, $q->severity, DataQuery::STATUSES[$q->status] ?? $q->status, DataQuery::RESOLUTIONS[DataQuery::resolutionOf($q->status)]['label'],
                            $q->submission_uuid, $q->household_code, $q->variable, $q->instance_path, $q->odk_key, $q->odk_parent_key, $q->observed_value, $this->choiceText($q->variable, $q->observed_value), $q->expected, $q->message, $q->assignee?->name, $q->due_on?->toDateString(),
                            $q->responder?->name, $q->responded_at?->toIso8601String(), $q->validator?->name, $q->detected_at?->toIso8601String(), $q->resolved_at?->toIso8601String(),
                            $q->closed_at?->toIso8601String(), $q->auto_closed ? 'oui' : 'non']);
                        $n++;
                    }
                });
            fclose($handle);
            $files["{$name}.csv"] = ['rows' => $n, 'description' => $kind === QualityRule::KIND_QUERY ? 'Queries de données et leur état' : 'Observations de supervision (paradonnées)'];
        }

        $handle = $this->open("{$dir}/historique_queries.csv", ['query', 'date', 'utilisateur', 'type', 'statut_avant', 'statut_apres', 'commentaire', 'signature']);
        $n = 0;
        QueryEvent::with('user:id,name')->orderBy('id')->chunk(1000, function ($rows) use ($handle, &$n) {
            foreach ($rows as $e) {
                $this->put($handle, [DataQuery::codeFor($e->data_query_id), $e->created_at?->toIso8601String(), $e->user?->name ?? 'Système', $e->type,
                    $e->from_status ? (DataQuery::STATUSES[$e->from_status] ?? $e->from_status) : null, $e->to_status ? (DataQuery::STATUSES[$e->to_status] ?? $e->to_status) : null, $e->comment, $e->signed ? 'oui' : 'non']);
                $n++;
            }
        });
        fclose($handle);
        $files['historique_queries.csv'] = ['rows' => $n, 'description' => 'Historique horodaté de chaque query : auteur, changement de statut, motif, signature'];

        return $files;
    }

    /** @return array<string, array{rows: int, description: string}> */
    public function writeDictionary(string $dir): array
    {
        $handle = $this->open("{$dir}/dictionnaire.csv", ['variable', 'libelle', 'type', 'liste_choix', 'repeat', 'obligatoire', 'condition_affichage', 'contrainte']);
        $n = 0;
        foreach ($this->dictionary->variables() as $name => $v) {
            $this->put($handle, [$name, trim(strip_tags((string) ($v['label'] ?? ''))), $v['type'] ?? null, $v['list_name'] ?? null, implode(' › ', $this->dictionary->repeatPath($name)),
                ! empty($v['required']) ? 'oui' : 'non', $v['relevant'] ?? null, $v['constraint'] ?? null]);
            $n++;
        }
        fclose($handle);

        return ['dictionnaire.csv' => ['rows' => $n, 'description' => 'Dictionnaire des variables du formulaire (version '.($this->dictionary->formVersion?->version ?? '—').')']];
    }

    /** @return resource */
    private function open(string $path, array $header)
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        $this->put($handle, $header);

        return $handle;
    }

    private function put($handle, array $row): void
    {
        fputcsv($handle, array_map(fn ($v) => $v === null ? '' : (string) $v, $row), ',', '"', '');
    }

    /** Table au format d'ODK Central : UTF-8 sans BOM, première ligne = noms des colonnes. */
    private function openOdk(string $path, array $header)
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $handle = fopen($path, 'w');
        $this->putOdk($handle, $header);

        return $handle;
    }

    /** Ligne CSV comme Central : guillemets seulement si la valeur contient une virgule, un guillemet ou un saut de ligne. */
    private function putOdk($handle, array $row): void
    {
        fwrite($handle, implode(',', array_map(function ($value) {
            $value = $value === null ? '' : (string) $value;

            return preg_match('/[",\r\n]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value;
        }, $row))."\n");
    }

    /**
     * Colonnes d'ODK Central, chaque question à choix étant suivie de sa colonne de libellés (« choice » => true).
     *
     * @return array<string, list<array{header: string, label: string, variable: ?string, part: ?int, system: bool, choice?: bool}>>
     */
    private function exportLayout(): array
    {
        $layout = $this->odkLayout();
        if ($this->choiceLanguage === null) {
            return $layout;
        }

        return array_map(fn (array $columns) => collect($columns)->flatMap(fn (array $column) => $this->isChoice($column['variable'])
            ? [$column, ['label' => "{$column['label']}_{$this->choiceLanguage}", 'choice' => true] + $column]
            : [$column])->all(), $layout);
    }

    private function isChoice(?string $variable): bool
    {
        return $variable !== null && ! empty($this->dictionary->variable($variable)['list_name']);
    }

    /** Libellé d'une valeur du registre ou d'une query, dans la langue de l'export. */
    private function choiceText(?string $variable, mixed $value): ?string
    {
        return $this->choiceLanguage === null ? null : $this->dictionary->choiceText($variable, self::cell($value), $this->choiceLanguage);
    }

    /** Valeur d'une variable ; pour un géopoint « lat lon alt précision », la composante demandée. */
    public static function odkValue(mixed $value, ?int $part): ?string
    {
        $value = self::cell($value);
        if ($part === null || $value === null) {
            return $value;
        }

        return preg_split('/\s+/', trim($value))[$part] ?? null;
    }

    private static function cell(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
