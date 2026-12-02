<?php

use App\Services\Quality\BeninRuleSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRI-12 (éligibilité contradictoire) : seule la date de naissance est corrigée, l'âge déclaré par la mère est
 * conservé. Suggestion de la règle mise à jour si elle n'a pas été personnalisée ; les queries ouvertes la reprennent.
 */
return new class extends Migration
{
    private const OLD = 'Vérifier la date de naissance et l\'âge, puis corriger.';

    public function up(): void
    {
        $updated = DB::table('quality_rules')->where('code', 'CRI_12')->where(fn ($q) => $q->whereNull('suggestion')->orWhere('suggestion', self::OLD))
            ->update(['suggestion' => BeninRuleSet::CRI_12_SUGGESTION, 'updated_at' => now()]);
        if ($updated) {
            DB::table('data_queries')->where('rule_code', 'CRI_12')->whereIn('status', ['ouverte', 'envoyee'])->where('suggestion', self::OLD)
                ->update(['suggestion' => BeninRuleSet::CRI_12_SUGGESTION, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('quality_rules')->where('code', 'CRI_12')->where('suggestion', BeninRuleSet::CRI_12_SUGGESTION)->update(['suggestion' => self::OLD, 'updated_at' => now()]);
    }
};
