<?php

namespace App\Models;

use App\Models\Concerns\HasGeographicScope;
use App\Services\Dictionary\Dictionary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Query de données (valeur suspecte à corriger ou confirmer), selon un cycle conforme aux BPC/GCP :
 * Ouverte → Assignée → Réponse (correction proposée, valeur confirmée) → Validation par le data manager → Fermée.
 * Les observations de supervision (paradonnées) partagent la table mais sont exclues par le scope global « kind »
 * (voir SupervisionObservation).
 */
class DataQuery extends Model
{
    use HasFactory, HasGeographicScope {
        scopeVisibleTo as geographicVisibleTo;
    }

    public const KIND = 'query';

    protected static function booted(): void
    {
        $kind = static::KIND;
        static::addGlobalScope('kind', fn (Builder $query) => $query->where($query->qualifyColumn('kind'), $kind));
        static::creating(fn (self $model) => $model->kind ??= $kind);
    }

    public const STATUS_OPEN = 'ouverte';

    public const STATUS_SENT = 'envoyee';

    public const STATUS_JUSTIFIED = 'justifiee';

    public const STATUS_CORRECTED = 'corrigee';

    public const STATUS_VALIDATED = 'validee';

    /** Réponse vérifiée et validée par le superviseur : en attente de la validation finale (administrateur). */
    public const STATUS_SUPERVISED = 'validee_superviseur';

    /** La donnée ne peut être ni corrigée ni confirmée (ménage injoignable, carnet perdu…). */
    public const STATUS_UNRESOLVABLE = 'irresoluble';

    public const STATUSES = [
        self::STATUS_OPEN => 'Ouverte',
        self::STATUS_SENT => 'Assignée',
        self::STATUS_JUSTIFIED => 'Valeur confirmée – en attente de validation',
        self::STATUS_CORRECTED => 'Correction proposée – en attente de validation',
        self::STATUS_SUPERVISED => 'Validée par le superviseur – en attente de la validation finale',
        self::STATUS_VALIDATED => 'Fermée (validée)',
        self::STATUS_UNRESOLVABLE => 'Irrésoluble (fermée)',
    ];

    public const STATUS_COLORS = [
        self::STATUS_OPEN => 'danger',
        self::STATUS_SENT => 'warning',
        self::STATUS_JUSTIFIED => 'secondary',
        self::STATUS_CORRECTED => 'dark',
        self::STATUS_SUPERVISED => 'info',
        self::STATUS_VALIDATED => 'success',
        self::STATUS_UNRESOLVABLE => 'irresoluble',
    ];

    /**
     * Transitions autorisées du cycle de vie (l'affectation fait passer Ouverte ↔ Assignée, voir QueryWorkflow::assign).
     * Réponse du binôme : Ouverte/Assignée → Valeur confirmée / Correction proposée.
     * Vérification du superviseur : réponse → Validée par le superviseur, ou rejet → Ouverte (retour au binôme).
     * Validation finale (administrateur, data manager) : → Fermée, ou rejet → Ouverte. Ils peuvent aussi valider
     * directement une réponse. Irrésoluble : décision de l'administrateur / data manager. Réouverture possible.
     */
    public const TRANSITIONS = [
        self::STATUS_OPEN => [self::STATUS_JUSTIFIED, self::STATUS_CORRECTED, self::STATUS_UNRESOLVABLE],
        self::STATUS_SENT => [self::STATUS_JUSTIFIED, self::STATUS_CORRECTED, self::STATUS_UNRESOLVABLE],
        self::STATUS_JUSTIFIED => [self::STATUS_SUPERVISED, self::STATUS_VALIDATED, self::STATUS_OPEN],
        self::STATUS_CORRECTED => [self::STATUS_SUPERVISED, self::STATUS_VALIDATED, self::STATUS_OPEN],
        self::STATUS_SUPERVISED => [self::STATUS_VALIDATED, self::STATUS_OPEN],
        self::STATUS_VALIDATED => [self::STATUS_OPEN],
        self::STATUS_UNRESOLVABLE => [self::STATUS_OPEN],
    ];

