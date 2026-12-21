<?php

namespace Tests\Feature;

use App\Support\AppVersion;
use Tests\TestCase;

/** Numéro de version de l'application : fichiers VERSION et REVISION de la release. */
class AppVersionTest extends TestCase
{
    protected function tearDown(): void
    {
        @unlink(base_path('VERSION'));
        @unlink(base_path('REVISION'));
        AppVersion::flush();
        parent::tearDown();
    }

    public function test_release_version_is_shown_on_pages_and_endpoint(): void
    {
        file_put_contents(base_path('VERSION'), "2026.12.21-142\n");
        file_put_contents(base_path('REVISION'), "1c555543c38d6ae6cc011049c191685e232dc190\n");
        AppVersion::flush();

        $this->assertSame('v2026.12.21-142 · 1c55554', AppVersion::label());
        $this->getJson(route('version'))->assertOk()
            ->assertExactJson(['version' => '2026.12.21-142', 'revision' => '1c555543c38d6ae6cc011049c191685e232dc190', 'label' => 'v2026.12.21-142 · 1c55554']);
        $this->withoutVite()->get(route('login'))->assertOk()->assertSee('Version v2026.12.21-142 · 1c55554');
    }

    public function test_without_release_files_the_version_is_dev(): void
    {
        AppVersion::flush();

        $this->assertSame('dev', AppVersion::number());
        $this->assertStringStartsWith('dev', AppVersion::label());
    }
}
