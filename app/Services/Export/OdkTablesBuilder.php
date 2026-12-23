<?php

namespace App\Services\Export;

use App\Models\DataCorrection;
use App\Models\Household;
use App\Services\Import\NormalizedSubmission;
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
 * « _id » (clé technique). Les tables sont recalculées entièrement depuis les soumissions et le registre des
 * corrections (aucune autre donnée n'y est écrite) : elles sont construites à côté puis substituées aux anciennes.
 * Le parcours brut complète aussi l'historique odk_brut_versions avec la version courante de chaque soumission.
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

    /** @var array<string, list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>> table temporaire => colonnes */
    private array $columns = [];

    /** @var array<string, array<string, array{system: bool, variable: ?string}>> table temporaire => nom en minuscules => colonne */
    private array $names = [];

    /** @var array<string, array<string, string>> table temporaire => variable => colonne */
    private array $variables = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $buffers = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, list<string>> table finale => colonnes ajoutées hors dictionnaire */
    private array $extra = [];

    private readonly DatasetExporter $exporter;

    public function __construct(?DatasetExporter $exporter = null)
    {
        $this->exporter = $exporter ?? new DatasetExporter;
    }

    /**
     * @param  callable(string $kind, int $households): void|null  $progress  appelé après chaque soumission
     * @return array{tables: array<string, int>, extra: array<string, list<string>>, versions: int}
     */
    public function build(?callable $progress = null): array
    {
        $layout = $this->exporter->odkLayout();
        $report = ['tables' => [], 'extra' => [], 'versions' => 0];

        foreach (self::PREFIXES as $kind => $prefix) {
            $clean = $kind === 'nettoyee';
            $this->columns = $this->names = $this->variables = $this->buffers = $this->counts = $this->extra = [];
            foreach ($layout as $table => $columns) {
                $this->create($prefix, $table, array_map(fn ($c) => [
                    'name' => $c['label'], 'header' => $c['header'], 'variable' => $c['variable'], 'part' => $c['part'], 'system' => $c['system'],
                ], $columns), $clean);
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

        return $report;
    }

    /** Nombre de soumissions parcourues à chaque passage (brut et nettoyé). */
    public static function households(): int
    {
        return Household::withoutGlobalScope('included')->count();
    }

    private function add(string $prefix, string $table, array $row, array $keys, NormalizedSubmission $s, array $raw, string $root, bool $clean): void
    {
        $tmp = $this->tmpName($prefix, $table);
        if (! isset($this->columns[$tmp])) {
            // Repeat absent du dictionnaire : table créée avec les colonnes système, variables ajoutées au fil de l'eau.
            $this->create($prefix, $table, array_map(fn ($h) => ['name' => $h, 'header' => $h, 'variable' => null, 'part' => null, 'system' => true], DatasetExporter::ODK_REPEAT_TAIL), $clean);
        }

        foreach (array_keys($row['data']) as $variable) {
            $variable = (string) $variable;
            if ($variable === '' || isset($this->variables[$tmp][$variable])) {
                continue;
            }
            $existing = $this->names[$tmp][mb_strtolower($variable)] ?? null;
            if ($existing !== null && $existing['system']) {
                continue; // colonne système de Central (instanceID…), déjà renseignée
            }
            $this->addColumn($tmp, $variable);
        }

        $system = $this->exporter->systemValues($s, $raw, $root, $row, $keys);
        $values = [];
        foreach ($this->columns[$tmp] as $column) {
            $values[$column['name']] = $column['system']
                ? DatasetExporter::odkValue($system[$column['header']] ?? null, null)
                : DatasetExporter::odkValue($row['data'][$column['variable']] ?? null, $column['part']);
        }
        if ($clean) {
            $values[self::EXCLUDED_COLUMN] = isset($s->data[DataCorrection::EXCLUSION]) ? 1 : 0;
        }

        $this->buffers[$tmp][] = $values;
        $this->counts[$tmp]++;
        if (count($this->buffers[$tmp]) * count($values) >= self::MAX_BINDINGS) {
            $this->flush($tmp);
        }
    }

    /** @param  list<array{name: string, header: ?string, variable: ?string, part: ?int, system: bool}>  $columns */
    private function create(string $prefix, string $table, array $columns, bool $clean): void
    {
        $tmp = $this->tmpName($prefix, $table);
        Schema::dropIfExists($tmp);
        self::wideTable(fn () => Schema::create($tmp, function (Blueprint $blueprint) use ($columns, $clean) {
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

        $this->columns[$tmp] = $columns;
        $this->buffers[$tmp] = [];
        $this->counts[$tmp] = 0;
        foreach ($columns as $column) {
            $this->names[$tmp][mb_strtolower($column['name'])] = ['system' => $column['system'], 'variable' => $column['variable']];
            if (! $column['system']) {
                $this->variables[$tmp][$column['variable']] = $column['name'];
            }
        }
    }

    /** Variable reçue absente du dictionnaire : nouvelle colonne, à son nom (adapté seulement s'il est impossible en base). */
    private function addColumn(string $tmp, string $variable): void
    {
        $name = $variable;
        // MySQL : noms de colonnes de 64 caractères au plus, sans distinction de casse.
        if (mb_strlen($name) > 64) {
            $name = mb_substr($name, 0, 55).'_'.substr(md5($variable), 0, 8);
        }
        for ($n = 2; isset($this->names[$tmp][mb_strtolower($name)]) || in_array(mb_strtolower($name), [self::ID_COLUMN, self::EXCLUDED_COLUMN], true); $n++) {
            $name = mb_substr($variable, 0, 60).'__'.$n;
        }

        $this->flush($tmp);
        self::wideTable(fn () => Schema::table($tmp, fn (Blueprint $blueprint) => $blueprint->text($name)->nullable()));
        $column = ['name' => $name, 'header' => null, 'variable' => $variable, 'part' => null, 'system' => false];
        $this->columns[$tmp][] = $column;
        $this->names[$tmp][mb_strtolower($name)] = ['system' => false, 'variable' => $variable];
        $this->variables[$tmp][$variable] = $name;
        $this->extra[substr($tmp, 0, -strlen(self::TMP))][] = $name === $variable ? $name : "{$name} (variable « {$variable} »)";
    }

    private function flush(string $tmp): void
    {
        if ($this->buffers[$tmp] === []) {
            return;
        }
        // Lignes écrites avant l'ajout d'une colonne : complétées à vide (la variable n'y figurait pas).
        $names = array_column($this->columns[$tmp], 'name');
        $rows = array_map(function (array $values) use ($names) {
            foreach ($names as $name) {
                $values[$name] ??= null;
            }

            return $values;
        }, $this->buffers[$tmp]);
        DB::table($tmp)->insert($rows);
        $this->buffers[$tmp] = [];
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

    private function tmpName(string $prefix, string $table): string
    {
        $name = $prefix.$table.self::TMP;
        if (strlen($name) > 64) {
            throw new RuntimeException("Nom de table trop long pour la base de données : « {$prefix}{$table} ».");
        }

        return $name;
    }
}