    /** En attente de la validation finale (administrateur, data manager). */
    public const AWAITING_FINAL = [self::STATUS_SUPERVISED];

    /** Réponse de l'assigné (à valider). */
    public const RESPONSES = [self::STATUS_JUSTIFIED, self::STATUS_CORRECTED];

    /** Décisions réservées au data manager (permission « validate queries »). */
    public const DECISIONS = [self::STATUS_VALIDATED, self::STATUS_UNRESOLVABLE, self::STATUS_OPEN];

    /** Événement de fermeture définitive après validation finale (anomalie toujours détectée). */
    public const LOCKED_EVENT = "Validation finale : la correction est conservée telle quelle, mais l'anomalie est toujours détectée. "
        ."Query non résolue définitivement : elle ne revient plus au binôme et n'apparaît plus chez lui ; l'administrateur peut la rouvrir et la réassigner.";

    /** Statuts considérés comme « non résolus ». */
    public const UNRESOLVED = [self::STATUS_OPEN, self::STATUS_SENT];

    /** Statut de résolution simplifié (exports, filtres) : regroupement des statuts détaillés. */
    public const RESOLUTION_UNRESOLVED = 'non_resolu';

    public const RESOLUTION_PENDING = 'a_valider';

    public const RESOLUTION_SUPERVISED = 'valide_superviseur';

    public const RESOLUTION_RESOLVED = 'resolu';

    public const RESOLUTION_UNRESOLVABLE = 'irresoluble';

    public const RESOLUTIONS = [
        self::RESOLUTION_UNRESOLVED => ['label' => 'Non résolu', 'statuses' => [self::STATUS_OPEN, self::STATUS_SENT]],
        self::RESOLUTION_PENDING => ['label' => 'À vérifier (superviseur)', 'statuses' => [self::STATUS_JUSTIFIED, self::STATUS_CORRECTED]],
        self::RESOLUTION_SUPERVISED => ['label' => 'À valider (validation finale)', 'statuses' => [self::STATUS_SUPERVISED]],
        self::RESOLUTION_RESOLVED => ['label' => 'Résolu', 'statuses' => [self::STATUS_VALIDATED]],
        self::RESOLUTION_UNRESOLVABLE => ['label' => 'Irrésoluble', 'statuses' => [self::STATUS_UNRESOLVABLE]],
    ];

    protected $fillable = [
        'fingerprint', 'quality_rule_id', 'rule_code', 'label', 'severity', 'household_id', 'caregiver_id',
        'child_id', 'team_id', 'submission_uuid', 'household_code', 'health_zone_id', 'commune_id', 'village_id',
        'cluster_id', 'collector_id', 'collection_date', 'variable', 'variable_label', 'instance_path', 'odk_key', 'odk_parent_key', 'observed_value',
        'expected', 'message', 'suggestion', 'status', 'closes_as', 'kind', 'assigned_to', 'assigned_by', 'assigned_at', 'due_on',
        'responded_by', 'responded_at', 'supervised_by', 'supervised_at', 'validated_by', 'detected_at', 'last_detected_at',
        'suggested_value', 'suggested_source', 'suggested_note', 'suggested_by', 'suggested_at',
        'reviewer_id', 'review_assigned_by', 'review_assigned_at',
        'resolved_at', 'closed_at', 'locked_at', 'auto_closed', 'resolved_by_query_id', 'escalated_at', 'escalated_by',
    ];

    /** Observation de supervision envoyée dans les queries (cycle de résolution normal). */
    public function isEscalatedObservation(): bool
    {
        return $this->escalated_at !== null;
    }

    /**
     * Observation de paradonnées envoyée dans les queries (heure, durée, volume, délai d'envoi, GPS) : rien à corriger
     * dans le formulaire, le binôme répond par une explication (valeur confirmée).
     */
    public function isParadataObservation(): bool
    {
        return $this->isEscalatedObservation() && SupervisionObservation::isParadata($this->rule_code);
    }

