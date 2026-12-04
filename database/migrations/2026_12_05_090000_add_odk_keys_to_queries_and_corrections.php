<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KEY / PARENT_KEY ODK de l'élément visé par chaque query et chaque correction (ménage, caregiver, enfant, membre du
 * roster…). PARENT_KEY est vide pour le ménage. Remplissage de l'existant : php artisan gavi:odk-keys
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['data_queries', 'data_corrections'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('odk_key')->nullable()->after('instance_path');
                $table->string('odk_parent_key')->nullable()->after('odk_key');
                $table->index('odk_key');
            });
        }
    }

    public function down(): void
    {
        foreach (['data_queries', 'data_corrections'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['odk_key']);
                $table->dropColumn(['odk_key', 'odk_parent_key']);
            });
        }
    }
};
