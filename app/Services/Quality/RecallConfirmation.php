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
use Throwable;

/**
 * Rappel du caregiver jamais corrigé (voir CaregiverRecall), appliqué aux données existantes :
 *  - correction du rappel déjà validée : annulée, la déclaration d'origine est rétablie (le moteur repasse) ;
 *  - correction du rappel proposée : annulée, sans autre changement de la query ;
 *  - query qui ne se résout qu'en corrigeant le rappel : clôturée (déclaration conservée).
 */
class RecallConfirmation
{
    public const CANCELLED = 'Correction du rappel du caregiver annulée : sa déclaration est conservée.';

    public function __construct(private readonly CleanDataService $cleaning) {}

    /**
     * @return array{revoked: int, cancelled: int, confirmed: list<string>, errors: list<string>}
     */
    public function run(?User $user = null, bool $dryRun = false): array
    {
        $result = ['revoked' => 0, 'cancelled' => 0, 'confirmed' => [], 'errors' => []];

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

        // 3. Queries qui ne se résolvent qu'en corrigeant le rappel : clôturées.
        $queries = DataQuery::whereNotIn('status', [DataQuery::STATUS_VALIDATED, DataQuery::STATUS_UNRESOLVABLE])
            ->whereNotNull('household_id')->whereIn('variable', CaregiverRecall::VARIABLES)->with('household')->orderBy('id')->get();
        foreach ($queries->groupBy('household_id') as $group) {
            try {
                $clean = $this->cleaning->cleanSubmission($group->first()->household);
            } catch (Throwable) {
                continue;
            }
            foreach ($group->filter(fn (DataQuery $query) => CaregiverRecall::onlyRecall($query, $clean)) as $query) {
                $result['confirmed'][] = $query->code;
                $dryRun || $this->close($query, $user);
            }
        }

        if (! $dryRun) {
            DashboardCache::bump();
            AuditLog::record('queries.rappel_confirme', null, ['corrections_annulees_validees' => $result['revoked'],
                'corrections_annulees_proposees' => $result['cancelled'], 'queries_cloturees' => count($result['confirmed'])]);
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
