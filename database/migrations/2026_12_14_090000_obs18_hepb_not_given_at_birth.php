<?php

use App\Models\DataQuery;
use App\Services\Quality\BeninRuleSet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OBS_18 (HepB de naissance tardive) : la HepB peut être déclarée non administrée à la naissance. Suggestion de la
 * règle mise à jour si elle n'a pas été personnalisée ; les queries ouvertes la reprennent.
 */
return new class extends Migration
{
    private const OLD = 'Relire la date sur la carte.';

    public function up(): void
    {
        $updated = DB::table('quality_rules')->where('code', 'OBS_18')->where(fn ($q) => $q->whereNull('suggestion')->orWhere('suggestion', self::OLD))
            ->update(['suggestion' => BeninRuleSet::OBS_18_SUGGESTION, 'updated_at' => now()]);
        if ($updated) {
            DB::table('data_queries')->where('rule_code', 'OBS_18')->whereIn('status', DataQuery::UNRESOLVED)->where('suggestion', self::OLD)
                ->update(['suggestion' => BeninRuleSet::OBS_18_SUGGESTION, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('quality_rules')->where('code', 'OBS_18')->where('suggestion', BeninRuleSet::OBS_18_SUGGESTION)->update(['suggestion' => self::OLD, 'updated_at' => now()]);
    }
};
