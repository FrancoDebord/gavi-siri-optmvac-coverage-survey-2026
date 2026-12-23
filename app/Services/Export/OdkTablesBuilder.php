<?php

namespace App\Services\Export;

use App\Models\DataCorrection;
use App\Models\Household;
use App\Services\Import\NormalizedSubmission;
use App\Services\Import\OdkKeys;
use App\Services\Import\SubmissionHistory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Tables au format ODK Central dans la base de l'application, à côté des tables de travail (qui ne sont pas touchées) :
 * - odk_brut_<table> : données telles que reçues d'ODK, soumissions exclues comprises ;
 * - odk_net_<table> : corrections validées appliquées ; soumissions exclues gardées, signalées par « _exclue » = 1.
 * <table> = « menages » puis une table par repeat (cg, smc_cov_hh_cg_child_2023…), liées par KEY / PARENT_KEY.
 *
 * Colonnes : exactement les noms de variables d'ODK (comme l'export CSV de Central, sans les noms de groupes), en
 * texte (valeurs identiques à ODK), plus les variables reçues absentes du dictionnaire (aucune donnée écartée), et
 * « _id » (clé technique). Les tables sont calculées depuis les soumissions et le registre des corrections (aucune
 * autre donnée n'y est écrite) :
 * - build() : construction complète, à côté des tables en place, puis substitution (chaque nuit et à la demande) ;
 *   le parcours brut complète aussi l'historique odk_brut_versions avec la version courante de chaque soumission ;
 * - refresh() : lignes d'un ou plusieurs ménages remplacées dans les tables en place, dès qu'un ménage est réécrit
 *   (soumission reçue, correction validée ou rejetée, exclusion).
 */
final class OdkTablesBuilder
{
    public const PREFIXES = ['brut' => 'odk_brut_', 'nettoyee' => 'odk_net_'];

    public const ID_COLUMN = '_id';

    public const EXCLUDED_COLUMN = '_exclue';

    private const TMP = '__tmp';

    /** Colonnes indexées (liens entre tables). */
    private const INDEXED = ['KEY', 'PARENT_KEY'];

    /** Nombre maximal de valeurs par requête d'insertion (limite des paramètres liés de MySQL et SQLite). */
    private const MAX_BINDINGS = 20000;

    /** Suffixe des tables écrites : TMP pendant build(), aucun pour refresh() (tables en place). */
    private string $suffix = '';

    /** @var array<string, list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>> table => colonnes */
    private array $columns = [];

    /** @var array<string, array<string, array{system: bool, variable: ?string}>> table => nom en minuscules => colonne */
    private array $names = [];

    /** @var array<string, array<string, string>> table => variable => colonne */
    private array $variables = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $buffers = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, list<string>> table finale => colonnes ajoutées hors dictionnaire */
    private array $extra = [];

    /** Colonnes des tables en place lues (refresh) ; à relire après une construction complète. */
    private bool $liveLoaded = false;

    /** @var array<string, list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>>|null */
    private ?array $layout = null;

    private readonly DatasetExporter $exporter;

    public function __construct(?DatasetExporter $exporter = null)
    {
        $this->exporter = $exporter ?? new DatasetExporter;
    }

    /**
     * Construction complète : tables écrites à côté (…__tmp), puis substituées aux tables en place. Les ménages réécrits
     * pendant la construction sont ensuite remis à jour dans les nouvelles tables (rien n'est perdu entre-temps).
     *
     * @param  callable(string $kind, int $households): void|null  $progress  appelé après chaque soumission
     * @return array{tables: array<string, int>, extra: array<string, list<string>>, versions: int}
     */
    public function build(?callable $progress = null): array
    {
        $startedAt = now()->subSecond();
        $report = ['tables' => [], 'extra' => [], 'versions' => 0];
        $this->suffix = self::TMP;

        foreach (self::PREFIXES as $kind => $prefix) {
            $clean = $kind === 'nettoyee';
            $this->reset();
            foreach ($this->layout() as $table => $columns) {
                $this->create($prefix, $table, $columns, $clean);
            }

            $households = 0;
            $this->exporter->eachRow($clean, null, function (string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root) use ($prefix, $clean, $kind, &$households, &$report, $progress) {
                if ($table === 'menages') {
                    // Base brute : $s est la soumission telle que reçue ; sa version entre dans l'historique si elle n'y est pas.
                    if (! $clean && SubmissionHistory::record($s, SubmissionHistory::ORIGIN_BACKFILL, $root)) {
                        $report['versions']++;
                    }
                    $households++;
                    if ($progress) {
                        $progress($kind, $households);
                    }
                }
                $this->add($prefix, $table, $row, $keys, $s, $raw, $root, $clean);
            }, withExcluded: true);

            foreach (array_keys($this->columns) as $tmp) {
                $this->flush($tmp);
            }
            foreach (array_keys($this->columns) as $tmp) {
                $final = substr($tmp, 0, -strlen(self::TMP));
                Schema::dropIfExists($final);
                Schema::rename($tmp, $final);
                $report['tables'][$final] = $this->counts[$tmp];
                if (! empty($this->extra[$final])) {
                    $report['extra'][$final] = $this->extra[$final];
                }
            }
        }

        $this->suffix = '';
        $this->reset();
        $changed = Household::withoutGlobalScope('included')->where('updated_at', '>=', $startedAt)->pluck('id')->all();
        if ($changed !== []) {
            $this->refresh($changed);
        }

        return $report;
    }

    /**
     * Remplace dans les tables en place les lignes de ces ménages (brutes et nettoyées), d'après leur état actuel.
     * Sans effet tant que les tables n'ont pas été construites une première fois (build()).
     *
     * @param  list<int>  $householdIds
     */
    public function refresh(array $householdIds): void
    {
        $householdIds = array_values(array_unique(array_map('intval', $householdIds)));
        if ($householdIds === [] || ! Schema::hasTable(self::PREFIXES['brut'].'menages')) {
            return;
        }
        $this->suffix = '';
        if (! $this->liveLoaded) {
            $this->reset();
            $this->loadLive();
            $this->liveLoaded = true;
        }

        // Lignes actuelles de ces ménages : KEY de la soumission, et KEY de ses membres (qui commencent par « KEY/ »).
        $roots = Household::withoutGlobalScope('included')->whereIn('id', $householdIds)->get(['id', 'submission_uuid', 'odk_key', 'raw_data'])
            ->map(fn ($h) => $h->odk_key ?: OdkKeys::root($h->raw_data ?? [], (string) $h->submission_uuid))->all();

        foreach (self::PREFIXES as $kind => $prefix) {
            $clean = $kind === 'nettoyee';
            DB::transaction(function () use ($prefix, $clean, $roots, $householdIds) {
                foreach (array_keys($this->columns) as $table) {
                    if (! str_starts_with($table, $prefix)) {
                        continue;
                    }
                    foreach (array_chunk($roots, 200) as $chunk) {
                        DB::table($table)->where(function ($q) use ($chunk) {
                            $q->whereIn('KEY', $chunk);
                            foreach ($chunk as $root) {
                                $q->orWhereRaw(DB::getQueryGrammar()->wrap('KEY').' like ? escape ?', [self::likePrefix($root), '!']);
                            }
                        })->delete();
                    }
                }
                $this->exporter->eachRow($clean, null, function (string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root) use ($prefix, $clean) {
                    $this->add($prefix, $table, $row, $keys, $s, $raw, $root, $clean);
                }, withExcluded: true, householdIds: $householdIds);
                foreach (array_keys($this->columns) as $table) {
                    if (str_starts_with($table, $prefix)) {
                        $this->flush($table);
                    }
                }
            });
        }
    }

    /** Nombre de soumissions parcourues à chaque passage (brut et nettoyé). */
    public static function households(): int
    {
        return Household::withoutGlobalScope('included')->count();
    }

    /** Motif LIKE « KEY/… » (caractère d'échappement « ! »). */
    private static function likePrefix(string $root): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $root).'/%';
    }

    private function reset(): void
    {
        $this->columns = $this->names = $this->variables = $this->buffers = $this->counts = $this->extra = [];
        $this->liveLoaded = false;
    }

    /** @return array<string, list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>> */
    private function layout(): array
    {
        return $this->layout ??= array_map(fn (array $columns) => array_map(fn ($c) => [
            'name' => $c['label'], 'header' => $c['header'], 'variable' => $c['variable'], 'part' => $c['part'], 'system' => $c['system'],
        ], $columns), $this->exporter->odkLayout());
    }

    /**
     * Colonnes des tables en place : celles du dictionnaire (ajoutées si le dictionnaire a changé depuis la construction)
     * et les variables hors dictionnaire déjà présentes ; tables de repeats hors dictionnaire comprises.
     */
    private function loadLive(): void
    {
        // Noms comparés sans la casse : MySQL sous Windows (lower_case_table_names = 1) liste « odk_brut_ses » pour
        // la table « odk_brut_SES » du repeat SES.
        $schema = DB::connection()->getDriverName() === 'sqlite' ? null : DB::connection()->getDatabaseName();
        $existing = collect(Schema::getTableListing(schema: $schema, schemaQualified: false))
            ->filter(fn ($t) => mb_strtolower($t) !== SubmissionHistory::TABLE && ! str_ends_with(mb_strtolower($t), self::TMP))
            ->mapWithKeys(fn ($t) => [mb_strtolower($t) => $t]);

        foreach (self::PREFIXES as $kind => $prefix) {
            $clean = $kind === 'nettoyee';
            $tables = collect(array_keys($this->layout()))->mapWithKeys(fn ($t) => [mb_strtolower($t) => $t]);
            foreach ($existing as $lower => $actualName) {
                if (str_starts_with($lower, $prefix) && ! $tables->has(substr($lower, strlen($prefix)))) {
                    $tables[substr($lower, strlen($prefix))] = substr($actualName, strlen($prefix));
                }
            }
            foreach ($tables as $lower => $table) {
                $columns = $this->layout()[$table] ?? self::repeatTail();
                $actualName = $existing[$prefix.$lower] ?? null;
                if ($actualName === null) {
                    $this->create($prefix, $table, $columns, $clean);

                    continue;
                }
                $name = $prefix.$table;
                $actual = Schema::getColumnListing($actualName);
                $missing = array_values(array_filter($columns, fn ($c) => ! in_array($c['name'], $actual, true)));
                if ($missing !== []) {
                    self::wideTable(fn () => Schema::table($name, function (Blueprint $blueprint) use ($missing) {
                        foreach ($missing as $column) {
                            $blueprint->text($column['name'])->nullable();
                        }
                    }));
                }
                $known = array_merge(array_column($columns, 'name'), [self::ID_COLUMN, self::EXCLUDED_COLUMN]);
                foreach (array_diff($actual, $known) as $column) {
                    $columns[] = ['name' => $column, 'header' => null, 'variable' => $column, 'part' => null, 'system' => false];
                }
                $this->register($name, $columns);
            }
        }
    }

    /** @return list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}> */
    private static function repeatTail(): array
    {
        return array_map(fn ($h) => ['name' => $h, 'header' => $h, 'variable' => null, 'part' => null, 'system' => true], DatasetExporter::ODK_REPEAT_TAIL);
    }

    private function add(string $prefix, string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root, bool $clean): void
    {
        $name = $this->tableName($prefix, $table);
        if (! isset($this->columns[$name])) {
            // Repeat absent du dictionnaire : table créée avec les colonnes système, variables ajoutées au fil de l'eau.
            $this->create($prefix, $table, self::repeatTail(), $clean);
        }

        foreach (array_keys($row['data']) as $variable) {
            $variable = (string) $variable;
            if ($variable === '' || isset($this->variables[$name][$variable])) {
                continue;
            }
            $existing = $this->names[$name][mb_strtolower($variable)] ?? null;
            if ($existing !== null && $existing['system']) {
                continue; // colonne système de Central (instanceID…), déjà renseignée
            }
            $this->addColumn($name, $variable);
        }

        $system = $this->exporter->systemValues($s, $raw, $root, $row, $keys);
        $values = [];
        foreach ($this->columns[$name] as $column) {
            $values[$column['name']] = $column['system']
                ? DatasetExporter::odkValue($system[$column['header']] ?? null, null)
                : DatasetExporter::odkValue($row['data'][$column['variable']] ?? null, $column['part']);
        }
        if ($clean) {
            $values[self::EXCLUDED_COLUMN] = isset($s->data[DataCorrection::EXCLUSION]) ? 1 : 0;
        }

        $this->buffers[$name][] = $values;
        $this->counts[$name] = ($this->counts[$name] ?? 0) + 1;
        if (count($this->buffers[$name]) * count($values) >= self::MAX_BINDINGS) {
            $this->flush($name);
        }
    }

    /** @param  list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>  $columns */
    private function create(string $prefix, string $table, array $columns, bool $clean): void
    {
        $name = $this->tableName($prefix, $table);
        if ($this->suffix === '' && Schema::hasTable($name)) {
            // Tables en place : jamais supprimées ici (seule la construction complète les substitue).
            throw new RuntimeException("Table « {$name} » déjà présente : elle n'est pas recréée pendant une mise à jour.");
        }
        Schema::dropIfExists($name);
        self::wideTable(fn () => Schema::create($name, function (Blueprint $blueprint) use ($columns, $clean) {
            $blueprint->id(self::ID_COLUMN);
            foreach ($columns as $column) {
                if (in_array($column['name'], self::INDEXED, true)) {
                    // Noms d'index uniques : SQLite les partage entre tables, et la table est ensuite renommée.
                    $blueprint->string($column['name'], 255)->nullable()->index('odk_'.substr(md5(uniqid('', true)), 0, 16));
                } else {
                    $blueprint->text($column['name'])->nullable();
                }
            }
            if ($clean) {
                $blueprint->boolean(self::EXCLUDED_COLUMN)->default(false);
            }
        }));
        $this->register($name, $columns);
    }

    /** @param  list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>  $columns */
    private function register(string $name, array $columns): void
    {
        $this->columns[$name] = $columns;
        $this->buffers[$name] = [];
        $this->counts[$name] = 0;
        foreach ($columns as $column) {
            $this->names[$name][mb_strtolower($column['name'])] = ['system' => $column['system'], 'variable' => $column['variable']];
            if (! $column['system']) {
                $this->variables[$name][$column['variable']] = $column['name'];
            }
        }
    }

    /** Variable reçue absente du dictionnaire : nouvelle colonne, à son nom (adapté seulement s'il est impossible en base). */
    private function addColumn(string $table, string $variable): void
    {
        $name = $variable;
        // MySQL : noms de colonnes de 64 caractères au plus, sans distinction de casse.
        if (mb_strlen($name) > 64) {
            $name = mb_substr($name, 0, 55).'_'.substr(md5($variable), 0, 8);
        }
        for ($n = 2; isset($this->names[$table][mb_strtolower($name)]) || in_array(mb_strtolower($name), [self::ID_COLUMN, self::EXCLUDED_COLUMN], true); $n++) {
            $name = mb_substr($variable, 0, 60).'__'.$n;
        }

        $this->flush($table);
        self::wideTable(fn () => Schema::table($table, fn (Blueprint $blueprint) => $blueprint->text($name)->nullable()));
        $column = ['name' => $name, 'header' => null, 'variable' => $variable, 'part' => null, 'system' => false];
        $this->columns[$table][] = $column;
        $this->names[$table][mb_strtolower($name)] = ['system' => false, 'variable' => $variable];
        $this->variables[$table][$variable] = $name;
        $final = $this->suffix !== '' ? substr($table, 0, -strlen($this->suffix)) : $table;
        $this->extra[$final][] = $name === $variable ? $name : "{$name} (variable « {$variable} »)";
    }

    private function flush(string $table): void
    {
        if (($this->buffers[$table] ?? []) === []) {
            return;
        }
        // Lignes écrites avant l'ajout d'une colonne : complétées à vide (la variable n'y figurait pas).
        $names = array_column($this->columns[$table], 'name');
        $rows = array_map(function (array $values) use ($names) {
            foreach ($names as $name) {
                $values[$name] ??= null;
            }

            return $values;
        }, $this->buffers[$table]);
        DB::table($table)->insert($rows);
        $this->buffers[$table] = [];
    }

    /**
     * MySQL (InnoDB strict) refuse de créer une table de plus de ~200 colonnes TEXT : il compte la taille de ligne
     * dans le pire cas (> 8126 octets). En format DYNAMIC, une ligne réelle tient (valeurs courtes en ligne, longues
     * hors ligne) ; le contrôle reste fait à l'insertion, qui échouerait en erreur, jamais en tronquant. Le mode strict
     * n'est levé que pour cette instruction et cette session.
     */
    private static function wideTable(callable $statement): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $statement();

            return;
        }
        $strict = DB::selectOne('select @@SESSION.innodb_strict_mode as s')->s;
        DB::statement('SET SESSION innodb_strict_mode = 0');
        try {
            $statement();
        } finally {
            DB::statement('SET SESSION innodb_strict_mode = '.((int) $strict));
        }
    }

    private function tableName(string $prefix, string $table): string
    {
        $name = $prefix.$table.$this->suffix;
        if (strlen($name) > 64) {
            throw new RuntimeException("Nom de table trop long pour la base de données : « {$prefix}{$table} ».");
        }

        return $name;
    }
}
