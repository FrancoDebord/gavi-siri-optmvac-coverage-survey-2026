<?php

namespace Tests\Feature;

use App\Models\Arrondissement;
use App\Models\FormChoice;
use App\Models\FormVersion;
use App\Models\User;
use App\Models\Village;
use App\Services\Dictionary\CountryChoices;
use App\Services\Dictionary\Dictionary;
use App\Services\Import\ReferenceDataLoader;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

    public function test_only_benin_choices_are_kept(): void
    {
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        $names = fn (string $list) => FormChoice::where('list_name', $list)->orderBy('id')->pluck('label_fr')->all();
        $this->assertSame(['Tchaourou', 'Dassa-Glazoué'], $names('l1.csv'));
        $this->assertSame(['Tchaourou', 'Dassa', 'Glazoue'], $names('l2.csv'));
        $this->assertSame(['bj'], FormChoice::where('list_name', 'countries.csv')->pluck('name')->all());
        $this->assertSame(['rr-bj', 'opv - bj', 'other-bj'], FormChoice::where('list_name', 'campaigns.csv')->orderBy('id')->pluck('name')->all());
        $this->assertSame([], $names('prefecture'));
        // Mêmes arrondissements et villages que le référentiel géographique (Bénin).
        app(ReferenceDataLoader::class)->load();
        foreach (['l3.csv' => Arrondissement::class, 'village.csv' => Village::class] as $list => $model) {
            $this->assertEqualsCanonicalizing($model::pluck('code')->map(strval(...))->all(), FormChoice::where('list_name', $list)->pluck('name')->all(), $list);
        }
        // Les listes sans pays restent entières.
        $this->assertCount(6, $names('survey_status'));
    }

    public function test_country_filter_never_empties_a_list_used_by_a_question(): void
    {
        $rows = [['list_name' => 'zone', 'name' => '1', 'extra' => ['country' => 7]], ['list_name' => 'yn', 'name' => '1', 'extra' => null]];
        $this->assertSame($rows, CountryChoices::filter($rows, 'bj', ['zone', 'yn']));
        $this->assertSame([$rows[1]], CountryChoices::filter($rows, 'bj', ['yn']));
        $this->assertSame($rows, CountryChoices::filter($rows, null));
    }

    public function test_missing_english_labels_are_reported_then_restored_from_an_available_xlsform(): void
    {
        $this->artisan('gavi:load-dictionary')->assertSuccessful();
        $this->withoutVite()->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);
        $this->actingAs($admin)->get(route('exports.index'))->assertOk()->assertDontSee('sans libellé en');

        // État laissé par la migration quand le XLSForm était introuvable : anglais vide, ou copié du français.
        FormVersion::query()->update(['file_path' => '/release-supprimee/cov.xls']);
        DB::table('form_choices')->where('list_name', 'survey_status')->update(['label_en' => null]);
        DB::table('form_choices')->where('list_name', 'yn')->update(['label_en' => DB::raw('label_fr')]);
        DB::table('form_choices')->where('list_name', 'sex')->where('name', '1')->update(['label_fr' => 'Autre sens', 'label_en' => null]);
        Dictionary::flush();
        $this->assertNull(Dictionary::current()->choiceText('household_survey_status', '0', 'en'), 'jamais de français dans une colonne anglaise');
        $this->get(route('exports.index'))->assertSee('7 choix sans libellé en anglais');

        (require database_path('migrations/2026_12_30_180000_fill_missing_form_choice_translations.php'))->up();
        $this->assertSame('Agreed to participate', Dictionary::current()->choiceText('household_survey_status', '0', 'en'));
        $this->assertSame('Yes', FormChoice::where('list_name', 'yn')->where('name', '1')->value('label_en'));
        $this->assertNull(FormChoice::where('list_name', 'sex')->where('name', '1')->value('label_en'), 'même code, autre libellé : pas repris');
    }

    public function test_csv_lists_can_carry_their_translations(): void
    {
        $settings = storage_path('framework/testing/settings-'.uniqid());
        try {
            File::copyDirectory(config('gavi.settings_path'), $settings);
            File::put("{$settings}/campaigns.csv", "name,label,country,label_fr,label_en\nrr-bj,RR,bj,Rougeole/Rubéole,Measles/Rubella\nother-bj,Other,bj,,\n");
            config(['gavi.settings_path' => $settings]);
            $this->artisan('gavi:load-dictionary')->assertSuccessful();
        } finally {
            File::deleteDirectory($settings);
        }
        $rows = FormChoice::where('list_name', 'campaigns.csv')->orderBy('id')->get();
        $this->assertSame([['Rougeole/Rubéole', 'Measles/Rubella'], ['Other', 'Other']], $rows->map(fn ($c) => [$c->label_fr, $c->label_en])->all());
        $this->assertSame(['country' => 'bj'], $rows[0]->extra);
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
        $country = require database_path('migrations/2026_12_30_140000_keep_only_country_form_choices.php');
        $migration->down();
        DB::table('form_choices')->where('list_name', 'survey_status')->delete();
        $migration->up();
        $this->assertGreaterThan(count($expected), FormChoice::count(), 'choix de Guinée relus du XLSForm');
        $country->up();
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
