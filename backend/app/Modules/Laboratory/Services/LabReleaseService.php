<?php

namespace App\Modules\Laboratory\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Laboratory\Exceptions\LabException;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabResultRelease;
use App\Modules\Laboratory\Models\LabResultVerification;
use Illuminate\Support\Facades\DB;

/** A clinician decides, test by test, when the patient may read a result. */
class LabReleaseService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function release(LabRequestItem $item, ?string $message, User $actor): LabResultRelease
    {
        return DB::transaction(function () use ($item, $message, $actor) {
            $item = LabRequestItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $verification = $item->status === 'verified' ? $this->verification($item) : null;
            if (! $verification) {
                throw new LabException('not_verified', 'Only a verified result can be released to the patient.', 409);
            }
            if ($existing = LabResultRelease::query()->where('verification_id', $verification->id)->first()) {
                return $existing;                                      // pressing twice changes nothing
            }
            $release = LabResultRelease::query()->create(['request_item_id' => $item->id, 'verification_id' => $verification->id, 'message' => $message, 'released_by' => $actor->id, 'released_at' => now()]);
            $this->audit->record('lab_result.released_to_patient', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id, 'facility_id' => LabRequest::query()->whereKey($item->request_id)->value('facility_id')]);

            return $release;
        });
    }

    /** Hides it again, for example when it was released by mistake. */
    public function withdraw(LabRequestItem $item, string $reason): void
    {
        DB::transaction(function () use ($item, $reason) {
            if (LabResultRelease::query()->where('request_item_id', $item->id)->delete() > 0) {
                $this->audit->record('lab_result.release_withdrawn', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id, 'facility_id' => LabRequest::query()->whereKey($item->request_id)->value('facility_id'), 'justification' => $reason]);
            }
        });
    }

    /** The release that is in force: the test is verified now, and the release is of that very verification. */
    public function standing(LabRequestItem $item): ?LabResultRelease
    {
        $verification = $item->status === 'verified' ? $this->verification($item) : null;

        return $verification ? LabResultRelease::query()->where('verification_id', $verification->id)->first() : null;
    }

    private function verification(LabRequestItem $item): ?LabResultVerification
    {
        return LabResultVerification::query()->where('request_item_id', $item->id)->where('outcome', 'approved')->orderByDesc('verified_at')->orderByDesc('id')->first();
    }
}
