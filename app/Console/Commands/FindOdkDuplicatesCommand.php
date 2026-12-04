<?php

namespace App\Console\Commands;

use App\Models\DataSource;
use App\Services\Connectors\ConnectorFactory;
use App\Services\Connectors\OdkCentralConnector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Diagnostic (lecture seule) des ménages en trop par rapport à ODK Central :
 * - plusieurs lignes pour un même KEY ;
 * - une ligne dont l'identifiant est en fait l'instanceID d'une autre soumission (version modifiée importée à part) ;
 * - ménages absents de Central (KEY inconnu) et soumissions de Central absentes de la base.
 * Pour chaque ménage suspect : son jumeau éventuel (même code ménage + visite), ses queries, corrections et photo checks.
 */
class FindOdkDuplicatesCommand extends Command
{
    protected $signature = 'gavi:odk-duplicates
        {--no-central : Ne pas interroger ODK Central (contrôles locaux seulement)}';

    protected $description = 'Détecte les ménages en doublon / absents d\'ODK Central (lecture seule)';

    public function handle(ConnectorFactory $factory): int
    {
        if (DB::table('households')->whereNull('odk_key')->exists()) {
            $this->warn('Des ménages n\'ont pas encore de KEY : lancez d\'abord php artisan gavi:odk-keys');
        }

        $households = DB::table('households')->get(['id', 'submission_uuid', 'odk_key', 'instance_id', 'household_code', 'visit_number', 'source_type', 'data_source_id', 'submitted_at', 'excluded_at']);
        $this->info("Ménages en base (exclus compris) : {$households->count()}");
        $suspects = [];

        // 1. Même KEY sur plusieurs lignes.
        foreach ($households->whereNotNull('odk_key')->groupBy('odk_key')->filter(fn ($g) => $g->count() > 1) as $key => $group) {
            foreach ($group as $h) {
                $suspects[$h->id][] = "KEY partagé par {$group->count()} lignes";
            }
        }

        // 2. Identifiant d'une ligne = instanceID (version modifiée) d'une autre.
        $byInstance = $households->whereNotNull('instance_id')->keyBy('instance_id');
        foreach ($households as $h) {
            foreach (array_unique([$h->submission_uuid, $h->odk_key]) as $id) {
                $other = $byInstance[$id] ?? null;
                if ($other && $other->id !== $h->id) {
                    $suspects[$h->id][] = "identifiant = instanceID du ménage #{$other->id}";
                    $suspects[$other->id][] = "sa version courante est la ligne #{$h->id}";
                }
            }
        }

        // 3. Comparaison avec ODK Central.
        $missingLocally = [];
        if (! $this->option('no-central')) {
            $central = $this->centralSubmissions($factory);
            if ($central !== null) {
                $this->info('Soumissions sur ODK Central : '.count($central));
                $centralInstances = array_flip(array_filter(array_column($central, 'instance_id')));
                foreach ($households as $h) {
                    if (! isset($central[$h->odk_key]) && ! isset($central[$h->submission_uuid])) {
                        $suspects[$h->id][] = isset($centralInstances[$h->submission_uuid])
                            ? 'absent de Central comme KEY, mais = instanceID courant d\'une soumission Central'
                            : 'absent d\'ODK Central';
                    }
                }
                $local = array_flip(array_merge($households->pluck('odk_key')->filter()->all(), $households->pluck('submission_uuid')->all()));
                $missingLocally = array_values(array_filter($central, fn ($s) => ! isset($local[$s['key']])));
            }
        }

        $this->newLine();
        if ($suspects === []) {
            $this->info('Aucun ménage suspect.');
        }
        $byId = $households->keyBy('id');
        foreach ($suspects as $id => $reasons) {
            $this->report($byId[$id], array_unique($reasons), $households);
        }

        if ($missingLocally !== []) {
            $this->warn(count($missingLocally).' soumission(s) de Central absente(s) de la base :');
            $this->table(['KEY', 'instanceID courant', 'instanceName', 'Créée', 'Modifiée'], array_map(fn ($s) => [
                $s['key'], $s['instance_id'], $s['instance_name'], $s['created_at'], $s['updated_at'],
            ], array_slice($missingLocally, 0, 50)));
        }

        return self::SUCCESS;
    }

    /** @return array<string, array>|null soumissions Central indexées par KEY */
    private function centralSubmissions(ConnectorFactory $factory): ?array
    {
        $sources = DataSource::where('type', DataSource::TYPE_ODK)->get();
        if ($sources->isEmpty()) {
            $this->warn('Aucune source ODK Central configurée : comparaison ignorée.');

            return null;
        }
        $all = [];
        foreach ($sources as $source) {
            try {
                $connector = $factory->make($source);
                if ($connector instanceof OdkCentralConnector) {
                    foreach ($connector->submissionList() as $s) {
                        $all[$s['key']] = $s;
                    }
                }
            } catch (Throwable $e) {
                $this->error("ODK Central ({$source->name}) inaccessible : {$e->getMessage()}");

                return null;
            }
        }

        return $all;
    }

    private function report(object $h, array $reasons, $households): void
    {
        $this->warn("Ménage #{$h->id} — {$h->household_code} (visite {$h->visit_number})".($h->excluded_at ? ' [exclu]' : ''));
        foreach ($reasons as $reason) {
            $this->line("  • {$reason}");
        }
        $twins = $households->where('household_code', $h->household_code)->where('visit_number', $h->visit_number)->where('id', '!=', $h->id);
        $rows = [];
        foreach ([$h, ...$twins->all()] as $row) {
            $rows[] = [
                $row->id, $row->submission_uuid, $row->odk_key === $row->submission_uuid ? '=' : $row->odk_key, $row->instance_id,
                $row->source_type, $row->submitted_at, $row->excluded_at ? 'oui' : '',
                DB::table('data_queries')->where('household_id', $row->id)->count(),
                DB::table('data_corrections')->where('submission_uuid', $row->submission_uuid)->count(),
                DB::table('photo_checks')->where('submission_uuid', $row->submission_uuid)->count(),
            ];
        }
        $this->table(['#', 'submission_uuid', 'KEY', 'instanceID', 'Source', 'Envoyée', 'Exclu', 'Queries', 'Corrections', 'Photo checks'], $rows);
    }
}
