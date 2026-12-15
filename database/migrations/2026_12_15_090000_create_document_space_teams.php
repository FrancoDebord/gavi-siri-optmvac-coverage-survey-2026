<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Binômes propres à un espace de factures et rapports hors enquête (autres projets) : définis par le gestionnaire,
 * choisis par l'agent au dépôt, ils servent au suivi (qui a déposé quoi) comme les binômes de l'enquête.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_space_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_space_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('members', 500)->nullable(); // noms des membres, séparés par des virgules
            $table->timestamps();
            $table->unique(['document_space_id', 'name']);
        });

        Schema::table('agent_documents', function (Blueprint $table) {
            $table->foreignId('space_team_id')->nullable()->after('team_id')->constrained('document_space_teams')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agent_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('space_team_id');
        });
        Schema::dropIfExists('document_space_teams');
    }
};
