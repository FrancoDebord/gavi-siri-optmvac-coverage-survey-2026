<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KEY / PARENT_KEY d'ODK Central sur chaque ligne de roster (ménage, caregiver, enfant).
 * Index non uniques : un doublon éventuel ne doit pas faire échouer la migration, il est signalé par gavi:odk-duplicates.
 * Remplissage de l'existant : php artisan gavi:odk-keys
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->string('odk_key')->nullable()->after('submission_uuid');
            $table->string('instance_id')->nullable()->after('odk_key');
            $table->index('odk_key');
            $table->index('instance_id');
        });

        foreach (['caregivers', 'children'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('odk_key')->nullable()->after('repeat_key');
                $table->string('odk_parent_key')->nullable()->after('odk_key');
                $table->index('odk_key');
                $table->index('odk_parent_key');
            });
        }
    }

    public function down(): void
    {
        foreach (['caregivers', 'children'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['odk_key']);
                $table->dropIndex(['odk_parent_key']);
                $table->dropColumn(['odk_key', 'odk_parent_key']);
            });
        }

        Schema::table('households', function (Blueprint $table) {
            $table->dropIndex(['odk_key']);
            $table->dropIndex(['instance_id']);
            $table->dropColumn(['odk_key', 'instance_id']);
        });
    }
};
