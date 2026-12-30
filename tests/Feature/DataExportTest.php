<?php

namespace Tests\Feature;

use App\Models\DataCorrection;
use App\Models\DataExport;
use App\Models\DataQuery;
use App\Models\Household;
use App\Models\User;
use App\Models\Village;
use App\Services\Dictionary\Dictionary;
use App\Services\Export\DatasetExporter;
use App\Services\Export\RosterExporter;
use App\Services\Import\NormalizedSubmission;
use App\Services\Import\SubmissionProcessor;
use App\Services\Quality\QualityEngine;
use Database\Seeders\QualityRuleSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

/** Exclusion des doublons, exports des bases brute et nettoyée, paquet d'archivage, copie SQL chiffrée. */
class DataExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, QualityRuleSeeder::class]);
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        // uuid:1 et uuid:3 : même ménage enregistré deux fois (doublon) ; uuid:2 : autre ménage.
        foreach ([['uuid:1', 'TCH-SEB-01-001'], ['uuid:2', 'TCH-SEB-01-002'], ['uuid:3', 'TCH-SEB-01-001']] as [$uuid, $code]) {
            // uuid:1 : un caregiver et son enfant (repeats imbriqués).
            $repeats = $uuid === 'uuid:1' ? ['cg' => [['key' => null, 'data' => ['firstname' => 'Awa, "la mère"'], 'repeats' => [
                'smc_cov_hh_cg_child_2023' => [['key' => null, 'data' => [], 'repeats' => []]],
            ]]]] : [];
            (new SubmissionProcessor)->process(new NormalizedSubmission($uuid, [
                'today' => now()->toDateString(), 'l1' => '1', 'l2' => '1', 'l3' => '5', 'village' => '66', 'fieldworker' => '46',
                'household' => $code, 'household_survey_status' => '0', 'visit_num' => '1',
            ], $repeats, ['uuid' => $uuid], '2026-11-10T08:30:12.345Z', '3', null, 'agent01'), ['source_type' => 'demo']);
        }
        app(QualityEngine::class)->run('test');
        $this->admin = User::factory()->create();
        $this->admin->assignRole(User::ROLE_ADMIN);
        $this->manager = User::factory()->create();
        $this->manager->assignRole(User::ROLE_DATA_MANAGER);
    }

    private function correct(string $uuid, string $rule, array $corrections): DataQuery
    {
        $query = DataQuery::where('submission_uuid', $uuid)->where('rule_code', $rule)->firstOrFail();
        $this->actingAs($this->manager)->post(route('queries.status', $query), ['status' => DataQuery::STATUS_CORRECTED, 'corrections' => $corrections])->assertSessionHas('success');
        // Validation par un autre data manager (double validation possible selon la sévérité).
        $second = User::factory()->create();
        $second->assignRole(User::ROLE_DATA_MANAGER);
        $this->actingAs($second)->post(route('queries.status', $query), ['status' => DataQuery::STATUS_VALIDATED, 'password' => 'password'])->assertSessionHas('success');

        return $query->fresh();
    }

    /** Table des ménages : nom de l'export ODK Central préfixé de « app_brute_ » ou « app_nettoyee_ ». */
    private function main(string $kind = 'brute'): string
    {
        return (new DatasetExporter)->on(now())->fileName('menages', $kind);
    }

    private function zip(DataExport $export, ?string $password = null): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($export->file_path));
        if ($password) {
            $zip->setPassword($password);
        }

        return $zip;
    }

    private function csv(ZipArchive $zip, string $name): array
    {
        $content = $zip->getFromName($name);
        $this->assertNotFalse($content, $name);
        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim($content)));
        $header = array_shift($lines);

        return array_map(fn ($line) => array_combine($header, $line), $lines);
    }

    /** En-tête d'une table : première ligne du fichier. */
    private function header(ZipArchive $zip, string $name): array
    {
        return str_getcsv(strtok((string) $zip->getFromName($name), "\n"), ',', '"', '');
    }

    public function test_duplicate_is_excluded_from_clean_base_but_kept_in_raw(): void
    {
        $this->assertSame(2, DataQuery::where('rule_code', 'DUP_HOUSEHOLD')->count());
        $query = $this->correct('uuid:3', 'DUP_HOUSEHOLD', [['variable' => DataCorrection::EXCLUSION, 'new_value' => '1', 'reason' => 'superviseur', 'comment' => 'Doublon de uuid:1, conservée']]);

        $this->assertNotNull(Household::withoutGlobalScope('included')->where('submission_uuid', 'uuid:3')->value('excluded_at'));
        $this->assertSame(2, Household::count(), 'Base nettoyée sans le doublon');
        $this->assertSame(3, Household::withoutGlobalScope('included')->count());
        // Queries du doublon fermées ; le doublon disparaît aussi chez la soumission conservée.
        $this->assertSame(DataQuery::STATUS_VALIDATED, $query->status);
        $this->assertSame(0, DataQuery::where('rule_code', 'DUP_HOUSEHOLD')->whereIn('status', DataQuery::UNRESOLVED)->count());
        // La fiche reste consultable.
        $household = Household::withoutGlobalScope('included')->where('submission_uuid', 'uuid:3')->firstOrFail();
        $this->actingAs($this->manager)->get(route('households.show', $household))->assertOk()->assertSee('exclue de la base nettoyée');
        // Une resynchronisation ne réintègre pas la soumission.
        (new SubmissionProcessor)->process(new NormalizedSubmission('uuid:3', $household->source_data['data'], [], ['uuid' => 'uuid:3']), ['source_type' => 'demo']);
        $this->assertNotNull($household->fresh()->excluded_at);
    }

    public function test_raw_and_clean_exports_with_manifest_and_hashes(): void
    {
        $this->correct('uuid:1', 'GPS_MISSING', [['variable' => 'current_location', 'new_value' => '9.31 2.49 0 5', 'reason' => 'revisite']]);
        $this->correct('uuid:3', 'DUP_HOUSEHOLD', [['variable' => DataCorrection::EXCLUSION, 'new_value' => '1', 'reason' => 'superviseur', 'comment' => 'Doublon de uuid:1']]);

        foreach ([DataExport::TYPE_RAW, DataExport::TYPE_CLEAN] as $type) {
            $this->actingAs($this->admin)->post(route('exports.store'), ['type' => $type])->assertRedirect(route('exports.index'));
        }
        [$raw, $clean] = [DataExport::where('type', DataExport::TYPE_RAW)->firstOrFail(), DataExport::where('type', DataExport::TYPE_CLEAN)->firstOrFail()];
        $this->assertSame(DataExport::STATUS_DONE, $raw->status, (string) $raw->error);
        $this->assertSame(hash_file('sha256', $raw->file_path), $raw->sha256);

        // Base brute : 3 soumissions telles que reçues (pas de GPS), doublon compris.
        $rows = collect($this->csv($zip = $this->zip($raw), $this->main()))->keyBy('KEY');
        $this->assertCount(3, $rows);
        $this->assertSame('', $rows['uuid:1']['current_location-Latitude']);
        $this->assertSame('2026-11-10T08:30:12.345Z', $rows['uuid:1']['SubmissionDate']);
        $this->assertSame('uuid:1', $rows['uuid:1']['instanceID']);
        $this->assertSame('agent01', $rows['uuid:1']['SubmitterName']);
        $this->assertSame('3', $rows['uuid:1']['FormVersion']);
        $this->assertSame('TCH-SEB-01-001', $rows['uuid:3']['household']);
        $this->assertSame('5', $rows['uuid:3']['l3']);
        // Manifeste : empreinte de chaque fichier.
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $file = collect($manifest['fichiers'])->firstWhere('fichier', $this->main());
        $this->assertSame(hash('sha256', $zip->getFromName($this->main())), $file['sha256']);
        $this->assertSame(3, $file['lignes']);
        $this->assertNotFalse($zip->getFromName('LISEZMOI.txt'));

        // Base nettoyée : correction appliquée, doublon écarté, registre joint.
        $zip = $this->zip($clean);
        $rows = collect($this->csv($zip, $this->main('nettoyee')))->keyBy('KEY');
        $this->assertSame(['uuid:1', 'uuid:2'], $rows->keys()->sort()->values()->all());
        $this->assertSame(['9.31', '2.49', '0', '5'], [$rows['uuid:1']['current_location-Latitude'], $rows['uuid:1']['current_location-Longitude'],
            $rows['uuid:1']['current_location-Altitude'], $rows['uuid:1']['current_location-Accuracy']]);
        $this->assertCount(2, $this->csv($zip, 'registre_corrections.csv'));
        // Même structure que la base brute.
        $this->assertSame($this->header($this->zip($raw), $this->main()), $this->header($zip, $this->main('nettoyee')));

        // Téléchargement : tracé.
        $this->actingAs($this->admin)->get(route('exports.download', $clean))->assertOk()->assertDownload($clean->file_name);
        $this->assertSame(1, $clean->fresh()->download_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'export.base_telechargement']);
    }

    /** En-têtes attendus de la table des ménages, avec ou sans noms de groupes. */
    private function expectedMainHeader(bool $groupPaths): array
    {
        $expected = ['SubmissionDate'];
        foreach (Dictionary::current()->variables() as $name => $v) {
            if ($v['repeat_name']) {
                continue;
            }
            $path = ($groupPaths && $v['group_path'] ? str_replace('/', '-', $v['group_path']).'-' : '').$name;
            array_push($expected, ...match (true) {
                $v['base_type'] === 'geopoint' => ["{$path}-Latitude", "{$path}-Longitude", "{$path}-Altitude", "{$path}-Accuracy"],
                (bool) $v['list_name'] => [$path, "{$path}_fr"], // code, puis libellé (français par défaut)
                default => [$path],
            });
        }

        return [...$expected, ...($groupPaths ? ['meta-instanceID', 'meta-instanceName'] : ['instanceID', 'instanceName']), ...DatasetExporter::ODK_TAIL];
    }

    public function test_base_tables_follow_odk_central_csv_format(): void
    {
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_RAW]);
        $export = DataExport::firstOrFail();
        $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
        $this->assertFalse($export->groupPaths(), 'Noms de groupes retirés par défaut');
        $zip = $this->zip($export);
        $dictionary = Dictionary::current();
        $form = $dictionary->formVersion->form_id;
        $date = now()->format('Ymd');

        // Ménages : SubmissionDate, toutes les variables hors repeat (nom seul, notes comprises, géopoint éclaté),
        // instanceID / instanceName, puis les colonnes système de Central. UTF-8 sans BOM.
        $this->assertStringStartsWith('SubmissionDate,', $zip->getFromName($this->main()));
        $header = $this->header($zip, $this->main());
        $this->assertSame($this->expectedMainHeader(false), $header);
        $this->assertContains('lbl_section_1', $header);
        $this->assertContains('lbl_section_2', $header);
        $this->assertNotContains('submission_uuid', $header);
        $this->assertSame('uuid:1', collect($this->csv($zip, $this->main()))->firstWhere('KEY', 'uuid:1')['instanceID']);

        // Repeats : variables du repeat, puis PARENT_KEY et KEY au format de Central.
        $cgFile = "app_brute_{$date}_{$form}-cg.csv";
        $cgHeader = $this->header($zip, $cgFile);
        $this->assertSame(['PARENT_KEY', 'KEY'], array_slice($cgHeader, -2));
        $cgVariables = array_filter($dictionary->variables(), fn ($v) => $v['repeat_name'] === 'cg');
        $this->assertSame(count($cgVariables) + count(array_filter($cgVariables, fn ($v) => $v['list_name'])) + 2, count($cgHeader));
        $cg = $this->csv($zip, $cgFile);
        $this->assertSame([['uuid:1', 'uuid:1/section2/cg[1]', 'Awa, "la mère"']], array_map(fn ($r) => [$r['PARENT_KEY'], $r['KEY'], $r['firstname']], $cg));
        $child = $this->csv($zip, "app_brute_{$date}_{$form}-smc_cov_hh_cg_child_2023.csv");
        $this->assertSame('uuid:1/section2/cg[1]', $child[0]['PARENT_KEY']);
        $this->assertSame('uuid:1/section2/cg[1]/cg_consent/smc_cov_hh_cg_child_2023[1]', $child[0]['KEY']);
    }

    public function test_group_names_can_be_kept_on_request(): void
    {
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_CLEAN, 'group_paths' => '1']);
        $export = DataExport::firstOrFail();
        $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
        $this->assertTrue($export->groupPaths());
        $this->assertTrue($export->manifest['noms_de_groupes_dans_les_colonnes']);
        $zip = $this->zip($export);
        $this->assertSame($this->expectedMainHeader(true), $this->header($zip, $this->main('nettoyee')));
        $form = Dictionary::current()->formVersion->form_id;
        $cg = $this->csv($zip, 'app_nettoyee_'.now()->format('Ymd')."_{$form}-cg.csv");
        $this->assertSame('Awa, "la mère"', $cg[0]['section2-cg-cg_consent-firstname']);
        $this->actingAs($this->admin)->get(route('exports.index'))->assertSee('Avec noms de groupes');
    }

    public function test_archive_package_contains_all_datasets(): void
    {
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_ARCHIVE]);
        $export = DataExport::firstOrFail();
        $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
        $zip = $this->zip($export);
        foreach (['base_brute/'.$this->main(), 'base_nettoyee/'.$this->main('nettoyee'), 'registre_corrections.csv', 'queries.csv', 'historique_queries.csv',
            'observations_supervision.csv', 'dictionnaire.csv', 'manifest.json', 'LISEZMOI.txt'] as $name) {
            $this->assertNotFalse($zip->getFromName($name), $name);
        }
        $this->assertNotEmpty($this->csv($zip, 'queries.csv'));
        // Noms ODK Central préfixés : app_<formulaire>.csv et app_<formulaire>-<repeat>.csv.
        $form = Dictionary::current()->formVersion->form_id;
        $date = now()->format('Ymd');
        $this->assertSame("app_brute_{$date}_{$form}.csv", $this->main());
        $this->assertSame("app_nettoyee_{$date}_{$form}.csv", $this->main('nettoyee'));
        $this->assertNotFalse($zip->getFromName("base_brute/app_brute_{$date}_{$form}-cg.csv"));
        $this->assertNotFalse($zip->getFromName("base_nettoyee/app_nettoyee_{$date}_{$form}-cg.csv"));
    }

    public function test_download_survives_deleted_release_and_reports_missing_files(): void
    {
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_RAW]);
        $export = DataExport::firstOrFail();
        // Chemin enregistré sous une release supprimée depuis (déploiements successifs) : le fichier est dans storage partagé.
        $export->update(['file_path' => '/home/app/releases/20261101000000-old/storage/app/private/exports/'.$export->file_name]);

        $this->actingAs($this->admin)->get(route('exports.index'))->assertOk()->assertSee('Télécharger');
        $this->actingAs($this->admin)->get(route('exports.download', $export))->assertOk()->assertDownload($export->file_name);

        unlink($export->path());
        $this->actingAs($this->admin)->get(route('exports.index'))->assertSee('Fichier introuvable')->assertDontSee('Télécharger');

        $stuck = DataExport::create(['type' => DataExport::TYPE_CLEAN, 'status' => DataExport::STATUS_PENDING, 'requested_by' => $this->admin->id]);
        $stuck->forceFill(['created_at' => now()->subMinutes(20)])->save();
        $this->actingAs($this->admin)->get(route('exports.index'))->assertSee('ne semble pas tourner');
    }

    public function test_sql_copy_is_admin_only_signed_and_encrypted(): void
    {
        $this->actingAs($this->manager)->get(route('exports.index'))->assertRedirect();
        $this->actingAs($this->manager)->post(route('exports.store'), ['type' => DataExport::TYPE_RAW])->assertRedirect();
        $this->assertSame(0, DataExport::count());

        $secret = 'Copie-OMS-2026!';
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_SQL, 'zip_password' => $secret, 'zip_password_confirmation' => $secret, 'account_password' => 'mauvais'])
            ->assertSessionHasErrors('account_password');
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_SQL, 'zip_password' => 'court', 'zip_password_confirmation' => 'court', 'account_password' => 'password'])
            ->assertSessionHasErrors('zip_password');
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_SQL, 'zip_password' => $secret, 'zip_password_confirmation' => $secret, 'account_password' => 'password'])
            ->assertRedirect(route('exports.index'));

        $export = DataExport::firstOrFail();
        $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
        $this->assertFalse($this->zip($export)->getFromName('base.sql'), 'Illisible sans le mot de passe');
        $sql = $this->zip($export, $secret)->getFromName('base.sql');
        // Guillemets SQLite (") ou MySQL (`) selon la base.
        $this->assertMatchesRegularExpression('/CREATE TABLE ["`]households["`]/', $sql);
        $this->assertMatchesRegularExpression('/INSERT INTO ["`]households["`]/', $sql);
        $this->assertStringContainsString('uuid:2', $sql);
        $this->assertDoesNotMatchRegularExpression('/INSERT INTO ["`]sessions["`]/', $sql);
        $this->assertStringNotContainsString($secret, json_encode($export->toArray()));
    }

    private function roster(string $roster, string $base): array
    {
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_ROSTER, 'roster' => $roster, 'base' => $base])
            ->assertRedirect(route('exports.index'));
        $export = DataExport::where('type', DataExport::TYPE_ROSTER)->latest('id')->firstOrFail();
        $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
        $file = (new RosterExporter)->on(now())->fileName($roster, $base);
        $zip = $this->zip($export);
        $this->assertStringStartsWith("\xEF\xBB\xBFHHID,", $zip->getFromName($file), 'UTF-8 avec BOM (Excel)');
        $header = str_getcsv(strtok(substr((string) $zip->getFromName($file), 3), "\n"), ',', '"', '');
        $this->assertSame((new RosterExporter)->header($roster), $header);
        $this->assertSame(RosterExporter::columns($roster), array_values(array_intersect($header, RosterExporter::columns($roster))), 'Colonnes de la requête Access, dans le même ordre');

        return [$export, $this->csv($zip, $file), $zip];
    }

    public function test_roster_exports_follow_access_queries(): void
    {
        $this->correct('uuid:1', 'GPS_MISSING', [['variable' => 'current_location', 'new_value' => '9.31 2.49 0 5', 'reason' => 'revisite']]);
        $this->correct('uuid:3', 'DUP_HOUSEHOLD', [['variable' => DataCorrection::EXCLUSION, 'new_value' => '1', 'reason' => 'superviseur', 'comment' => 'Doublon de uuid:1']]);
        $this->actingAs($this->admin)->get(route('exports.index'))->assertOk()->assertSee('Export des données par Roster')->assertSee('qryHHCGCH');

        // Ménages, données corrigées : correction appliquée, doublon écarté, libellés des choix.
        [$export, $rows, $zip] = $this->roster('qryHH', 'nettoyee');
        $rows = collect($rows)->keyBy('HHID');
        $this->assertSame(['uuid:1', 'uuid:2'], $rows->keys()->sort()->values()->all());
        $this->assertSame('9.31', $rows['uuid:1']['current_location-Latitude']);
        $this->assertSame('uuid:1', $rows['uuid:1']['instanceID']);
        $this->assertSame('2026-11-10T08:30:12.345Z', $rows['uuid:1']['SubmissionDate']);
        $dictionary = Dictionary::current();
        // Libellés en anglais, comme la base Access (langue par défaut du formulaire : français).
        $this->assertSame('Agreed to participate', $rows['uuid:1']['SurveyStatus']);
        $this->assertNotSame('Agreed to participate', $dictionary->choiceLabel('survey_status', '0'));
        $this->assertSame('Tchaourou', $rows['uuid:1']['ZS']);
        $this->assertSame($dictionary->choiceLabel($dictionary->variable('village')['list_name'], '66'), $rows['uuid:1']['Vill']);
        $this->assertStringContainsString('Données corrigées', $zip->getFromName('LISEZMOI.txt'));
        $this->assertSame('roster-qryHH-nettoyee-', substr($export->file_name, 0, 22));

        // Ménages, données brutes : sans correction, doublon compris.
        [, $rows] = $this->roster('qryHH', 'brute');
        $rows = collect($rows)->keyBy('HHID');
        $this->assertCount(3, $rows);
        $this->assertSame('', $rows['uuid:1']['current_location-Latitude']);

        // Caregivers et enfants : HHID, CGID, CHID = KEY d'ODK Central.
        [, $cg] = $this->roster('qryHHCG', 'nettoyee');
        $this->assertSame([['uuid:1', 'uuid:1/section2/cg[1]', 'Awa, "la mère"']], array_map(fn ($r) => [$r['HHID'], $r['CGID'], $r['firstname']], $cg));
        $this->assertSame('', $cg[0]['CGRelHH'], 'Pas de libellé sans valeur');
        [, $children] = $this->roster('qryHHCGCH', 'brute');
        $this->assertSame([['uuid:1', 'uuid:1/section2/cg[1]', 'uuid:1/section2/cg[1]/cg_consent/smc_cov_hh_cg_child_2023[1]']],
            array_map(fn ($r) => [$r['HHID'], $r['CGID'], $r['CHID']], $children));
        $this->assertCount(225, RosterExporter::columns('qryHHCGCH'));

        // Rosters sans membre : en-tête seul.
        [, $members] = $this->roster('qryHHRoster', 'nettoyee');
        $this->assertSame([], $members);
        $this->roster('qryHHSES', 'brute');

        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_ROSTER, 'roster' => 'inconnu'])->assertSessionHasErrors('roster');
    }

    public function test_all_rosters_in_one_zip(): void
    {
        $this->actingAs($this->admin)->get(route('exports.index'))->assertOk()->assertSee('Tous les rosters en un ZIP');
        $this->actingAs($this->admin)->post(route('exports.store'), ['type' => DataExport::TYPE_ROSTER, 'roster' => RosterExporter::ALL, 'base' => 'brute'])
            ->assertRedirect(route('exports.index'));
        $export = DataExport::where('type', DataExport::TYPE_ROSTER)->latest('id')->firstOrFail();
        $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
        $this->assertSame('roster-tous-brute-', substr($export->file_name, 0, 18));
        $this->assertStringStartsWith('Tous les rosters', $export->typeLabel());

        $zip = $this->zip($export);
        foreach (array_keys(RosterExporter::rosters()) as $roster) {
            $content = (string) $zip->getFromName((new RosterExporter)->on(now())->fileName($roster, 'brute'));
            $this->assertSame((new RosterExporter)->header($roster), str_getcsv(strtok(substr($content, 3), "\n"), ',', '"', ''), $roster);
        }
        $this->assertCount(5, $export->manifest['fichiers']);
        $this->assertCount(3, $this->csv($zip, (new RosterExporter)->on(now())->fileName('qryHH', 'brute')));
        $this->assertStringContainsString('Un fichier par roster', $zip->getFromName('LISEZMOI.txt'));
    }

    public function test_exports_give_odk_codes_and_labels_in_the_chosen_language(): void
    {
        $data = ['today' => now()->toDateString(), 'l1' => '2', 'household' => 'TCH-SEB-01-009', 'household_survey_status' => '0', 'visit_num' => '1'];
        $child = ['key' => null, 'data' => ['child_sex' => '1', 'campaign_vaccs' => 'rr-bj opv-bj inconnu', 'see_card' => '99'], 'repeats' => []];
        (new SubmissionProcessor)->process(new NormalizedSubmission('uuid:9', $data, ['cg' => [['key' => null, 'data' => [], 'repeats' => ['smc_cov_hh_cg_child_2023' => [$child]]]]],
            ['uuid' => 'uuid:9'], '2026-11-10T08:30:12.345Z', '3', null, 'agent01'), ['source_type' => 'demo']);
        DataCorrection::create(['submission_uuid' => 'uuid:9', 'variable' => 'household_survey_status', 'source_value' => '1', 'old_value' => '1', 'new_value' => '0', 'reason' => 'revisite',
            'household_id' => Household::where('submission_uuid', 'uuid:9')->value('id'), 'status' => DataCorrection::STATUS_PROPOSED, 'proposed_by' => $this->manager->id, 'proposed_at' => now()]);
        $this->actingAs($this->admin)->get(route('exports.index'))->assertOk()->assertSee('Codes ODK + libellés en');
        $dictionary = Dictionary::current();
        $sexList = $dictionary->variable('child_sex')['list_name'];

        foreach (['fr' => 'A accepté de participer à l\'enquête', 'en' => 'Agreed to participate'] as $language => $status) {
            // Base au format ODK : le code, puis son libellé dans la colonne suivante.
            $this->post(route('exports.store'), ['type' => DataExport::TYPE_CLEAN, 'language' => $language])->assertSessionHasNoErrors();
            $export = DataExport::latest('id')->firstOrFail();
            $this->assertSame(DataExport::STATUS_DONE, $export->status, (string) $export->error);
            $this->assertSame($export->choicesLabel(), $export->manifest['modalites']);
            $this->assertStringEndsWith("-{$language}.zip", $export->file_name);
            $zip = $this->zip($export);
            $header = $this->header($zip, $this->main('nettoyee'));
            $this->assertSame("household_survey_status_{$language}", $header[array_search('household_survey_status', $header, true) + 1]);
            $this->assertSame($header, array_unique($header));
            $row = collect($this->csv($zip, $this->main('nettoyee')))->firstWhere('KEY', 'uuid:9');
            $this->assertSame(['0', $status], [$row['household_survey_status'], $row["household_survey_status_{$language}"]]);
            $row = collect($this->csv($zip, (new DatasetExporter)->on(now())->fileName('smc_cov_hh_cg_child_2023', 'nettoyee')))->firstWhere('PARENT_KEY', 'uuid:9/section2/cg[1]');
            $campaigns = $dictionary->choiceLabelIn('campaigns.csv', 'rr-bj', $language).' ; '.$dictionary->choiceLabelIn('campaigns.csv', 'opv - bj', $language);
            $this->assertSame(['rr-bj opv-bj inconnu', $campaigns], [$row['campaign_vaccs'], $row["campaign_vaccs_{$language}"]]);
            $this->assertSame(['99', ''], [$row['see_card'], $row["see_card_{$language}"]], 'Code hors liste : libellé vide');
            $registry = collect($this->csv($zip, 'registre_corrections.csv'))->firstWhere('submission_uuid', 'uuid:9');
            $this->assertSame(['1', '0', $status], [$registry['valeur_avant'], $registry['valeur_apres'], $registry['libelle_apres']]);

            // Rosters : colonnes de libellés de l'Access, et une colonne ajoutée pour les autres choix.
            $this->post(route('exports.store'), ['type' => DataExport::TYPE_ROSTER, 'roster' => RosterExporter::ALL, 'base' => 'brute', 'language' => $language])->assertSessionHasNoErrors();
            $zip = $this->zip(DataExport::latest('id')->firstOrFail());
            $roster = fn (string $name) => collect($this->csv($zip, (new RosterExporter)->on(now())->fileName($name, 'brute')))->firstWhere('HHID', 'uuid:9');
            $row = $roster('qryHH');
            $this->assertSame(['0', $status], [$row['household_survey_status'], $row['SurveyStatus']]);
            $this->assertArrayNotHasKey("household_survey_status_{$language}", $row);
            $this->assertSame(['2', $language === 'fr' ? 'Dassa-Glazoué' : 'Dagla'], [$row['l1'], $row['ZS']]);
            $row = $roster('qryHHCGCH');
            $this->assertSame(['1', $dictionary->choiceLabelIn($sexList, '1', $language)], [$row['child_sex'], $row["child_sex_{$language}"]]);
        }
        $this->assertNotSame($dictionary->choiceLabelIn($sexList, '1', 'fr'), $dictionary->choiceLabelIn($sexList, '1', 'en'));
        $this->post(route('exports.store'), ['type' => DataExport::TYPE_RAW, 'language' => 'es'])->assertSessionHasErrors('language');
    }

    public function test_exports_table_is_paginated(): void
    {
        foreach (range(1, 12) as $i) {
            DataExport::create(['type' => DataExport::TYPE_RAW, 'status' => DataExport::STATUS_EXPIRED, 'requested_by' => $this->admin->id]);
        }
        $ref = fn (int $id) => 'EXP-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
        [$first, $last] = [DataExport::min('id'), DataExport::max('id')];
        $this->actingAs($this->admin)->get(route('exports.index'))->assertOk()->assertSee('(12)')
            ->assertSee($ref($last))->assertDontSee($ref($first))->assertSee('page=2#exports-generes', false);
        $this->get(route('exports.index', ['page' => 2]))->assertOk()->assertSee($ref($first))->assertDontSee($ref($last));
    }

    public function test_registry_excel_export(): void
    {
        $this->correct('uuid:1', 'GPS_MISSING', [['variable' => 'current_location', 'new_value' => '9.31 2.49 0 5', 'reason' => 'revisite']]);
        // Correction d'une liste de choix (village) : codes bruts et libellés côte à côte.
        $household = Household::where('submission_uuid', 'uuid:2')->firstOrFail();
        $from = Village::where('code', '100')->firstOrFail();
        $to = Village::where('code', '1')->firstOrFail();
        DataCorrection::create([
            'submission_uuid' => 'uuid:2', 'household_id' => $household->id, 'variable' => 'village', 'instance_path' => null,
            'source_value' => '100', 'old_value' => '100', 'new_value' => '1', 'reason' => 'revisite',
            'status' => DataCorrection::STATUS_PROPOSED, 'proposed_by' => $this->manager->id, 'proposed_at' => now(),
        ]);

        $response = $this->actingAs($this->manager)->get(route('corrections.export'))->assertOk()->assertDownload();
        $rows = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $header = $rows[0];
        $this->assertSame(['KEY', 'PARENT_KEY', 'Valeur ODK', 'Libellé ODK', 'Avant', 'Libellé avant', 'Après', 'Libellé après'], array_slice($header, 6, 8));
        $village = collect(array_slice($rows, 1))->first(fn ($row) => $row[array_search('Après', $header, true)] === '1');
        $this->assertSame($from->name, $village[array_search('Libellé ODK', $header, true)]);
        $this->assertSame($to->name, $village[array_search('Libellé après', $header, true)]);
        $gps = collect(array_slice($rows, 1))->first(fn ($row) => $row[array_search('Après', $header, true)] === '9.31 2.49 0 5');
        $this->assertNull($gps[array_search('Libellé après', $header, true)], 'pas de libellé hors liste de choix');
    }
}
