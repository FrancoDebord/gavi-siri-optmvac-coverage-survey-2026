<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Options choisies à la demande d'un export (ex. noms de groupes dans les colonnes, comme l'option d'ODK Central).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_exports', function (Blueprint $table) {
            $table->json('options')->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('data_exports', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
