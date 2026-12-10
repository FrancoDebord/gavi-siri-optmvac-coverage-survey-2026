<?php

namespace Tests\Feature;

use App\Models\DataQuery;
use App\Models\Household;
use App\Services\Import\NormalizedSubmission;
use App\Services\Import\SubmissionProcessor;
use App\Services\Quality\QualityEngine;
use Database\Seeders\QualityRuleSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** DUP_SUBMISSION : même début d'interview pour un même ménage ; un formulaire réutilisé pour un autre ménage n'est pas un doublon. */
class DuplicateSubmissionRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, QualityRuleSeeder::class]);
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
    }

    private function submit(string $uuid, string $code, string $bednets): Household
    {
        (new SubmissionProcessor)->process(new NormalizedSubmission("uuid:{$uuid}", [
            'today' => '2026-10-20', 'l1' => '1', 'l2' => '1', 'l3' => '1', 'village' => '41', 'fieldworker' => '46',
            'household' => $code, 'household_survey_status' => '0', 'num_bednets' => $bednets,
        ], [], []), ['source_type' => 'demo']);

        $household = Household::where('submission_uuid', "uuid:{$uuid}")->sole();
        $household->forceFill(['started_at' => '2026-10-20 10:26:58'])->save();

        return $household;
    }

    public function test_same_start_is_a_duplicate_only_for_the_same_household(): void
    {
        $this->submit('a', 'TCH-SEB-01-001', '1');
        $this->submit('b', 'TCH-SEB-01-002', '1'); // formulaire réutilisé : autre ménage, même début
        app(QualityEngine::class)->run('test');
        $this->assertSame(0, DataQuery::where('rule_code', 'DUP_SUBMISSION')->count());

        // Même ménage, même début : doublon signalé sur les deux soumissions.
        $this->submit('c', 'TCH-SEB-01-001', '2');
        app(QualityEngine::class)->run('test');
        $this->assertEqualsCanonicalizing(['TCH-SEB-01-001', 'TCH-SEB-01-001'],
            DataQuery::where('rule_code', 'DUP_SUBMISSION')->pluck('household_code')->all());

        // Identifiant corrigé à la source : la query n'est plus retrouvée et se ferme automatiquement.
        Household::where('submission_uuid', 'uuid:c')->update(['household_code' => 'TCH-SEB-01-003']);
        app(QualityEngine::class)->run('test');
        $this->assertSame(0, DataQuery::where('rule_code', 'DUP_SUBMISSION')->whereIn('status', DataQuery::UNRESOLVED)->count());
        $this->assertTrue(DataQuery::where('rule_code', 'DUP_SUBMISSION')->get()->every->auto_closed);
    }
}
