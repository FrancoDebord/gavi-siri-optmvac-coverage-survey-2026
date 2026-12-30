<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Choix (modalité) d'une liste du formulaire : code, libellé français, libellé anglais. */
class FormChoice extends Model
{
    public $timestamps = false;

    protected $fillable = ['form_version_id', 'list_name', 'name', 'label_fr', 'label_en', 'extra'];

    protected function casts(): array
    {
        return ['extra' => 'array'];
    }

    /**
     * Colonnes label_fr et label_en d'un choix, d'après ses libellés par langue (« french (fr) » => …, « en » => …).
     * Sans libellé par langue (noms de lieux ou d'agents des CSV), le libellé unique vaut pour les deux ; une
     * traduction manquante reste vide.
     *
     * @param  array<string, mixed>|null  $labels
     * @return array{label_fr: ?string, label_en: ?string}
     */
    public static function labelColumns(?string $label, ?array $labels): array
    {
        $columns = ['label_fr' => null, 'label_en' => null];
        foreach ($labels ?? [] as $language => $text) {
            $column = match (true) {
                (bool) preg_match('/^(french|fran[cç]ais|fr)\b|\(fr\)/iu', (string) $language) => 'label_fr',
                (bool) preg_match('/^(english|anglais|en)\b|\(en\)/iu', (string) $language) => 'label_en',
                default => null,
            };
            if ($column && $text !== null && $text !== '') {
                $columns[$column] ??= (string) $text;
            }
        }

        return array_filter($columns, fn ($v) => $v !== null) ? $columns : ['label_fr' => $label, 'label_en' => $label];
    }
}
