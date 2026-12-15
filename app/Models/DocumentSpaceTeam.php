<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Binôme d'un espace de factures et rapports hors enquête (autre projet) : nom et membres, saisis par le gestionnaire. */
class DocumentSpaceTeam extends Model
{
    protected $fillable = ['document_space_id', 'name', 'members'];

    public function space(): BelongsTo
    {
        return $this->belongsTo(DocumentSpace::class, 'document_space_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(AgentDocument::class, 'space_team_id');
    }

    /** @return list<string> */
    public function memberList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->members))));
    }

    /** Clé de rapprochement d'une personne (membre ou nom saisi) : minuscules, espaces réduits. */
    public static function personKey(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)));
    }

    /** Libellé proposé à l'agent : nom du binôme et membres. */
    public function label(): string
    {
        return $this->name.($this->members ? ' · '.implode(', ', $this->memberList()) : '');
    }
}
