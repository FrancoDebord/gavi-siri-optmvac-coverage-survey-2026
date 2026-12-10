<?php

use App\Services\Quality\RuleCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DUP_SUBMISSION : même heure de début pour des ménages différents = formulaire réutilisé, pas un doublon.
 * Description mise à jour si elle n'a pas été personnalisée ; les queries non retrouvées sont fermées au prochain passage du moteur.
 */
return new class extends Migration
{
    private const OLD = 'Plusieurs soumissions du même agent avec la même heure de début, ou au contenu identique.';

    public function up(): void
    {
        DB::table('quality_rules')->where('code', 'DUP_SUBMISSION')->where('description', self::OLD)
            ->update(['description' => RuleCatalog::find('DUP_SUBMISSION')['description'], 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('quality_rules')->where('code', 'DUP_SUBMISSION')->where('description', RuleCatalog::find('DUP_SUBMISSION')['description'])
            ->update(['description' => self::OLD, 'updated_at' => now()]);
    }
};
