<?php

namespace App\Console\Commands;

use App\Models\Household;
use App\Services\Import\OdkKeys;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Remplit KEY / PARENT_KEY ODK des ménages, caregivers et enfants déjà en base, depuis households.raw_data.
 * N'écrit que les colonnes odk_key, odk_parent_key et instance_id : ni les données, ni l'empreinte de contenu, ni les
 * dates de mise à jour ne changent (aucune resynchronisation, aucune correction ni query touchée). Ré-exécutable.
 */
class BackfillOdkKeysCommand extends Command
{
    protected $signature = 'gavi:odk-keys
        {--force : Recalcule aussi les lignes déjà renseignées}';

    protected $description = 'Renseigne KEY / PARENT_KEY ODK sur chaque ligne de roster (ménages, caregivers, enfants), les queries et les corrections';

    public function handle(): int
    {
        $households = 0;
        $members = ['caregivers' => [0, 0], 'children' => [0, 0]]; // [renseignés, sans correspondance]
        $unmatched = [];

        $query = DB::table('households')->select('id', 'submission_uuid', 'raw_data');
        if (! $this->option('force')) {
            $query->whereNull('odk_key');
        }
        $bar = $this->output->createProgressBar((clone $query)->count());

        $query->chunkById(200, function ($rows) use (&$households, &$members, &$unmatched, $bar) {
            DB::transaction(function () use ($rows, &$households, &$members, &$unmatched, $bar) {
                foreach ($rows as $row) {
                    $raw = json_decode((string) $row->raw_data, true) ?: [];
                    $root = OdkKeys::root($raw, $row->submission_uuid);
                    DB::table('households')->where('id', $row->id)->update(['odk_key' => $root, 'instance_id' => OdkKeys::instanceId($raw)]);
                    $households++;

                    $index = OdkKeys::index($raw, $root);
                    foreach (array_keys($members) as $table) {
                        foreach (DB::table($table)->where('household_id', $row->id)->get(['id', 'repeat_key']) as $member) {
                            $keys = $index[(string) $member->repeat_key] ?? null;
                            if ($keys === null) {
                                $members[$table][1]++;
                                $unmatched[] = [$table, $member->id, $row->id, $row->submission_uuid];

                                continue;
                            }
                            DB::table($table)->where('id', $member->id)->update(['odk_key' => $keys['key'], 'odk_parent_key' => $keys['parent_key']]);
                            $members[$table][0]++;
                        }
                    }
                    $bar->advance();
                }
            });
        });
        $bar->finish();
        $this->newLine(2);

        $this->table(['Roster', 'KEY renseignés', 'Sans correspondance'], [
            ['households', $households, 0],
            ['caregivers', ...$members['caregivers']],
            ['children', ...$members['children']],
        ]);
        if ($unmatched !== []) {
            $this->warn('Lignes dont le repeat_key est introuvable dans raw_data (KEY laissé vide) :');
            $this->table(['Table', 'ID', 'Ménage', 'submission_uuid'], array_slice($unmatched, 0, 50));
        }

        $this->fillReferences();

        return self::SUCCESS;
    }

    /** KEY / PARENT_KEY de l'élément visé par chaque query et chaque correction (ménage ou membre). */
    private function fillReferences(): void
    {
        $rows = [];
        $missing = [];
        foreach (['data_queries' => 'Queries', 'data_corrections' => 'Corrections'] as $table => $label) {
            $query = DB::table($table)->whereNotNull('household_id');
            if (! $this->option('force')) {
                $query->whereNull('odk_key');
            }
            $done = $notFound = 0;
            $householdIds = (clone $query)->distinct()->pluck('household_id');
            $this->line("{$label} : ".$householdIds->count().' ménage(s) à traiter');
            $bar = $this->output->createProgressBar($householdIds->count());

            foreach ($householdIds->chunk(200) as $chunk) {
                $households = Household::withoutGlobalScopes()->with(['caregivers', 'children'])->whereIn('id', $chunk)->get()->keyBy('id');
                $cache = [];
                DB::transaction(function () use ($table, $query, $chunk, $households, &$cache, &$done, &$notFound, &$missing, $bar) {
                    foreach ((clone $query)->whereIn('household_id', $chunk)->get(['id', 'household_id', 'instance_path']) as $row) {
                        $household = $households[$row->household_id] ?? null;
                        $keys = $household ? OdkKeys::forMember($household, $row->instance_path, $cache) : ['odk_key' => null, 'odk_parent_key' => null];
                        if ($keys['odk_key'] === null) {
                            $notFound++;
                            $missing[] = [$table, $row->id, $row->household_id, $row->instance_path];

                            continue;
                        }
                        DB::table($table)->where('id', $row->id)->update($keys);
                        $done++;
                    }
                    $bar->advance($chunk->count());
                });
            }
            $bar->finish();
            $this->newLine();
            $rows[] = [$table, $done, $notFound];
        }

        $this->newLine();
        $this->table(['Table', 'KEY renseignés', 'Élément introuvable'], $rows);
        if ($missing !== []) {
            $this->warn('Queries / corrections dont le membre est introuvable dans la soumission (KEY laissé vide) :');
            $this->table(['Table', 'ID', 'Ménage', 'instance_path'], array_slice($missing, 0, 50));
        }
    }
}
