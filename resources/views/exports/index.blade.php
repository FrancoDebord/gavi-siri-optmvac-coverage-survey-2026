<x-layouts.app title="Exports des bases" page="exports">
    <x-page-header title="Exports des bases de données" subtitle="Réservé à l'administrateur. Chaque fichier est un ZIP avec un manifeste (empreinte SHA-256 et nombre de lignes de chaque fichier). Demandes et téléchargements tracés au journal d'audit ; fichiers supprimés après {{ \App\Models\DataExport::RETENTION_DAYS }} jours." />

    @if ($exports->getCollection()->contains(fn ($e) => in_array($e->status, ['en_attente', 'en_cours'], true)))
        <meta http-equiv="refresh" content="10">
    @endif

    @foreach ($missingLabels as $language => $count)
        <div class="alert alert-warning py-2 small"><i class="bi bi-exclamation-triangle me-1"></i>{{ $count }} choix sans libellé en {{ lcfirst(\App\Models\DataExport::LANGUAGES[$language]) }} : leur colonne de libellé sera vide dans les exports. Rechargez le XLSForm depuis <a href="{{ route('dictionary.index') }}">le dictionnaire</a>.</div>
    @endforeach

    <div class="row g-3 mb-3">
        @foreach ([
            \App\Models\DataExport::TYPE_RAW => ['database', 'Chaque soumission telle que reçue d\'ODK, y compris les soumissions exclues. Format de l\'export CSV d\'ODK Central, avec les libellés à côté des codes : une table par niveau (ménages, puis chaque repeat), toutes les variables du dictionnaire.'],
            \App\Models\DataExport::TYPE_CLEAN => ['database-check', 'Source + corrections validées, doublons exclus. Même format ODK Central que la base brute, avec le registre des corrections.'],
            \App\Models\DataExport::TYPE_ARCHIVE => ['archive', 'Base brute, base nettoyée, registre des corrections, queries et historique, observations, dictionnaire : le paquet à archiver.'],
        ] as $type => [$icon, $text])
            <div class="col-md-4">
                <form method="POST" action="{{ route('exports.store') }}" class="card h-100">
                    @csrf
                    <input type="hidden" name="type" value="{{ $type }}">
                    <div class="card-body">
                        <h2 class="h6"><i class="bi bi-{{ $icon }} me-1"></i>{{ \App\Models\DataExport::TYPES[$type] }}</h2>
                        <p class="small text-muted">{{ $text }}</p>
                        <div class="form-check small mb-0">
                            <input class="form-check-input" type="checkbox" name="group_paths" value="1" id="group_paths_{{ $type }}">
                            <label class="form-check-label" for="group_paths_{{ $type }}">Garder les noms de groupes dans les colonnes <span class="text-muted">(ex. section2-cg-cg_consent-firstname au lieu de firstname)</span></label>
                        </div>
                        <label class="form-label small mt-2 mb-0" for="language_{{ $type }}">Codes ODK + libellés en</label>
                        <select name="language" id="language_{{ $type }}" class="form-select form-select-sm">
                            @foreach (\App\Models\DataExport::LANGUAGES as $code => $label)<option value="{{ $code }}" @selected($code === \App\Models\DataExport::defaultLanguage($type))>{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div class="card-footer bg-transparent"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-gear-wide-connected me-1"></i>Générer</button></div>
                </form>
            </div>
        @endforeach
    </div>

    <form method="POST" action="{{ route('exports.store') }}" class="card mb-3">
        @csrf
        <input type="hidden" name="type" value="{{ \App\Models\DataExport::TYPE_ROSTER }}">
        <div class="card-header d-flex align-items-center gap-2">
            <span class="flex-grow-1"><i class="bi bi-table me-1"></i>Export des données par Roster</span>
            <button name="roster" value="{{ \App\Services\Export\RosterExporter::ALL }}" class="btn btn-sm btn-primary text-nowrap"><i class="bi bi-file-earmark-zip me-1"></i>Tous les rosters en un ZIP</button>
        </div>
        <div class="card-body">
            <p class="small text-muted mb-2">Un fichier CSV par roster, avec les colonnes des requêtes de la base Access de traitement, dans le même ordre, plus les libellés des choix. Identifiants HHID (ménage), CGID (caregiver) et CHID (enfant) : KEY d'ODK Central.</p>
            <div class="mb-3">
                @foreach (\App\Services\Export\RosterExporter::BASES as $base => $label)
                    <div class="form-check form-check-inline small">
                        <input class="form-check-input" type="radio" name="base" value="{{ $base }}" id="roster_base_{{ $base }}" @checked($base === 'nettoyee')>
                        <label class="form-check-label" for="roster_base_{{ $base }}">{{ $label }}</label>
                    </div>
                @endforeach
                <div class="form-text">Données corrigées : corrections validées appliquées, doublons exclus. Données brutes : soumissions telles que reçues d'ODK, sans correction.</div>
            </div>
            <div class="mb-3">
                <div class="small fw-semibold">Codes ODK + libellés en</div>
                @foreach (\App\Models\DataExport::LANGUAGES as $code => $label)
                    <div class="form-check form-check-inline small">
                        <input class="form-check-input" type="radio" name="language" value="{{ $code }}" id="roster_language_{{ $code }}" @checked($code === \App\Models\DataExport::defaultLanguage(\App\Models\DataExport::TYPE_ROSTER))>
                        <label class="form-check-label" for="roster_language_{{ $code }}">{{ $label }}</label>
                    </div>
                @endforeach
                <div class="form-text">Chaque code est suivi de son libellé : colonnes ZS, Comm, Arron, Vill, SurveyStatus, CGRelHH et CGRelCH de la base Access, et une colonne ajoutée pour les autres questions à choix (ex. child_sex, child_sex_en).</div>
            </div>
            <div class="list-group">
                @foreach (\App\Services\Export\RosterExporter::rosters() as $roster => $info)
                    <div class="list-group-item d-flex align-items-center gap-3">
                        <div class="flex-grow-1">
                            <div class="fw-semibold small">{{ $info['label'] }} <code class="ms-1">{{ $roster }}</code></div>
                            <div class="small text-muted">{{ $info['description'] }} · {{ count(\App\Services\Export\RosterExporter::columns($roster)) }} colonnes + libellés</div>
                        </div>
                        <button name="roster" value="{{ $roster }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-gear-wide-connected me-1"></i>Générer</button>
                    </div>
                @endforeach
            </div>
        </div>
    </form>

    <form method="POST" action="{{ route('exports.store') }}" class="card mb-3 border-danger-subtle">
        @csrf
        <input type="hidden" name="type" value="{{ \App\Models\DataExport::TYPE_SQL }}">
        <div class="card-body">
            <h2 class="h6"><i class="bi bi-shield-lock me-1"></i>{{ \App\Models\DataExport::TYPES[\App\Models\DataExport::TYPE_SQL] }}</h2>
            <p class="small text-muted">Structure et données de toutes les tables (hors cache et sessions), dans un ZIP chiffré AES-256. Le mot de passe de chiffrement n'est pas conservé : notez-le et transmettez-le séparément du fichier.</p>
            @if ($errors->any())<div class="alert alert-danger py-2 small">{{ $errors->first() }}</div>@endif
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label small mb-0" for="zip_password">Mot de passe de chiffrement (12 caractères min.)</label>
                    <input id="zip_password" type="password" name="zip_password" class="form-control form-control-sm" minlength="12" autocomplete="new-password" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small mb-0" for="zip_password_confirmation">Confirmation</label>
                    <input id="zip_password_confirmation" type="password" name="zip_password_confirmation" class="form-control form-control-sm" minlength="12" autocomplete="new-password" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small mb-0" for="account_password">Votre mot de passe (signature)</label>
                    <input id="account_password" type="password" name="account_password" class="form-control form-control-sm" autocomplete="current-password" required>
                </div>
            </div>
        </div>
        <div class="card-footer bg-transparent text-end"><button class="btn btn-sm btn-danger"><i class="bi bi-lock me-1"></i>Générer la copie chiffrée</button></div>
    </form>

    <div class="card" id="exports-generes">
        <div class="card-header">Exports générés <span class="text-muted small">({{ $exports->total() }})</span></div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead class="table-light"><tr><th>Réf.</th><th>Type</th><th>Demandé</th><th>Statut</th><th>Fichier</th><th>SHA-256 du ZIP</th><th>Expire</th><th></th></tr></thead>
                <tbody>
                @forelse ($exports as $export)
                    <tr>
                        <td class="text-muted">EXP-{{ str_pad((string) $export->id, 6, '0', STR_PAD_LEFT) }}</td>
                        <td>{{ $export->typeLabel() }}@if (\App\Models\DataExport::hasBase($export->type))<div class="text-muted">{{ $export->groupPaths() ? 'Avec noms de groupes' : 'Sans noms de groupes' }}</div>@endif @if ($export->type === \App\Models\DataExport::TYPE_ROSTER)<div class="text-muted">{{ \App\Services\Export\RosterExporter::BASES[$export->rosterBase()] }}</div>@endif @if ($export->choicesLabel())<div class="text-muted">{{ $export->choicesLabel() }}</div>@endif</td>
                        <td class="text-nowrap">{{ $export->requester?->name ?? '—' }}<div class="text-muted">{{ $export->created_at->format('d/m/Y H:i') }}</div></td>
                        <td>
                            <span class="badge text-bg-{{ $export->statusColor() }}">{{ $export->statusLabel() }}</span>
                            @if ($export->error)<div class="text-danger">{{ \Illuminate\Support\Str::limit($export->error, 120) }}</div>@endif
                            @if ($export->isMissing())<div class="text-danger">Fichier introuvable sur le serveur : relancez la génération.</div>@endif
                            @if ($export->isStuck())<div class="text-warning-emphasis">En attente depuis {{ $export->created_at->diffForHumans(null, true) }} : le traitement en arrière-plan (worker de la file) ne semble pas tourner.</div>@endif
                        </td>
                        <td>@if ($export->file_name){{ $export->file_name }}<div class="text-muted">{{ number_format(($export->file_size ?? 0) / 1048576, 1, ',', ' ') }} Mo · {{ collect($export->manifest['fichiers'] ?? [])->count() }} fichier(s) · {{ $export->download_count }} téléchargement(s)</div>@else — @endif</td>
                        <td><code class="small text-break">{{ $export->sha256 ?? '—' }}</code></td>
                        <td class="text-nowrap">{{ $export->expires_at?->format('d/m/Y') ?? '—' }}</td>
                        <td class="text-nowrap">@if ($export->isDownloadable())<a href="{{ route('exports.download', $export) }}" class="btn btn-sm btn-primary"><i class="bi bi-download me-1"></i>Télécharger</a>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-4">Aucun export.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($exports->hasPages())<div class="card-footer">{{ $exports->links() }}</div>@endif
    </div>
</x-layouts.app>
