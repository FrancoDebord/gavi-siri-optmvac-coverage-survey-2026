<?php

use App\Models\DataQuery;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Validation finale définitive : une query conclue après la validation finale d'une correction ne revient plus au
 * binôme (locked_at). Si l'anomalie est toujours détectée, elle est rangée parmi les irrésolubles, les données
 * corrigées restent telles quelles et elle n'apparaît plus chez les binômes ; seul l'administrateur peut la rouvrir.
 *
 * Reprise de l'existant : les queries renvoyées au binôme par la vérification du moteur après une validation finale,
 * et restées sans nouvelle réponse, sont fermées de la même façon.
 */
return new class extends Migration
{
    private const BOUNCES = [
        "Correction appliquée à la base nettoyée, mais l'anomalie est toujours détectée : query renvoyée pour une nouvelle réponse.",
        "Correction validée, mais l'erreur de cette query est toujours détectée",
    ];

    public function up(): void
    {
        Schema::table('data_queries', function (Blueprint $table) {
            $table->timestamp('locked_at')->nullable()->after('closed_at');
        });

        $now = now();
        $candidates = DB::table('data_queries')->where('kind', DataQuery::KIND)->whereIn('status', DataQuery::UNRESOLVED)->pluck('id', 'id');
        foreach ($candidates->chunk(500) as $chunk) {
            // Dernier événement de changement de statut de chaque query : le renvoi par le moteur, sans réponse depuis.
            $last = DB::table('query_events')->whereIn('data_query_id', $chunk->values())->whereNotNull('to_status')
                ->orderBy('id')->get(['data_query_id', 'comment', 'to_status'])->keyBy('data_query_id');
            foreach ($last as $id => $event) {
                $bounced = collect(self::BOUNCES)->contains(fn ($text) => str_starts_with((string) $event->comment, $text));
                if (! $bounced) {
                    continue;
                }
                $from = DB::table('data_queries')->where('id', $id)->value('status');
                DB::table('data_queries')->where('id', $id)->update([
                    'status' => DataQuery::STATUS_UNRESOLVABLE, 'locked_at' => $now, 'resolved_at' => $now, 'closed_at' => $now,
                    'auto_closed' => false, 'updated_at' => $now,
                ]);
                DB::table('query_events')->insert([
                    'data_query_id' => $id, 'type' => 'system', 'from_status' => $from, 'to_status' => DataQuery::STATUS_UNRESOLVABLE,
                    'comment' => DataQuery::LOCKED_EVENT, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('data_queries', function (Blueprint $table) {
            $table->dropColumn('locked_at');
        });
    }
};