    /** Administrateur ou data manager qui a envoyé l'observation dans les queries. */
    public function escalator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalated_by');
    }

    /** Query dont la correction proposée (en attente de validation) lève aussi l'erreur de celle-ci. */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'resolved_by_query_id')->withoutGlobalScopes();
    }

    /** Code lisible de la query, ex. Q-000123 (dérivé de l'identifiant, donc stable). */
    public static function codeFor(int $id): string
    {
        return 'Q-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /** Lien court à partager (ex. par WhatsApp) : ouverture soumise à la connexion et aux droits. */
    public function shareUrl(): string
    {
        return route('queries.short', $this->code);
    }

    /** Message WhatsApp prêt à envoyer : code, libellé, ménage, problème et lien. */
    public function whatsappUrl(): string
    {
        $text = implode("\n", array_filter([
            '*Query '.$this->code.'* · '.($this->label ?? $this->rule_code),
            $this->household_code ? 'Ménage '.$this->household_code : null,
            $this->message,
            $this->shareUrl(),
        ]));

        return 'https://wa.me/?text='.rawurlencode($text);
    }

    /** Identifiant à partir d'un code saisi (« Q-000123 », « q123 », « 123 »). */
    public static function idFromCode(string $code): ?int
    {
        return preg_match('/^\s*Q?-?0*(\d+)\s*$/i', $code, $m) ? (int) $m[1] : null;
    }

    /**
     * Recherche rapide : numéro de query (« Q-000123 », « Q123 », « 123 ») ou texte dans les colonnes données
     * (par défaut ID ménage et description de l'erreur).
     *
     * @param  list<string>  $columns
     */
    public function scopeSearch(Builder $query, ?string $term, array $columns = ['data_queries.household_code', 'data_queries.message']): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term, $columns) {
            if (($id = self::idFromCode($term)) !== null) {
                $q->orWhere('data_queries.id', $id);
            }
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', '%'.$term.'%');
            }
        });
    }

    /**
     * Queries d'un binôme : celles qui le désignent (team_id, ex. binôme du compte ODK qui a soumis la donnée), et
     * celles de ses agents qui ne désignent pas un autre binôme ; sans les non résolues définitivement.
     */
    public function scopeForTeam(Builder $query, Team $team): Builder
    {
        return $this->scopeShownToTeams($query->where(fn (Builder $q) => $q->where('data_queries.team_id', $team->id)
            ->orWhere(fn (Builder $own) => $own->whereNull('data_queries.team_id')
                ->whereIn('data_queries.collector_id', $team->collectors()->select('collectors.id')))));
    }

    /**
     * Validation finale définitive : la query ne revient plus d'elle-même (le moteur ne la rouvre pas). Fermée comme
     * irrésoluble (anomalie toujours détectée), elle est masquée aux binômes jusqu'à sa réouverture par l'administrateur.
     */
    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /** Non résolue définitivement après validation finale : masquée aux binômes. */
    public function isHiddenFromTeams(): bool
    {
        return $this->isLocked() && $this->status === self::STATUS_UNRESOLVABLE;
    }

    /** Queries montrées aux binômes : sans les non résolues définitivement (validation finale). */
    public function scopeShownToTeams(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('locked_at'))
            ->orWhere($this->qualifyColumn('status'), '!=', self::STATUS_UNRESOLVABLE));
    }

    /** Périmètre de l'utilisateur ; compte binôme : sans les queries non résolues définitivement. */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        $this->geographicVisibleTo($query, $user);

        return $user?->hasRole(User::ROLE_TEAM) ? $this->scopeShownToTeams($query) : $query;
    }

    /** Ménages concernés par un numéro de query saisi dans une recherche de soumissions (sinon aucun). */
    public static function householdIdForCode(?string $term): ?int
    {
        $id = self::idFromCode((string) $term);

        return $id !== null ? self::withoutGlobalScopes()->whereKey($id)->value('household_id') : null;
    }

    public static function resolutionOf(string $status): string
    {
        foreach (self::RESOLUTIONS as $key => $group) {
            if (in_array($status, $group['statuses'], true)) {
                return $key;
            }
        }

        return self::RESOLUTION_UNRESOLVED;
    }

    public function getCodeAttribute(): string
    {
        return self::codeFor($this->id);
    }

    public function resolution(): string
    {
        return self::resolutionOf($this->status);
    }

    /**
     * Valeurs observées lisibles, une par question (« var = valeur ; var2 = valeur ») : libellé de la question et
     * libellé du choix. Null quand la valeur observée n'a pas cette forme.
     *
     * @return list<array{variable: string, label: string, value: string}>|null
     */
    public function observedLines(): ?array
    {
        if ($this->observed_value === null || ! str_contains($this->observed_value, ' = ')) {
            return null;
        }
        $dictionary = Dictionary::current();
        $lines = [];
        foreach (explode(' ; ', $this->observed_value) as $part) {
            if (! preg_match('/^(\w+) = (.*)$/s', $part, $m) || ! ($definition = $dictionary->variable($m[1]))) {
                return null;
            }
            $label = trim(preg_replace('/\s+/', ' ', strip_tags((string) $definition['label'])));
            $value = $m[2] === '∅' ? null : $m[2];
            $lines[] = ['variable' => $m[1], 'label' => Str::limit($label !== '' ? $label : $m[1], 110), 'value' => DataCorrection::displayFor($m[1], $value)];
        }

        return $lines;
    }

    /** Valeur attendue à afficher : jamais une expression de règle (« Condition fausse : ${…} and … »). */
    public function expectedForDisplay(): ?string
    {
        return $this->expected === null || str_starts_with($this->expected, 'Condition fausse') ? null : $this->expected;
    }

    public function resolutionLabel(): string
    {
        return self::RESOLUTIONS[$this->resolution()]['label'];
    }

    protected function casts(): array
    {
        return [
            'collection_date' => 'date',
            'detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'locked_at' => 'datetime',
            'assigned_at' => 'datetime',
            'suggested_at' => 'datetime',
            'review_assigned_at' => 'datetime',
            'responded_at' => 'datetime',
            'supervised_at' => 'datetime',
            'due_on' => 'date',
            'auto_closed' => 'boolean',
            'escalated_at' => 'datetime',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(QualityRule::class, 'quality_rule_id');
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class)->withoutGlobalScope('included');
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }

    /** Superviseur qui a vérifié et validé la réponse (première étape). */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervised_by');
    }

    /** Binôme concerné en plus de celui de l'agent sélectionné (ex. binôme du compte ODK). */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function healthZone(): BelongsTo
    {
        return $this->belongsTo(HealthZone::class);
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function village(): BelongsTo
    {
        return $this->belongsTo(Village::class);
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** Sources de la valeur suggérée : lue sur la photo par une personne, ou par lecture automatique (IA). */
    /** Valeur suggérée déduite par la règle elle-même (ex. village d'après l'identifiant ménage). */
    public const SUGGESTION_RULE = 'regle';

    public const SUGGESTION_SOURCES = ['photo' => 'lue sur la photo', 'ia' => 'lue par l\'IA, à vérifier', self::SUGGESTION_RULE => 'déduite par le contrôle'];

    public function suggester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suggested_by');
    }

    /** Personne à qui la validation est confiée (superviseur, validateur). */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /** Échéance dépassée pour une query non résolue. */
    public function isOverdue(): bool
    {
        return $this->due_on !== null && ! $this->isResolved() && $this->due_on->lt(today());
    }

    public function events(): HasMany
    {
        return $this->hasMany(QueryEvent::class, 'data_query_id')->latest('id');
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isResolved(): bool
    {
        return ! in_array($this->status, self::UNRESOLVED, true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusColor(): string
    {
        return self::STATUS_COLORS[$this->status] ?? 'secondary';
    }
}
