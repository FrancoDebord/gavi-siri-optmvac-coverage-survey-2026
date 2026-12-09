<?php

namespace App\Services\Quality;

use App\Models\AuditLog;
use App\Models\DataCorrection;
use App\Models\DataQuery;
use App\Models\QueryEvent;
use App\Models\User;
use App\Services\Cleaning\CleanDataService;
use App\Support\DashboardCache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Rappel du caregiver jamais corrigé (voir CaregiverRecall), appliqué aux données existantes :
 *  - correction du rappel déjà validée : annulée, la déclaration d'origine est rétablie (le moteur repasse) ;
 *  - correction du rappel proposée : annulée, sans autre changement de la query ;
 *  - query qui porte sur une question du rappel, ou qui oppose le rappel à l'âge ou à la carte (MAJ_32, MAJ_34) :
 *    clôturée (déclaration conservée), même si d'autres questions sont en cause ; seule exception, une query dont une correction d'une autre question attend sa validation (elle sera
 *    close par cette validation).
 */
class RecallConfirmation
{
    public const CANCELLED = 'Correction du rappel du caregiver annulée : sa déclaration est conservée.';

    public function __construct(private readonly CleanDataService $cleaning) {}

    /**
     * @return array{revoked: int, cancelled: int, confirmed: list<string>, kept: list<string>, errors: list<string>}
     */
    public function run(?User $user = null, bool $dryRun = false): array
    {
        $result = ['revoked' => 0, 'cancelled' => 0, 'confirmed' => [], 'kept' => [], 'errors' => []];

        // 1. Corrections du rappel en vigueur : annulées (la plus récente d'abord ; une correction plus ancienne du rappel
        // remise en vigueur est annulée à son tour).
        $validated = fn () => DataCorrection::where('status', DataCorrection::STATUS_VALIDATED)->whereIn('variable', CaregiverRecall::VARIABLES);
        if ($dryRun) {
            $result['revoked'] = $validated()->count();
        } else {
            $failed = [];
            while ($correction = $validated()->whereNotIn('id', $failed)->orderByDesc('id')->first()) {
                try {
                    $this->cleaning->revoke($correction, $user, 'rappel du caregiver, sa déclaration est conservée.');
                    $result['revoked']++;
                } catch (InvalidArgumentException $e) {
                    $failed[] = $correction->id;
                    $result['errors'][] = 'C-'.str_pad((string) $correction->id, 6, '0', STR_PAD_LEFT).' : '.$e->getMessage();
                }
            }
        }

        // 2. Corrections du rappel proposées : annulées.
        $proposed = DataCorrection::where('status', DataCorrection::STATUS_PROPOSED)->whereIn('variable', CaregiverRecall::VARIABLES)->get();
        $result['cancelled'] = $proposed->count();
        if (! $dryRun) {
            foreach ($proposed as $correction) {
                DB::transaction(function () use ($correction, $user) {
                    $correction->update(['status' => DataCorrection::STATUS_REJECTED, 'decided_by' => $user?->id, 'decided_at' => now(), 'decision_comment' => self::CANCELLED]);
                    if ($correction->data_query_id) {
                        QueryEvent::create(['data_query_id' => $correction->data_query_id, 'user_id' => $user?->id, 'type' => 'correction',
                            'comment' => 'Correction C-'.str_pad((string) $correction->id, 6, '0', STR_PAD_LEFT).' : '.self::CANCELLED]);
                    }
                });
            }
        }

        // 3. Queries qui portent sur une question du rappel : clôturées, sauf si la correction d'une autre question en
        // cause attend sa validation.
        $queries = CaregiverRecall::openQueries()->orderBy('id')->get();
        $pending = DataCorrection::where('status', DataCorrection::STATUS_PROPOSED)->whereIn('data_query_id', $queries->modelKeys())
            ->whereNotIn('variable', CaregiverRecall::VARIABLES)->distinct()->pluck('data_query_id')->flip();
        foreach ($queries as $query) {
            if (isset($pending[$query->id])) {
                $result['kept'][] = $query->code;

                continue;
            }
            $result['confirmed'][] = $query->code;
            $dryRun || $this->close($query, $user);
        }

        if (! $dryRun) {
            DashboardCache::bump();
            AuditLog::record('queries.rappel_confirme', null, ['corrections_annulees_validees' => $result['revoked'],
                'corrections_annulees_proposees' => $result['cancelled'], 'queries_cloturees' => count($result['confirmed']),
                'queries_gardees' => count($result['kept'])]);
        }

        return $result;
    }

    /** Query clôturée : déclaration conservée ; ses corrections proposées éventuelles sont annulées. */
    private function close(DataQuery $query, ?User $user): void
    {
        DB::transaction(function () use ($query, $user) {
            if (DataCorrection::where('data_query_id', $query->id)->where('status', DataCorrection::STATUS_PROPOSED)->exists()) {
                $this->cleaning->decide($query, false, $user, false, self::CANCELLED);
                $this->cleaning->releaseDependents($query, $user, 'La correction proposée dans la query d\'origine a été annulée');
            }
            $from = $query->status;
            $query->forceFill([
                'status' => DataQuery::STATUS_VALIDATED, 'auto_closed' => false, 'closes_as' => null, 'resolved_by_query_id' => null,
                'validated_by' => $user?->id, 'resolved_at' => now(), 'closed_at' => now(),
            ])->save();
            QueryEvent::create(['data_query_id' => $query->id, 'user_id' => $user?->id, 'type' => 'status',
                'from_status' => $from, 'to_status' => DataQuery::STATUS_VALIDATED, 'comment' => CaregiverRecall::CONFIRMED]);
        });
    }
}
