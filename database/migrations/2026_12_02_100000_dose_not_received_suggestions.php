<?php

use App\Services\Quality\RuleCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Âge minimal, ordre et intervalle des doses : la dose peut être déclarée non reçue si le carnet le confirme.
 * Suggestions mises à jour si elles n'ont pas été personnalisées ; les queries la reprennent au prochain passage du moteur.
 */
return new class extends Migration
{
    private const OLD = [
        'VAC_DOSE_ORDER' => 'Relire sur le carnet « {question} » et la dose précédente. Corriger celle qui est fausse.',
        'VAC_DOSE_INTERVAL' => '{valeur} entre les deux doses. Vérifier les dates sur le carnet ; si elles sont justes, confirmer (rattrapage).',
        'VAC_MIN_AGE' => 'Vérifier « {question} » et la date de naissance. Corriger, ou confirmer (dose précoce).',
    ];

    public function up(): void
    {
        foreach (self::OLD as $code => $old) {
            DB::table('quality_rules')->where('code', $code)->where(fn ($q) => $q->whereNull('suggestion')->orWhere('suggestion', $old))
                ->update(['suggestion' => RuleCatalog::SUGGESTIONS[$code], 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::OLD as $code => $old) {
            DB::table('quality_rules')->where('code', $code)->where('suggestion', RuleCatalog::SUGGESTIONS[$code])->update(['suggestion' => $old, 'updated_at' => now()]);
        }
    }
};
