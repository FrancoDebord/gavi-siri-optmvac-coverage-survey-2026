<?php

namespace App\Services\Dictionary;

use App\Models\FormChoice;
use App\Models\FormVariable;
use App\Models\FormVersion;
use Illuminate\Support\Facades\DB;

/**
 * Enregistre un dictionnaire parsé en base (versionné par form_id + version)
 * et l'active. Les listes « select_one_from_file » sont complétées à partir
 * des CSV présents dans le dossier de paramètres (l1.csv, village.csv…). Seuls les
 * choix du pays de l'enquête sont gardés (CountryChoices).
 */
class DictionaryLoader
{
    public function __construct(private readonly XlsFormParser $parser) {}

    public function loadFile(string $path, string $source = 'file', ?int $dataSourceId = null): FormVersion
    {
        return $this->store($this->parser->parseFile($path), $source, $path, $dataSourceId);
    }

    public function loadKoboContent(array $content, ?int $dataSourceId = null): FormVersion
    {
        return $this->store($this->parser->parseKoboContent($content), 'api', null, $dataSourceId);
    }

    /**
     * @param  array{settings: array, variables: list<array>, choices: list<array>}  $parsed
     */
    public function store(array $parsed, string $source, ?string $filePath = null, ?int $dataSourceId = null): FormVersion
    {
        $settings = $parsed['settings'];
        $formId = (string) ($settings['form_id'] ?? $settings['id_string'] ?? 'formulaire');
        $version = (string) ($settings['version'] ?? now()->format('YmdHis'));

        $formVersion = DB::transaction(function () use ($parsed, $settings, $formId, $version, $source, $filePath, $dataSourceId) {
            $formVersion = FormVersion::updateOrCreate(
                ['form_id' => $formId, 'version' => $version],
                [
                    'title' => $settings['form_title'] ?? $settings['title'] ?? $formId,
                    'default_language' => $settings['default_language'] ?? null,
                    'source' => $source,
                    'file_path' => $filePath,
                    'data_source_id' => $dataSourceId,
                    'settings' => $settings,
                    'variables_count' => count(array_filter($parsed['variables'], fn ($v) => ! str_contains($v['base_type'], 'group') && ! str_contains($v['base_type'], 'repeat'))),
                ],
            );

            $formVersion->variables()->delete();
            $formVersion->choices()->delete();

            $now = now();
            foreach (array_chunk($parsed['variables'], 200) as $chunk) {
                FormVariable::insert(array_map(fn ($v) => $v + [
                    'form_version_id' => $formVersion->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            $choices = CountryChoices::filter(
                array_merge($parsed['choices'], $this->choicesFromFiles($parsed['variables'])),
                config('gavi.country'),
                array_values(array_unique(array_filter(array_column($parsed['variables'], 'list_name')))),
            );
            foreach (array_chunk($choices, 500) as $chunk) {
                FormChoice::insert(array_map(fn ($c) => [
                    'form_version_id' => $formVersion->id,
                    'list_name' => $c['list_name'],
                    'name' => $c['name'],
                    ...FormChoice::labelColumns($c['label'], $c['labels'] ?? null),
                    'extra' => isset($c['extra']) ? json_encode($c['extra'], JSON_UNESCAPED_UNICODE) : null,
                ], $chunk));
            }

            return $formVersion;
        });

        $formVersion->activate();
        Dictionary::flush();

        return $formVersion;
    }

    /**
     * Charge les choix des « select_*_from_file » depuis les CSV du dossier de paramètres. Un CSV peut donner ses
     * traductions dans des colonnes « label::French (fr) » / « label::English (en) » ou « label_fr » / « label_en ».
     *
     * @return list<array<string, mixed>>
     */
    private function choicesFromFiles(array $variables): array
    {
        $files = collect($variables)
            ->filter(fn ($v) => str_ends_with($v['base_type'], '_from_file') && $v['list_name'])
            ->pluck('list_name')
            ->unique();

        $choices = [];
        foreach ($files as $file) {
            $path = rtrim(config('gavi.settings_path'), '/\\').DIRECTORY_SEPARATOR.$file;
            if (! is_file($path)) {
                continue;
            }
            foreach (CsvReader::read($path) as $row) {
                if (! isset($row['name']) || $row['name'] === '') {
                    continue;
                }
                $labels = [];
                foreach ($row as $key => $value) {
                    if (preg_match('/^label(?:\s*::\s*|_)(.+)$/i', (string) $key, $m)) {
                        $labels[$m[1]] = $value;
                        unset($row[$key]);
                    }
                }
                $choices[] = [
                    'list_name' => $file,
                    'name' => (string) $row['name'],
                    'label' => $row['label'] ?? null,
                    'labels' => $labels ?: null,
                    'extra' => array_diff_key($row, ['name' => 1, 'label' => 1]) ?: null,
                ];
            }
        }

        return $choices;
    }
}
