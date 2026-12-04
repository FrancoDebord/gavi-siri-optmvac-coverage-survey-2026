<?php

namespace App\Console\Commands;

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

    protected $description = 'Renseigne KEY / PARENT_KEY ODK sur chaque ligne de roster (ménages, caregivers, enfants)';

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

        return self::SUCCESS;
    }
}
