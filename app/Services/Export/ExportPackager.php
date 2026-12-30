<?php

namespace App\Services\Export;

use App\Models\DataCorrection;
use App\Models\DataExport;
use App\Services\Dictionary\Dictionary;
use App\Support\AppVersion;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Construit le fichier d'un export : CSV (ou SQL) dans un ZIP, avec manifeste JSON (empreinte SHA-256 et nombre de
 * lignes de chaque fichier, version du formulaire et de l'application, auteur, date) et notice LISEZMOI.
 * La copie SQL est chiffrée en AES-256 avec le mot de passe saisi par l'administrateur (non conservé).
 */
class ExportPackager
{
    public static function directory(): string
    {
        return rtrim((string) (config('gavi.exports_path') ?: storage_path('app/private/exports')), '/\\');
    }

    public function build(DataExport $export, ?string $password = null): void
    {
        $work = self::directory().'/tmp-'.$export->id.'-'.Str::random(8);
        File::ensureDirectoryExists($work);
        $now = now();
        $stamp = $now->format('Ymd-His');
        $name = match ($export->type) {
            DataExport::TYPE_RAW => "base-brute-{$stamp}",
            DataExport::TYPE_CLEAN => "base-nettoyee-{$stamp}",
            DataExport::TYPE_ARCHIVE => "archive-donnees-{$stamp}",
            DataExport::TYPE_SQL => "copie-base-{$stamp}",
            DataExport::TYPE_ROSTER => "roster-{$export->roster()}-{$export->rosterBase()}-{$stamp}",
        };
        if ($language = $export->choiceLanguage()) {
            $name .= "-libelles-{$language}";
        }

        try {
            $exporter = (new DatasetExporter)->on($now)->withGroupPaths($export->groupPaths())->withChoiceLabels($language);
            $rosters = (new RosterExporter)->on($now)->withChoiceLabels($language);
            $files = match ($export->type) {
                DataExport::TYPE_RAW => self::prefix('', $exporter->writeBase($work, 'brute')),
                DataExport::TYPE_CLEAN => self::prefix('', $exporter->writeBase($work, 'nettoyee')) + $exporter->writeRegistry($work),
                DataExport::TYPE_ARCHIVE => self::prefix('base_brute/', $exporter->writeBase("{$work}/base_brute", 'brute'))
                    + self::prefix('base_nettoyee/', $exporter->writeBase("{$work}/base_nettoyee", 'nettoyee'))
                    + $exporter->writeRegistry($work) + $exporter->writeQueries($work) + $exporter->writeDictionary($work),
                DataExport::TYPE_SQL => $this->sql($work),
                DataExport::TYPE_ROSTER => $export->roster() === RosterExporter::ALL
                    ? $rosters->writeAll($work, $export->rosterBase())
                    : $rosters->write($work, $export->roster(), $export->rosterBase()),
            };

            $manifest = $this->manifest($export, $work, $files);
            file_put_contents("{$work}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            file_put_contents("{$work}/LISEZMOI.txt", $this->readme($export, $manifest));

            $zipPath = self::directory()."/{$name}.zip";
            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Impossible de créer le fichier ZIP.');
            }
            foreach ([...array_keys($files), 'manifest.json', 'LISEZMOI.txt'] as $file) {
                $zip->addFile("{$work}/{$file}", $file);
                if ($export->type === DataExport::TYPE_SQL) {
                    $zip->setEncryptionName($file, ZipArchive::EM_AES_256, (string) $password);
                }
            }
            $zip->close();

            $export->update([
                'status' => DataExport::STATUS_DONE,
                'file_path' => $zipPath,
                'file_name' => "{$name}.zip",
                'file_size' => filesize($zipPath),
                'sha256' => hash_file('sha256', $zipPath),
                'manifest' => $manifest,
                'finished_at' => now(),
                'expires_at' => now()->addDays(DataExport::RETENTION_DAYS),
            ]);
        } finally {
            File::deleteDirectory($work);
        }
    }

    private function sql(string $work): array
    {
        $counts = (new SqlDumper)->dump("{$work}/base.sql");

        return ['base.sql' => ['rows' => array_sum($counts), 'description' => count($counts).' tables : structure et données ('.collect($counts)->map(fn ($n, $t) => "{$t} {$n}")->implode(', ').')']];
    }

    private static function prefix(string $prefix, array $files): array
    {
        return collect($files)->mapWithKeys(fn ($info, $file) => [$prefix.$file => $info])->all();
    }

