<?php

namespace Tests\Feature;

use App\Models\FormChoice;
use App\Models\FormVersion;
use App\Models\User;
use App\Services\Dictionary\Dictionary;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Table des choix : une colonne en français, une colonne en anglais. */
class FormChoicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_choice_has_a_french_and_an_english_column(): void
    {
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('form_choices', 'label') || Schema::hasColumn('form_choices', 'labels'));
        $yes = FormChoice::where('list_name', 'yn')->where('name', '1')->firstOrFail();
        $this->assertSame(['Oui', 'Yes'], [$yes->label_fr, $yes->label_en]);
        // CSV à libellé unique : le même dans les deux colonnes.
        $zone = FormChoice::where('list_name', 'l1.csv')->where('name', '1')->firstOrFail();
        $this->assertSame(['Tchaourou', 'Tchaourou'], [$zone->label_fr, $zone->label_en]);
        $this->assertSame('Oui', Dictionary::current()->choiceLabel('yn', '1'));

        $this->withoutVite()->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);
        $this->actingAs($admin)->get(route('dictionary.index'))->assertOk()->assertSee('Anglais')->assertSee('Agreed to participate');
    }

    public function test_label_columns(): void
    {
        $this->assertSame(['label_fr' => 'Oui', 'label_en' => 'Yes'], FormChoice::labelColumns('Oui', ['english (en)' => 'Yes', 'french (fr)' => 'Oui']));
        $this->assertSame(['label_fr' => 'Oui', 'label_en' => 'Yes'], FormChoice::labelColumns(null, ['en' => 'Yes', 'Français' => 'Oui']));
        $this->assertSame(['label_fr' => 'Oui', 'label_en' => null], FormChoice::labelColumns('Oui', ['fr' => 'Oui', 'en' => '']));
        $this->assertSame(['label_fr' => 'Kika', 'label_en' => 'Kika'], FormChoice::labelColumns('Kika', null));
    }

    public function test_migration_rebuilds_choices_from_the_xlsform(): void
    {
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        $snapshot = fn () => DB::table('form_choices')->orderBy('list_name')->orderBy('name')->orderBy('id')->get(['form_version_id', 'list_name', 'name', 'label_fr', 'label_en', 'extra'])->map(fn ($c) => (array) $c)->all();
        $expected = $snapshot();
        $migration = require database_path('migrations/2026_12_30_090000_recreate_form_choices_with_label_fr_label_en.php');

        // Liste perdue en base : relue du XLSForm.
        $migration->down();
        DB::table('form_choices')->where('list_name', 'survey_status')->delete();
        $migration->up();
        $this->assertEquals($expected, $snapshot());

        // XLSForm introuvable : lignes en place converties ; langue inconnue, traduction laissée vide.
        FormVersion::query()->update(['file_path' => '/introuvable.xls']);
        $migration->down();
        DB::table('form_choices')->where('list_name', 'yn')->update(['labels' => null]);
        $migration->up();
        $yes = FormChoice::where('list_name', 'yn')->where('name', '1')->firstOrFail();
        $this->assertSame(['Oui', null], [$yes->label_fr, $yes->label_en]);
        $this->assertSame('No', FormChoice::where('list_name', 'yn_na')->where('name', '0')->value('label_en'));
        $this->assertSame(count($expected), FormChoice::count());
    }
}
