<?php

use App\Models\FormChoice;
use App\Models\FormVersion;
use App\Services\Dictionary\XlsFormParser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table des choix : une colonne par langue, label_fr et label_en, à la place de « label » (langue par défaut) et
 * « labels » (JSON). Les choix de chaque version sont recréés depuis son XLSForm, s'il est disponible ; sinon, et pour
 * les listes des CSV « from_file », les lignes en place sont converties.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('form_choices', 'label_fr')) {
            Schema::table('form_choices', function (Blueprint $table) {
                $table->text('label_fr')->nullable()->after('name');
                $table->text('label_en')->nullable()->after('label_fr');
            });
        }

        foreach (FormVersion::all() as $version) {
            $parsed = $this->parsedChoices($version);
            $english = str_starts_with(strtolower((string) $version->default_language), 'en');

            DB::transaction(function () use ($version, $parsed, $english) {
                $rows = [];
                foreach ($parsed as $c) {
                    $rows[] = ['list_name' => $c['list_name'], 'name' => $c['name'], 'label' => $c['label'],
                        'extra' => $c['extra'] ? json_encode($c['extra'], JSON_UNESCAPED_UNICODE) : null,
                        ...FormChoice::labelColumns($c['label'], $c['labels'])];
                }
                foreach (DB::table('form_choices')->where('form_version_id', $version->id)->orderBy('id')->get() as $c) {
                    $fromFile = str_ends_with(strtolower($c->list_name), '.csv');
                    if ($parsed && ! $fromFile) {
                        continue; // relu du XLSForm
                    }
                    $labels = json_decode((string) $c->labels, true) ?: null;
                    // Langue inconnue hors CSV : libellé de la langue par défaut seulement, traduction laissée vide.
                    $columns = $labels || $fromFile ? FormChoice::labelColumns($c->label, $labels)
                        : ['label_fr' => $english ? null : $c->label, 'label_en' => $english ? $c->label : null];
                    $rows[] = ['list_name' => $c->list_name, 'name' => $c->name, 'label' => $c->label, 'extra' => $c->extra, ...$columns];
                }
                DB::table('form_choices')->where('form_version_id', $version->id)->delete();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('form_choices')->insert(array_map(fn ($r) => ['form_version_id' => $version->id] + $r, $chunk));
                }
            });
        }

        Schema::table('form_choices', function (Blueprint $table) {
            $table->dropColumn(['label', 'labels']);
        });
    }

    public function down(): void
    {
        Schema::table('form_choices', function (Blueprint $table) {
            $table->text('label')->nullable()->after('name');
            $table->json('labels')->nullable()->after('label');
        });
        DB::table('form_choices')->orderBy('id')->each(function ($c) {
            DB::table('form_choices')->where('id', $c->id)->update([
                'label' => $c->label_fr ?? $c->label_en,
                'labels' => json_encode(array_filter(['french (fr)' => $c->label_fr, 'english (en)' => $c->label_en], fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE),
            ]);
        });
        Schema::table('form_choices', function (Blueprint $table) {
            $table->dropColumn(['label_fr', 'label_en']);
        });
    }

    /**
     * Choix du XLSForm de la version. Le chemin enregistré peut pointer vers une release supprimée : le fichier est
     * aussi cherché par son nom dans les dossiers actuels, et n'est retenu que s'il s'agit de la même version.
     *
     * @return list<array<string, mixed>>
     */
    private function parsedChoices(FormVersion $version): array
    {
        if (! $version->file_path) {
            return [];
        }
        $name = basename(str_replace('\\', '/', $version->file_path));
        $paths = [$version->file_path, storage_path('app/private/dictionaries/'.$name), rtrim((string) config('gavi.settings_path'), '/\\').'/'.$name];
        foreach (array_filter($paths, 'is_file') as $path) {
            try {
                $parsed = (new XlsFormParser)->parseFile($path);
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            if ((string) ($parsed['settings']['form_id'] ?? '') === $version->form_id && (string) ($parsed['settings']['version'] ?? '') === $version->version) {
                return $parsed['choices'];
            }
        }

        return [];
    }
};
