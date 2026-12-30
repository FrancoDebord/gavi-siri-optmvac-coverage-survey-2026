<?php

use App\Models\FormChoice;
use App\Services\Dictionary\Dictionary;
use App\Services\Dictionary\XlsFormParser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Traductions manquantes des choix : si le XLSForm d'une version était introuvable à la création de label_fr et
 * label_en, une seule langue a été remplie. Elles sont reprises de tout XLSForm du même formulaire présent dans les
 * dossiers actuels (dictionnaires chargés, réglages), le plus récent d'abord, pour un même choix : même liste, même
 * code et même libellé dans l'autre langue.
 */
return new class extends Migration
{
    public function up(): void
    {
        $forms = null;
        foreach (DB::table('form_versions')->get(['id', 'form_id']) as $version) {
            $rows = DB::table('form_choices')->where('form_version_id', $version->id)->where('list_name', 'not like', '%.csv')
                ->where(fn ($q) => $q->whereNull('label_en')->orWhereNull('label_fr')->orWhereColumn('label_en', 'label_fr'))->get();
            if ($rows->isEmpty()) {
                continue;
            }
            $forms ??= $this->forms();
            foreach ($rows as $row) {
                foreach ($forms[$version->form_id] ?? [] as $choices) {
                    $found = $choices[$row->list_name."\0".$row->name] ?? null;
                    if (! $found || $found['label_fr'] === null || $found['label_en'] === null) {
                        continue;
                    }
                    if ($this->same($row->label_fr, $found['label_fr']) || $this->same($row->label_en, $found['label_en'])) {
                        DB::table('form_choices')->where('id', $row->id)->update($found);
                        break;
                    }
                }
            }
        }
        Dictionary::flush();
    }

    public function down(): void {}

    /** @return array<string, list<array<string, array{label_fr: ?string, label_en: ?string}>>> form_id => choix de chaque fichier */
    private function forms(): array
    {
        $files = [
            ...(glob(storage_path('app/private/dictionaries').'/*.xls*') ?: []),
            ...(glob(rtrim((string) config('gavi.settings_path'), '/\\').'/*.xls*') ?: []),
        ];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $forms = [];
        foreach ($files as $file) {
            try {
                $parsed = (new XlsFormParser)->parseFile($file);
            } catch (Throwable) {
                continue; // autre classeur (codes villages…) ou fichier illisible
            }
            $choices = [];
            foreach ($parsed['choices'] as $c) {
                $choices[$c['list_name']."\0".$c['name']] = FormChoice::labelColumns($c['label'], $c['labels']);
            }
            $forms[(string) ($parsed['settings']['form_id'] ?? '')][] = $choices;
        }

        return $forms;
    }

    private function same(?string $a, ?string $b): bool
    {
        $clean = fn (?string $v) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $v)));

        return $a !== null && $b !== null && $clean($a) === $clean($b);
    }
};
