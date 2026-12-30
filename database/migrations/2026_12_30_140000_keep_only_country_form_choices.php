<?php

use App\Services\Dictionary\CountryChoices;
use App\Services\Dictionary\Dictionary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table des choix limitée au pays de l'enquête (gavi.country : Bénin) : zones, communes, arrondissements, villages,
 * campagnes et listes propres à la Guinée retirés. Recharger le dictionnaire applique la même règle.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('form_versions')->pluck('id') as $versionId) {
            $rows = DB::table('form_choices')->where('form_version_id', $versionId)->orderBy('id')->get(['id', 'list_name', 'name', 'extra'])
                ->map(fn ($c) => ['id' => $c->id, 'list_name' => $c->list_name, 'name' => (string) $c->name, 'extra' => json_decode((string) $c->extra, true) ?: null])->all();
            $used = DB::table('form_variables')->where('form_version_id', $versionId)->whereNotNull('list_name')->distinct()->pluck('list_name')->all();
            $kept = array_column(CountryChoices::filter($rows, config('gavi.country'), $used), 'id');
            foreach (array_chunk(array_diff(array_column($rows, 'id'), $kept), 500) as $ids) {
                DB::table('form_choices')->whereIn('id', $ids)->delete();
            }
        }
        Dictionary::flush();
    }

    /** Choix des autres pays : recharger le XLSForm avec un autre GAVI_COUNTRY. */
    public function down(): void {}
};
