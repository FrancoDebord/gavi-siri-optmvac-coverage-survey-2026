<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historique des soumissions reçues d'ODK : chaque version différente d'une soumission (modification sur Central,
 * changement d'état de revue…) est gardée telle que reçue, jamais écrasée ni supprimée. households garde la version
 * courante ; cette table garde aussi les précédentes. Remplissage de l'existant : php artisan gavi:odk-tables
 * (une ligne « reprise » par soumission déjà en base : les versions écrasées avant cette table ne sont pas connues).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odk_brut_versions', function (Blueprint $table) {
            $table->id();
            $table->string('submission_uuid');
            $table->string('odk_key')->nullable();
            $table->string('instance_id')->nullable(); // meta/instanceID de cette version
            $table->string('form_version')->nullable();
            $table->string('review_state', 30)->nullable();
            $table->string('submitted_at')->nullable(); // date de soumission telle que reçue
            $table->string('source_hash', 64); // empreinte du contenu reçu (NormalizedSubmission::hash)
            $table->string('origin', 20); // import (reçue à la synchronisation) | reprise (déjà en base à la création)
            $table->longText('source_data'); // soumission normalisée, telle que reçue
            $table->longText('raw_data'); // soumission brute (JSON OData de Central, ligne d'export…)
            $table->timestamp('recorded_at');

            $table->unique(['submission_uuid', 'source_hash']);
            $table->index('odk_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odk_brut_versions');
    }
};
