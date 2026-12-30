<?php

namespace App\Models;

use App\Services\Export\ExportPackager;
use App\Services\Export\RosterExporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Export généré (administrateur) : base brute, base nettoyée, paquet d'archivage ou copie SQL chiffrée.
 * Fichier ZIP avec manifeste (empreintes SHA-256 de chaque fichier) ; empreinte du ZIP conservée ici.
 */
class DataExport extends Model
{
    public const TYPE_RAW = 'brute';

    public const TYPE_CLEAN = 'nettoyee';

    public const TYPE_ARCHIVE = 'archive';

    public const TYPE_SQL = 'sql';

    /** Un roster seul (colonnes de la requête Access correspondante), données corrigées ou brutes. */
    public const TYPE_ROSTER = 'roster';

    public const TYPES = [
        self::TYPE_RAW => 'Base brute (données source ODK)',
        self::TYPE_CLEAN => 'Base nettoyée (corrections validées appliquées)',
        self::TYPE_ARCHIVE => 'Paquet d\'archivage complet',
        self::TYPE_SQL => 'Copie complète de la base de données (SQL chiffré)',
        self::TYPE_ROSTER => 'Export par roster',
    ];

    /** Langue des libellés affichés à côté des codes ODK. */
    public const LANGUAGES = ['fr' => 'Français', 'en' => 'Anglais'];

    public const STATUS_PENDING = 'en_attente';

    public const STATUS_RUNNING = 'en_cours';

    public const STATUS_DONE = 'pret';

    public const STATUS_FAILED = 'echec';

    public const STATUS_EXPIRED = 'expire';

    public const STATUSES = [
        self::STATUS_PENDING => ['En attente', 'secondary'],
        self::STATUS_RUNNING => ['En cours', 'warning'],
        self::STATUS_DONE => ['Prêt', 'success'],
        self::STATUS_FAILED => ['Échec', 'danger'],
        self::STATUS_EXPIRED => ['Expiré (fichier supprimé)', 'light'],
    ];

    /** Durée de conservation des fichiers générés. */
    public const RETENTION_DAYS = 7;

    protected $fillable = [
        'type', 'options', 'status', 'file_path', 'file_name', 'file_size', 'sha256', 'manifest', 'error', 'requested_by',
        'started_at', 'finished_at', 'expires_at', 'download_count',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'manifest' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** Bases brute / nettoyée : noms de colonnes précédés du chemin des groupes (option d'ODK Central, désactivée par défaut). */
    public function groupPaths(): bool
    {
        return (bool) ($this->options['group_paths'] ?? false);
    }

    /** Langue par défaut : français ; anglais pour les rosters, comme la base Access. */
    public static function defaultLanguage(string $type): string
    {
        return $type === self::TYPE_ROSTER ? RosterExporter::LABEL_LANGUAGE : 'fr';
    }

    /** Langue des libellés affichés à côté des codes ODK : « fr » ou « en ». */
    public function language(): string
    {
        $language = $this->options['language'] ?? null;

        return isset(self::LANGUAGES[$language]) ? $language : self::defaultLanguage($this->type);
    }

    /** Contenu des colonnes de choix ; null pour les exports antérieurs à cette option et la copie SQL. */
    public function choicesLabel(): ?string
    {
        return isset($this->options['language']) ? 'Codes ODK + libellés en '.lcfirst(self::LANGUAGES[$this->language()]) : null;
    }

    /** Le type comprend-il une base brute ou nettoyée (donc l'option des noms de groupes) ? */
    public static function hasBase(string $type): bool
    {
        return in_array($type, [self::TYPE_RAW, self::TYPE_CLEAN, self::TYPE_ARCHIVE], true);
    }

    /** Roster exporté (nom de la requête Access : qryHH, qryHHCG…), pour un export par roster. */
    public function roster(): ?string
    {
        return $this->options['roster'] ?? null;
    }

    /** Base d'un export par roster : « nettoyee » (données corrigées) ou « brute » (données ODK non corrigées). */
    public function rosterBase(): string
    {
        return ($this->options['base'] ?? null) === 'brute' ? 'brute' : 'nettoyee';
    }

    public function typeLabel(): string
    {
        if ($this->type === self::TYPE_ROSTER && $this->roster() === RosterExporter::ALL) {
            return 'Tous les rosters ('.implode(', ', array_keys(RosterExporter::rosters())).')';
        }
        if ($this->type === self::TYPE_ROSTER) {
            return (RosterExporter::rosters()[$this->roster()]['label'] ?? 'Roster').' ('.$this->roster().')';
        }

        return self::TYPES[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status][0] ?? $this->status;
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status][1] ?? 'secondary';
    }

    /**
     * Emplacement actuel du fichier : retrouvé par son nom dans le dossier des exports. Le chemin absolu enregistré
     * pointe vers la release du moment de la génération, supprimée après quelques déploiements.
     */
    public function path(): ?string
    {
        if ($this->file_name) {
            $path = ExportPackager::directory().DIRECTORY_SEPARATOR.basename($this->file_name);
            if (is_file($path)) {
                return $path;
            }
        }

        return $this->file_path && is_file($this->file_path) ? $this->file_path : null;
    }

    public function isDownloadable(): bool
    {
        return $this->status === self::STATUS_DONE && $this->path() !== null;
    }

    /** Marqué prêt mais fichier introuvable sur le serveur : à regénérer. */
    public function isMissing(): bool
    {
        return $this->status === self::STATUS_DONE && $this->path() === null;
    }

    /** En attente depuis plus de 5 minutes : la file de traitement en arrière-plan ne tourne probablement pas. */
    public function isStuck(): bool
    {
        return $this->status === self::STATUS_PENDING && $this->created_at?->lt(now()->subMinutes(5));
    }
}
