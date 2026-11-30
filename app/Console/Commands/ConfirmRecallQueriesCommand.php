<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Quality\RecallConfirmation;
use Illuminate\Console\Command;

class ConfirmRecallQueriesCommand extends Command
{
    protected $signature = 'queries:confirm-recall {--dry-run : Affiche ce qui serait fait sans rien modifier} {--user= : Identifiant ou e-mail de l\'utilisateur au nom duquel confirmer}';

    protected $description = 'Rappel du caregiver jamais corrigé : confirme les queries qui ne se résolvent qu\'en corrigeant le rappel et refuse les corrections proposées sur le rappel';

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

        $this->info(($dryRun ? '[simulation] ' : '').count($result['confirmed']).' query(s) confirmée(s) et fermée(s) (déclaration du caregiver conservée).');
        if ($result['confirmed']) {
            $this->line('  '.implode(', ', $result['confirmed']));
        }
        $this->info($result['rejected'].' correction(s) proposée(s) sur le rappel refusée(s).');
        $this->info(count($result['returned']).' query(s) renvoyée(s) au binôme (plus aucune correction proposée).');
        if ($result['returned']) {
            $this->line('  '.implode(', ', $result['returned']));
        }
        if ($result['validated_recall']) {
            $this->warn($result['validated_recall'].' correction(s) du rappel déjà validée(s) et appliquée(s) : non annulées (à revoir si besoin).');
        }

        return self::SUCCESS;
    }
}
