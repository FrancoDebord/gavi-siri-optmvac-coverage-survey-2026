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
use Throwable;

/**
 * Rappel du caregiver jamais corrigé (voir CaregiverRecall), appliqué aux queries existantes :
 *  - query qui ne se résout qu'en corrigeant le rappel : confirmée et fermée (valeur conservée), ses corrections
 *    proposées refusées ;
 *  - autre query avec une correction proposée sur le rappel : cette correction est refusée ; s'il n'en reste aucune,
 *    la query revient au binôme (corriger l'autre valeur en cause ou confirmer).
 */
class RecallConfirmation
{
    public const REJECTED = 'Correction du rappel du caregiver refusée : sa déclaration est conservée.';

    public function __construct(private readonly CleanDataService $cleaning) {}

    /**
     * @return array{confirmed: list<string>, returned: list<string>, rejected: int, validated_recall: int}
     */
    public function run(?User $user = null, bool $dryRun = false): array
    {
        $open = fn () => DataQuery::whereNotIn('status', [DataQuery::STATUS_VALIDATED, DataQuery::STATUS_UNRESOLVABLE])->whereNotNull('household_id');
        $withRecallCorrection = DataCorrection::where('status', DataCorrection::STATUS_PROPOSED)->whereIn('variable', CaregiverRecall::VARIABLES)
            ->whereNotNull('data_query_id')->select('data_query_id');
        $queries = $open()->where(fn ($q) => $q->whereIn('variable', CaregiverRecall::VARIABLES)->orWhereIn('id', $withRecallCorrection))
            ->with('household')->orderBy('id')->get();

        $result = ['confirmed' => [], 'returned' => [], 'rejected' => 0,
            // Corrections du rappel déjà appliquées : signalées, non annulées.
            'validated_recall' => DataCorrection::where('status', DataCorrection::STATUS_VALIDATED)->whereIn('variable', CaregiverRecall::VARIABLES)->count()];
        foreach ($queries->groupBy('household_id') as $group) {
            try {
                $clean = $this->cleaning->cleanSubmission($group->first()->household);
            } catch (Throwable) {
                continue;
            }
            foreach ($group as $query) {
                $recallRows = DataCorrection::where('data_query_id', $query->id)->where('status', DataCorrection::STATUS_PROPOSED)
                    ->whereIn('variable', CaregiverRecall::VARIABLES)->get();
                if (CaregiverRecall::onlyRecall($query, $clean)) {
                    $result['confirmed'][] = $query->code;
                    $result['rejected'] += $recallRows->count();
                    $dryRun || $this->confirm($query, $user);
                } elseif ($recallRows->isNotEmpty()) {
                    $result['rejected'] += $recallRows->count();
                    $others = DataCorrection::where('data_query_id', $query->id)->where('status', DataCorrection::STATUS_PROPOSED)
                        ->whereNotIn('variable', CaregiverRecall::VARIABLES)->exists();
                    if (! $others) {
                        $result['returned'][] = $query->code;
                    }
                    $dryRun || $this->rejectRecall($query, $recallRows->pluck('id')->all(), $others, $user);
                }
            }
        }
        if (! $dryRun) {
            DashboardCache::bump();
            AuditLog::record('queries.rappel_confirme', null, ['confirmees' => count($result['confirmed']), 'renvoyees' => count($result['returned']), 'corrections_refusees' => $result['rejected']]);
        }

        return $result;
    }

    /** Query confirmée et fermée : déclaration conservée, corrections proposées refusées. */
    private function confirm(DataQuery $query, ?User $user): void
    {
        DB::transaction(function () use ($query, $user) {
            if (DataCorrection::where('data_query_id', $query->id)->where('status', DataCorrection::STATUS_PROPOSED)->exists()) {
                $this->cleaning->decide($query, false, $user, false, self::REJECTED);
                $this->cleaning->releaseDependents($query, $user, 'La correction proposée dans la query d\'origine a été refusée');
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

    /** Corrections du rappel refusées ; sans autre correction proposée, la query revient au binôme. */
    private function rejectRecall(DataQuery $query, array $ids, bool $others, ?User $user): void
    {
        DB::transaction(function () use ($query, $ids, $others, $user) {
            DataCorrection::whereKey($ids)->update(['status' => DataCorrection::STATUS_REJECTED, 'decided_by' => $user?->id,
                'decided_at' => now(), 'decision_comment' => self::REJECTED]);
            if ($others || ! in_array($query->status, [DataQuery::STATUS_CORRECTED, DataQuery::STATUS_SUPERVISED], true)) {
                QueryEvent::create(['data_query_id' => $query->id, 'user_id' => $user?->id, 'type' => 'correction', 'comment' => self::REJECTED]);

                return;
            }
            $this->cleaning->releaseDependents($query, $user, 'La correction proposée dans la query d\'origine a été refusée');
            $from = $query->status;
            $query->forceFill([
                'status' => $query->assigned_to ? DataQuery::STATUS_SENT : DataQuery::STATUS_OPEN, 'closes_as' => null,
                'responded_by' => null, 'responded_at' => null, 'supervised_by' => null, 'supervised_at' => null,
            ])->save();
            QueryEvent::create(['data_query_id' => $query->id, 'user_id' => $user?->id, 'type' => 'status', 'from_status' => $from, 'to_status' => $query->status,
                'comment' => self::REJECTED.' Corrigez l\'autre valeur en cause, ou confirmez la valeur.']);
        });
    }
}
