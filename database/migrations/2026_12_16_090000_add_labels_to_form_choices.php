<?php

use App\Models\FormVersion;
use App\Services\Dictionary\XlsFormParser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Libellés des choix dans chaque langue du formulaire (« label::English (en) », « label::French (fr) ») : jusqu'ici
 * seule la langue par défaut était conservée. Les exports par roster donnent les libellés en anglais, comme la base
 * Access de traitement. Les dictionnaires déjà chargés sont complétés en relisant leur XLSForm, s'il est disponible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_choices', function (Blueprint $table) {
            $table->json('labels')->nullable()->after('label');
        });

        foreach (FormVersion::whereNotNull('file_path')->get() as $version) {
            if (! is_file($version->file_path)) {
                continue;
            }
            try {
                $choices = (new XlsFormParser)->parseFile($version->file_path)['choices'];
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            foreach ($choices as $choice) {
                if (! empty($choice['labels'])) {
                    DB::table('form_choices')->where('form_version_id', $version->id)->where('list_name', $choice['list_name'])->where('name', $choice['name'])
                        ->update(['labels' => json_encode($choice['labels'], JSON_UNESCAPED_UNICODE)]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('form_choices', function (Blueprint $table) {
            $table->dropColumn('labels');
        });
    }
};