    private function manifest(DataExport $export, string $work, array $files): array
    {
        $revision = AppVersion::revision();

        return [
            'export' => $export->type === DataExport::TYPE_ROSTER ? 'Export par roster : '.$export->typeLabel() : $export->typeLabel(),
            'donnees' => $export->type === DataExport::TYPE_ROSTER ? RosterExporter::BASES[$export->rosterBase()] : null,
            'reference' => 'EXP-'.str_pad((string) $export->id, 6, '0', STR_PAD_LEFT),
            'genere_le' => now()->toIso8601String(),
            'genere_par' => $export->requester?->name,
            'application' => config('app.name'),
            'revision_application' => $revision,
            'version_formulaire' => Dictionary::current()->formVersion?->version,
            'noms_de_groupes_dans_les_colonnes' => DataExport::hasBase($export->type) ? $export->groupPaths() : null,
            'modalites' => $export->type === DataExport::TYPE_SQL ? null : DataExport::CHOICE_FORMATS[$export->choiceFormat()],
            'corrections_validees' => DataCorrection::where('status', DataCorrection::STATUS_VALIDATED)->count(),
            'chiffrement' => $export->type === DataExport::TYPE_SQL ? 'ZIP AES-256 (mot de passe communiqué séparément, non conservé par la plateforme)' : null,
            'fichiers' => collect($files)->map(fn ($info, $file) => [
                'fichier' => $file,
                'description' => $info['description'],
                'lignes' => $info['rows'],
                'octets' => filesize("{$work}/{$file}"),
                'sha256' => hash_file('sha256', "{$work}/{$file}"),
            ])->values()->all(),
        ];
    }

    private function readme(DataExport $export, array $manifest): string
    {
        if ($export->type === DataExport::TYPE_ROSTER) {
            return $this->rosterReadme($export, $manifest);
        }
        $lines = [
            $manifest['export'].' – '.$manifest['application'],
            str_repeat('=', 72),
            'Référence : '.$manifest['reference'].' · généré le '.$manifest['genere_le'].' par '.($manifest['genere_par'] ?? '—'),
            'Version du formulaire : '.($manifest['version_formulaire'] ?? '—').' · révision de l\'application : '.($manifest['revision_application'] ?? '—'),
            '',
            'Principes (bonnes pratiques cliniques / GCP) :',
            '- Les données d\'ODK ne sont jamais modifiées. La base brute reproduit chaque soumission telle que reçue,',
            '  y compris les soumissions exclues de la base nettoyée.',
            '- La base nettoyée applique à la source les corrections validées par le data manager, dans leur ordre de',
            '  validation ; les soumissions exclues (doublons) en sont écartées. Elle a exactement la même structure.',
            '- Le registre des corrections conserve, pour chaque correction, la valeur reçue d\'ODK, la valeur remplacée,',
            '  la nouvelle valeur, le motif, la source, l\'auteur, la décision et la signature électronique.',
            '- Les membres des repeats sont identifiés par leur KEY / PARENT_KEY ODK Central, repris dans les queries',
            '  et le registre des corrections.',
            '',
            'Format des bases brute et nettoyée : celui de l\'export CSV d\'ODK Central :',
            '- une table pour les ménages, une par repeat, liées par KEY / PARENT_KEY ;',
            '- toutes les variables du dictionnaire, dans l\'ordre du formulaire, notes et calculs compris ;',
            $export->groupPaths()
                ? '- nom de colonne = chemin des groupes séparés par « - » (ex. section2-cg-cg_consent-firstname, meta-instanceID) ;'
                : '- nom de colonne = nom de la variable, sans les groupes (option « Remove group names » de Central : firstname, instanceID) ;',
            '- géopoint en quatre colonnes (-Latitude, -Longitude, -Altitude, -Accuracy) ;',
            ...($export->choiceLanguage() === null
                ? ['- modalités des questions à choix : codes d\'ODK ; choix multiples dans une colonne, séparés par un espace ;']
                : ['- modalités des questions à choix : '.lcfirst(DataExport::CHOICE_FORMATS[$export->choiceFormat()]).', à la place des codes d\'ODK ; choix multiples dans',
                    '  une colonne, séparés par « ; » ; un code absent du dictionnaire est laissé tel quel ;']),
            '- colonnes système de Central : SubmissionDate, '.($export->groupPaths() ? 'meta-instanceID, meta-instanceName' : 'instanceID, instanceName').', KEY, SubmitterID,',
            '  SubmitterName, AttachmentsPresent, AttachmentsExpected, Status, ReviewState, DeviceID, Edits, FormVersion ;',
            '- CSV UTF-8 sans BOM, séparateur virgule, guillemets doubles si nécessaire.',
            'Autres fichiers : CSV UTF-8 (avec BOM), séparateur virgule, guillemets doubles, une ligne d\'en-tête.',
            'Intégrité : manifest.json donne l\'empreinte SHA-256 et le nombre de lignes de chaque fichier ;',
            'vérification, par exemple : sha256sum <fichier>.csv (Linux) ou certutil -hashfile <fichier>.csv SHA256 (Windows).',
            'Noms des tables : ceux de l\'export CSV d\'ODK Central préfixés de « app_brute_ » (base brute) ou',
            '« app_nettoyee_ » (base nettoyée) et de la date de l\'export : app_brute_AAAAMMJJ_<formulaire>.csv pour les ménages,',
            'app_brute_AAAAMMJJ_<formulaire>-<repeat>.csv pour chaque repeat (de même avec app_nettoyee_).',
            '',
            'Fichiers :',
        ];
        foreach ($manifest['fichiers'] as $file) {
            $lines[] = sprintf('- %s (%d lignes) : %s', $file['fichier'], $file['lignes'], $file['description']);
        }
        if ($export->type === DataExport::TYPE_SQL) {
            $lines[] = '';
            $lines[] = 'Restauration : importer base.sql dans une base MySQL vide (mysql < base.sql, ou phpMyAdmin).';
            $lines[] = 'Les tables au format ODK (odk_brut_*, odk_net_*) ne sont pas copiées : elles se recalculent depuis les';
            $lines[] = 'soumissions et le registre des corrections (php artisan gavi:odk-tables). L\'historique des versions reçues';
            $lines[] = '(odk_brut_versions) est copié.';
        }

        return implode("\r\n", $lines)."\r\n";
    }

