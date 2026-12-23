<?php

namespace Tests\Feature;

use App\Models\DataCorrection;
use App\Models\DataQuery;
use App\Models\Household;
use App\Models\User;
use App\Services\Cleaning\CleanDataService;
use App\Services\Export\DatasetExporter;
use App\Services\Export\SqlDumper;
use App\Services\Import\NormalizedSubmission;
use App\Services\Import\SubmissionProcessor;
use App\Services\Quality\QualityEngine;
use Database\Seeders\QualityRuleSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Tables au format ODK (brutes et nettoyées) et historique des versions reçues. */
class OdkTablesTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, QualityRuleSeeder::class]);
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        // uuid:1 et uuid:3 : même ménage enregistré deux fois (doublon).
        foreach ([['uuid:1', 'TCH-SEB-01-001'], ['uuid:2', 'TCH-SEB-01-002'], ['uuid:3', 'TCH-SEB-01-001']] as [$uuid, $code]) {
            $this->process($uuid, $code);
        }
        app(QualityEngine::class)->run('test');
        $this->manager = User::factory()->create();
        $this->manager->assignRole(User::ROLE_DATA_MANAGER);
    }

    private function process(string $uuid, string $code, array $extra = []): string
    {
        $repeats = $uuid === 'uuid:1' ? ['cg' => [['key' => null, 'data' => ['firstname' => 'Awa', 'variable_hors_dictionnaire' => 'x'], 'repeats' => [
            'smc_cov_hh_cg_child_2023' => [['key' => null, 'data' => [], 'repeats' => []]],
        ]]]] : [];

        return (new SubmissionProcessor)->process(new NormalizedSubmission($uuid, $extra + [
            'today' => now()->toDateString(), 'l1' => '1', 'l2' => '1', 'l3' => '5', 'village' => '66', 'fieldworker' => '46',
            'household' => $code, 'household_survey_status' => '0', 'visit_num' => '1',
        ], $repeats, ['uuid' => $uuid], '2026-11-10T08:30:12.345Z', '3', null, 'agent01'), ['source_type' => 'demo']);
    }

    private function correct(string $uuid, string $rule, array $corrections): void
    {
        $query = DataQuery::where('submission_uuid', $uuid)->where('rule_code', $rule)->firstOrFail();
        $this->actingAs($this->manager)->post(route('queries.status', $query), ['status' => DataQuery::STATUS_CORRECTED, 'corrections' => $corrections])->assertSessionHas('success');
        $second = User::factory()->create();
        $second->assignRole(User::ROLE_DATA_MANAGER);
        $this->actingAs($second)->post(route('queries.status', $query), ['status' => DataQuery::STATUS_VALIDATED, 'password' => 'password'])->assertSessionHas('success');
    }

    public function test_tables_have_exact_odk_variable_names(): void
    {
        $this->artisan('gavi:odk-tables')->assertSuccessful();

        $layout = (new DatasetExporter)->odkLayout();
        foreach ($layout as $table => $columns) {
            foreach (['odk_brut_', 'odk_net_'] as $prefix) {
                $this->assertTrue(Schema::hasTable($prefix.$table), $prefix.$table);
                $actual = Schema::getColumnListing($prefix.$table);
                $expected = ['_id', ...array_column($columns, 'label')];
                if ($prefix === 'odk_net_') {
                    $expected[] = '_exclue';
                }
                $extra = $table === 'cg' ? ['variable_hors_dictionnaire'] : [];
                $this->assertEqualsCanonicalizing([...$expected, ...$extra], $actual, $prefix.$table);
            }
        }

        $this->assertSame(3, DB::table('odk_brut_menages')->count());
        $this->assertSame(1, DB::table('odk_brut_cg')->count());
        $this->assertSame(1, DB::table('odk_brut_smc_cov_hh_cg_child_2023')->count());
        // Liens KEY / PARENT_KEY entre niveaux, variable hors dictionnaire conservée.
        $cg = DB::table('odk_brut_cg')->first();
        $child = DB::table('odk_brut_smc_cov_hh_cg_child_2023')->first();
        $this->assertSame($cg->KEY, $child->PARENT_KEY);
        $this->assertSame(DB::table('odk_brut_menages')->where('household', 'TCH-SEB-01-001')->orderBy('_id')->value('KEY'), $cg->PARENT_KEY);
        $this->assertSame('x', $cg->variable_hors_dictionnaire);
        $this->assertSame('Awa', $cg->firstname);
    }

    public function test_clean_tables_apply_corrections_and_flag_exclusions_raw_tables_do_not(): void
    {
        $this->correct('uuid:3', 'DUP_HOUSEHOLD', [['variable' => DataCorrection::EXCLUSION, 'new_value' => '1', 'reason' => 'superviseur', 'comment' => 'Doublon de uuid:1, conservée']]);
        $this->assertSame(1, DataCorrection::where('status', DataCorrection::STATUS_VALIDATED)->count());

        $this->artisan('gavi:odk-tables')->assertSuccessful();

        // Rien n'est perdu : le doublon est dans les deux bases, signalé dans la nettoyée.
        $this->assertSame(3, DB::table('odk_brut_menages')->count());
        $this->assertSame(3, DB::table('odk_net_menages')->count());
        $this->assertSame(1, (int) DB::table('odk_net_menages')->where('_exclue', true)->count());
        $this->assertSame('uuid:3', DB::table('odk_net_menages')->where('_exclue', true)->value('KEY'));
        // Tables de travail, queries et corrections intactes.
        $this->assertSame(3, Household::withoutGlobalScope('included')->count());
        $this->assertSame(1, DataCorrection::count());
    }

    public function test_clean_value_differs_from_raw_after_validated_correction(): void
    {
        // Correction validée du registre (la base nettoyée se calcule depuis la source + ces corrections).
        DataCorrection::create([
            'submission_uuid' => 'uuid:2', 'household_id' => Household::where('submission_uuid', 'uuid:2')->value('id'),
            'variable' => 'visit_num', 'instance_path' => null, 'source_value' => '1', 'old_value' => '1', 'new_value' => '2',
            'reason' => 'superviseur', 'status' => DataCorrection::STATUS_VALIDATED, 'proposed_by' => $this->manager->id, 'proposed_at' => now(),
            'decided_by' => $this->manager->id, 'decided_at' => now(),
        ]);

        $this->artisan('gavi:odk-tables')->assertSuccessful();

        $this->assertSame('1', DB::table('odk_brut_menages')->where('KEY', 'uuid:2')->value('visit_num'));
        $this->assertSame('2', DB::table('odk_net_menages')->where('KEY', 'uuid:2')->value('visit_num'));
    }

    public function test_nothing_is_written_before_the_first_build(): void
    {
        $this->process('uuid:2', 'TCH-SEB-01-002', ['visit_num' => '2']);
        $this->assertFalse(Schema::hasTable('odk_brut_menages'));
        $this->assertFalse(Schema::hasTable('odk_net_menages'));
    }

    public function test_tables_follow_receptions_corrections_and_exclusions_in_real_time(): void
    {
        $this->artisan('gavi:odk-tables')->assertSuccessful();
        $value = fn (string $kind, string $key, string $column) => DB::table("odk_{$kind}_menages")->where('KEY', $key)->value($column);

        // Soumission modifiée sur Central : ses lignes sont remplacées, sans doublon.
        $this->process('uuid:2', 'TCH-SEB-01-002', ['visit_num' => '2']);
        $this->assertSame('2', $value('brut', 'uuid:2', 'visit_num'));
        $this->assertSame('2', $value('net', 'uuid:2', 'visit_num'));
        $this->assertSame(3, DB::table('odk_brut_menages')->count());
        $this->assertSame(3, DB::table('odk_net_menages')->count());

        // Nouvelle soumission : ajoutée aussitôt.
        $this->process('uuid:4', 'TCH-SEB-01-004');
        $this->assertSame(4, DB::table('odk_brut_menages')->count());
        $this->assertSame('TCH-SEB-01-004', $value('net', 'uuid:4', 'household'));

        // Correction validée : base nettoyée à jour, base brute inchangée.
        DataCorrection::create([
            'submission_uuid' => 'uuid:2', 'household_id' => Household::where('submission_uuid', 'uuid:2')->value('id'),
            'variable' => 'visit_num', 'instance_path' => null, 'source_value' => '2', 'old_value' => '2', 'new_value' => '3',
            'reason' => 'superviseur', 'status' => DataCorrection::STATUS_VALIDATED, 'proposed_by' => $this->manager->id, 'proposed_at' => now(),
            'decided_by' => $this->manager->id, 'decided_at' => now(),
        ]);
        app(CleanDataService::class)->rebuild([Household::where('submission_uuid', 'uuid:2')->value('id')]);
        $this->assertSame('2', $value('brut', 'uuid:2', 'visit_num'));
        $this->assertSame('3', $value('net', 'uuid:2', 'visit_num'));

        // Exclusion validée par le circuit des queries : signalée aussitôt, la ligne reste.
        $this->correct('uuid:3', 'DUP_HOUSEHOLD', [['variable' => DataCorrection::EXCLUSION, 'new_value' => '1', 'reason' => 'superviseur', 'comment' => 'Doublon de uuid:1, conservée']]);
        $this->assertSame('1', (string) $value('net', 'uuid:3', '_exclue'));
        $this->assertSame(4, DB::table('odk_net_menages')->count());
    }

    public function test_repeat_members_are_replaced_not_duplicated(): void
    {
        $this->artisan('gavi:odk-tables')->assertSuccessful();
        $cg = DB::table('odk_brut_cg')->first();

        (new SubmissionProcessor)->process(new NormalizedSubmission('uuid:1', [
            'today' => now()->toDateString(), 'l1' => '1', 'l2' => '1', 'l3' => '5', 'village' => '66', 'fieldworker' => '46',
            'household' => 'TCH-SEB-01-001', 'household_survey_status' => '0', 'visit_num' => '1',
        ], ['cg' => [['key' => null, 'data' => ['firstname' => 'Aminata', 'variable_hors_dictionnaire' => 'x'], 'repeats' => [
            'smc_cov_hh_cg_child_2023' => [['key' => null, 'data' => [], 'repeats' => []]],
        ]]]], ['uuid' => 'uuid:1'], '2026-11-10T08:30:12.345Z', '3', null, 'agent01'), ['source_type' => 'demo']);

        $this->assertSame(1, DB::table('odk_brut_cg')->count());
        $this->assertSame(1, DB::table('odk_net_cg')->count());
        $this->assertSame(1, DB::table('odk_brut_smc_cov_hh_cg_child_2023')->count());
        $this->assertSame('Aminata', DB::table('odk_brut_cg')->value('firstname'));
        $this->assertSame($cg->KEY, DB::table('odk_brut_cg')->value('KEY'));
        // Les autres ménages ne sont pas touchés.
        $this->assertSame(3, DB::table('odk_brut_menages')->count());
    }

    public function test_sql_copy_keeps_history_but_not_recomputable_odk_tables(): void
    {
        $this->artisan('gavi:odk-tables')->assertSuccessful();
        $path = tempnam(sys_get_temp_dir(), 'sql');
        $counts = (new SqlDumper)->dump($path);
        $sql = file_get_contents($path);
        unlink($path);

        $this->assertArrayHasKey('odk_brut_versions', $counts);
        $this->assertSame(3, $counts['odk_brut_versions']);
        $this->assertMatchesRegularExpression('/INSERT INTO ["`]odk_brut_versions["`]/', $sql);
        $this->assertEmpty(array_filter(array_keys($counts), fn ($t) => str_starts_with($t, 'odk_net_') || (str_starts_with($t, 'odk_brut_') && $t !== 'odk_brut_versions')));
        $this->assertDoesNotMatchRegularExpression('/CREATE TABLE ["`]odk_(brut_menages|net_menages)["`]/', $sql);
    }

    public function test_every_received_version_is_kept(): void
    {
        $this->assertSame(3, DB::table('odk_brut_versions')->count(), 'Une version par soumission reçue');

        // Même contenu renvoyé : pas de nouvelle version ; contenu modifié sur Central : nouvelle version, l'ancienne reste.
        $this->process('uuid:2', 'TCH-SEB-01-002');
        $this->assertSame(1, DB::table('odk_brut_versions')->where('submission_uuid', 'uuid:2')->count());
        $this->process('uuid:2', 'TCH-SEB-01-002', ['visit_num' => '2']);
        $versions = DB::table('odk_brut_versions')->where('submission_uuid', 'uuid:2')->orderBy('id')->get();
        $this->assertCount(2, $versions);
        $this->assertSame('1', json_decode($versions[0]->source_data, true)['data']['visit_num']);
        $this->assertSame('2', json_decode($versions[1]->source_data, true)['data']['visit_num']);

        // Une reconstruction des tables n'ajoute pas de doublon.
        $this->artisan('gavi:odk-tables')->assertSuccessful();
        $this->artisan('gavi:odk-tables')->assertSuccessful();
        $this->assertSame(4, DB::table('odk_brut_versions')->count());
    }
}
