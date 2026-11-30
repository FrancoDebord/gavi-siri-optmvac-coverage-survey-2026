<?php

use App\Services\Quality\BeninRuleSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rappel du caregiver jamais corrigé dans les queries : les suggestions de MAJ-31, MAJ-32 et MAJ-34 ne demandent plus
 * de corriger le rappel (mises à jour si elles n'ont pas été personnalisées). Les queries reprennent la suggestion au
 * prochain passage du moteur.
 */
return new class extends Migration
{
    private const OLD = [
        'MAJ_31' => 'Revoir le rappel avec le caregiver : si l\'enfant a reçu la dose précédente, répondre « Oui » ; sinon, corriger la dose déclarée reçue à tort.',
        'MAJ_32' => 'Vérifier avec le caregiver la date de naissance et la dose déclarée ({attendu}) : corriger celle qui est fausse.',
        'MAJ_34' => 'Relire le carnet : s\'il porte le cachet « Enfant complètement vacciné », l\'enfant a reçu toutes les doses (laisser « Oui » et justifier). Sinon corriger la réponse de revue, la carte ou le rappel.',
    ];

    private const NEW = [
        'MAJ_31' => BeninRuleSet::MAJ_31_SUGGESTION,
        'MAJ_32' => BeninRuleSet::MAJ_32_SUGGESTION,
        'MAJ_34' => BeninRuleSet::MAJ_34_SUGGESTION,
    ];

    public function up(): void
    {
        foreach (self::OLD as $code => $old) {
            DB::table('quality_rules')->where('code', $code)->where(fn ($q) => $q->whereNull('suggestion')->orWhere('suggestion', $old))
                ->update(['suggestion' => self::NEW[$code], 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::OLD as $code => $old) {
            DB::table('quality_rules')->where('code', $code)->where('suggestion', self::NEW[$code])->update(['suggestion' => $old, 'updated_at' => now()]);
        }
    }
};
