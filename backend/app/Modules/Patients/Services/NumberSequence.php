<?php

namespace App\Modules\Patients\Services;

use Illuminate\Support\Facades\DB;

/** Gap-tolerant, concurrency-safe per-organization counters (MRNs, invoice numbers, ...). */
class NumberSequence
{
    /** Must be called inside a transaction so a rollback does not leave a reused-but-unsaved number. */
    public function next(string $organizationId, string $name): int
    {
        DB::table('document_sequences')->insertOrIgnore(['organization_id' => $organizationId, 'name' => $name, 'value' => 0]);
        // The UPDATE takes the row lock; the read below sees our own increment.
        DB::table('document_sequences')->where('organization_id', $organizationId)->where('name', $name)->increment('value');

        return (int) DB::table('document_sequences')->where('organization_id', $organizationId)->where('name', $name)->value('value');
    }
}
