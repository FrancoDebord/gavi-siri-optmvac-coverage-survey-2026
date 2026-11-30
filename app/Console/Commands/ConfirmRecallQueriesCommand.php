<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Quality\RecallConfirmation;
use Illuminate\Console\Command;

class ConfirmRecallQueriesCommand extends Command
{
    protected $signature = 'queries:confirm-recall {--dry-run : Affiche ce qui serait fait sans rien modifier} {--user= : Identifiant ou e-mail de l\'utilisateur au nom duquel agir}';

    protected $description = 'Rappel du caregiver jamais corrigé : annule les corrections du rappel (validées ou proposées) et clôture les queries qui ne portent que sur le rappel';

    public function handle(RecallConfirmation $confirmation): int
    {
        $user = null;
        if ($ref = $this->option('user')) {
            $user = User::where(is_numeric($ref) ? 'id' : 'email', $ref)->first();
            if (! $user) {
                $this->error("Utilisateur introuvable : {$ref}");

                return self::FAILURE;
            }
        }
        $dryRun = (bool) $this->option('dry-run');
        $result = $confirmation->run($user, $dryRun);

        $prefix = $dryRun ? '[simulation] ' : '';
        $this->info($prefix.$result['revoked'].' correction(s) du rappel déjà validée(s) annulée(s) : déclaration d\'origine rétablie.');
        $this->info($prefix.$result['cancelled'].' correction(s) du rappel proposée(s) annulée(s).');
        $this->info($prefix.count($result['confirmed']).' query(s) portant uniquement sur le rappel clôturée(s).'
            .($dryRun && $result['revoked'] ? ' (D\'autres peuvent s\'y ajouter après l\'annulation des corrections validées.)' : ''));
        if ($result['confirmed']) {
            $this->line('  '.implode(', ', $result['confirmed']));
        }
        foreach ($result['errors'] as $error) {
            $this->warn('Non annulée : '.$error);
        }

        return $result['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
