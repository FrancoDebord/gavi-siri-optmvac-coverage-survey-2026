<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Commune;
use App\Models\DataCorrection;
use App\Models\DataQuery;
use App\Models\Household;
use App\Models\User;
use App\Services\Import\NormalizedSubmission;
use App\Services\Import\SubmissionProcessor;
use App\Services\Quality\QualityEngine;
use Database\Seeders\QualityRuleSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GEO_HIERARCHY : commune, arrondissement et village corrigés par listes à cocher. */
class GeoCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, QualityRuleSeeder::class]);
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        AppSetting::put(AppSetting::AUTO_APPLY, false);
        // Commune déclarée fausse (Dassa) : arrondissement Sanson et village Sébou sont de la commune de Tchaourou.
        (new SubmissionProcessor)->process(new NormalizedSubmission('uuid:1', [
            'today' => now()->toDateString(), 'l1' => '1', 'l2' => '2', 'l3' => '5', 'village' => '66', 'fieldworker' => '46',
            'household' => 'TCH-SEB-01-001', 'household_survey_status' => '0', 'visit_num' => '1',
        ], [], ['source' => 'odk', 'uuid' => 'uuid:1']), ['source_type' => 'demo']);
        app(QualityEngine::class)->run('test');
        $this->manager = User::factory()->create();
        $this->manager->assignRole(User::ROLE_DATA_MANAGER);
    }

    private function query(): DataQuery
    {
        return DataQuery::where('rule_code', 'GEO_HIERARCHY')->where('message', 'like', '%commune déclarée%')->firstOrFail();
    }

    private function respond(DataQuery $query, array $geo)
    {
        $rows = [];
        foreach (['l2' => 59, 'l3' => 60, 'village' => 61] as $variable => $i) {
            $rows[$i] = ['variable' => $variable, 'optional' => 1, 'group' => 'geo', 'new_value' => $geo[$variable] ?? null];
        }
        $rows[59]['reason'] = 'saisie';

        return $this->actingAs($this->manager)->post(route('queries.status', $query), ['status' => DataQuery::STATUS_CORRECTED, 'corrections' => $rows]);
    }

    public function test_wrong_commune_can_be_corrected(): void
    {
        $query = $this->query();
        $this->actingAs($this->manager)->get(route('queries.show', $query))->assertOk()
            ->assertSee('name="corrections[59][new_value]"', false)->assertSee('commune du village saisi');

        $this->respond($query, ['l2' => '1', 'l3' => '5', 'village' => '66'])->assertSessionHas('success');
        $this->assertSame([['l2', '2', '1']], DataCorrection::get()->map(fn ($c) => [$c->variable, $c->old_value, $c->new_value])->all());

        $validator = User::factory()->create(['password' => bcrypt('secret')]);
        $validator->assignRole(User::ROLE_DATA_MANAGER);
        $this->actingAs($validator)->post(route('queries.status', $query), ['status' => DataQuery::STATUS_VALIDATED, 'password' => 'secret'])
            ->assertSessionHas('success');

        $this->assertSame(Commune::where('code', '1')->value('id'), Household::firstOrFail()->commune_id);
        $this->assertSame(DataQuery::STATUS_VALIDATED, $query->fresh()->status);
    }

    public function test_inconsistent_location_is_refused(): void
    {
        $query = $this->query();
        // Arrondissement de Tchaourou, commune laissée à Dassa.
        $this->respond($query, ['l2' => '2', 'l3' => '6', 'village' => '72'])->assertSessionHasErrors('status');
        // Village d'un autre arrondissement que celui coché.
        $this->respond($query, ['l2' => '1', 'l3' => '5', 'village' => '72'])->assertSessionHasErrors('status');
        $this->assertSame(0, DataCorrection::count());
    }
}