    private function rosterReadme(DataExport $export, array $manifest): string
    {
        $lines = [
            $manifest['export'].' – '.$manifest['application'],
            str_repeat('=', 72),
            'Référence : '.$manifest['reference'].' · généré le '.$manifest['genere_le'].' par '.($manifest['genere_par'] ?? '—'),
            'Version du formulaire : '.($manifest['version_formulaire'] ?? '—').' · révision de l\'application : '.($manifest['revision_application'] ?? '—'),
            'Données : '.$manifest['donnees'],
            '',
            $export->rosterBase() === 'nettoyee'
                ? '- Données corrigées : corrections validées par le data manager appliquées, soumissions exclues (doublons) écartées.'
                : '- Données brutes : chaque soumission telle que reçue d\'ODK, soumissions exclues comprises, sans aucune correction.',
            $export->roster() === RosterExporter::ALL
                ? '- Un fichier par roster ; colonnes et ordre : ceux de la requête correspondante (qryHH, qryHHRoster…) de la base Access de traitement.'
                : '- Colonnes et ordre : ceux de la requête '.$export->roster().' de la base Access de traitement.',
            '- Identifiants : HHID = KEY ODK Central de la soumission (uuid:…), CGID = KEY du caregiver, CHID = KEY de l\'enfant ;',
            '  les rosters se relient par HHID, et les enfants à leur caregiver par CGID.',
            ...($export->choiceLanguage() === null
                ? ['- Colonnes de libellés (ZS, Comm, Arron, Vill, SurveyStatus, CGRelHH, CGRelCH) : libellé anglais du choix, comme dans',
                    '  la base Access ; les autres variables de choix sont exportées en codes. Choix multiples séparés par un espace.']
                : ['- Modalités : '.lcfirst(DataExport::CHOICE_FORMATS[$export->choiceFormat()]).' dans toutes les colonnes de choix ; choix multiples séparés par « ; ».',
                    '  Les variables qui ont leur colonne de libellés (l1/ZS, l2/Comm, l3/Arron, village/Vill, household_survey_status/SurveyStatus,',
                    '  cg_rel_hh/CGRelHH, caregiver_relationship_to_child/CGRelCH) gardent leur code. Un code hors dictionnaire est laissé tel quel.']),
            '- Colonnes sans variable dans le formulaire (reserved_name_for_field_list_labels_*) : laissées vides.',
            '- CSV UTF-8 (avec BOM), séparateur virgule, guillemets doubles, une ligne d\'en-tête.',
            'Intégrité : manifest.json donne l\'empreinte SHA-256 et le nombre de lignes de chaque fichier.',
            '',
            'Fichiers :',
        ];
        foreach ($manifest['fichiers'] as $file) {
            $lines[] = sprintf('- %s (%d lignes) : %s', $file['fichier'], $file['lignes'], $file['description']);
        }

        return implode("\r\n", $lines)."\r\n";
    }
}
