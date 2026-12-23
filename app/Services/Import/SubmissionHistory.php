<?php

namespace App\Services\Import;

use App\Services\Cleaning\SourceSnapshot;
use Illuminate\Support\Facades\DB;

/**
 * Historique des versions reçues d'ODK (table odk_brut_versions) : une ligne par contenu différent d'une soumission,
 * ajoutée et jamais modifiée. Une version déjà connue (même empreinte) n'est pas réécrite.
 */
final class SubmissionHistory
{
    public const TABLE = 'odk_brut_versions';

    public const ORIGIN_IMPORT = 'import';

    public const ORIGIN_BACKFILL = 'reprise';

    /** @return bool true si la version était nouvelle */
    public static function record(NormalizedSubmission $s, string $origin = self::ORIGIN_IMPORT, ?string $odkKey = null): bool
    {
        return DB::table(self::TABLE)->insertOrIgnore([
            'submission_uuid' => $s->uuid,
            'odk_key' => $odkKey ?? OdkKeys::root($s->raw, $s->uuid),
            'instance_id' => OdkKeys::instanceId($s->raw),
            'form_version' => $s->formVersion,
            'review_state' => $s->reviewState,
            'submitted_at' => $s->submittedAt,
            'source_hash' => $s->hash(),
            'origin' => $origin,
            'source_data' => json_encode(SourceSnapshot::serialize($s), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'raw_data' => json_encode($s->raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'recorded_at' => now(),
        ]) > 0;
    }
}
