<?php

namespace App\Console\Commands;

use App\Services\Export\OdkTablesBuilder;
use Illuminate\Console\Command;

/**
 * (Re)construit les tables au format ODK : odk_brut_* (telles que reçues) et odk_net_* (corrections validées
 * appliquées), et complète l'historique odk_brut_versions. Ne modifie ni les tables de travail, ni les queries, ni
 * le registre des corrections. Ré-exécutable à volonté.
 */
class BuildOdkTablesCommand extends Command
{
    protected $signature = 'gavi:odk-tables';

    protected $description = 'Construit les tables ODK brutes (odk_brut_*) et nettoyées (odk_net_*), et complète l\'historique des versions reçues';

    public function handle(): int
    {
        $total = OdkTablesBuilder::households();
        $bars = [];
        $report = (new OdkTablesBuilder)->build(function (string $kind, int $n) use (&$bars, $total) {
            if (! isset($bars[$kind])) {
                foreach ($bars as $bar) {
                    $bar->finish();
                }
                $this->newLine();
                $this->line($kind === 'brut' ? 'Données brutes' : 'Données nettoyées');
                $bars[$kind] = $this->output->createProgressBar($total);
            }
            $bars[$kind]->setProgress($n);
        });
        foreach ($bars as $bar) {
            $bar->finish();
        }
        $this->newLine(2);

        $this->table(['Table', 'Lignes'], collect($report['tables'])->map(fn ($n, $table) => [$table, $n])->values()->all());
        $this->info("Historique des versions : {$report['versions']} version(s) ajoutée(s).");
        if ($report['extra'] !== []) {
            $this->warn('Variables reçues absentes du dictionnaire (colonnes ajoutées) :');
            foreach ($report['extra'] as $table => $columns) {
                $this->line("  {$table} : ".implode(', ', $columns));
            }
        }

        return self::SUCCESS;
    }
}
