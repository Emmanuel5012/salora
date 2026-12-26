<?php

namespace App\Modules\Laboratory\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Laboratory\Exceptions\LabException;
use App\Modules\Laboratory\Models\CriticalResultAlert;
use App\Modules\Laboratory\Models\LabQualityControl;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabResult;
use App\Modules\Laboratory\Models\LabResultVerification;
use App\Modules\Laboratory\Models\LabSample;
use App\Modules\Laboratory\Models\LabSampleEvent;
use App\Modules\Laboratory\Models\LabTest;
use App\Modules\Laboratory\Models\LabTestParameter;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\NumberSequence;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The laboratory pipeline: request -> collect -> receive -> enter results -> verify (second person) -> report.
 * Safety rules enforced here: results only against a received, non-rejected sample; a failed QC blocks entry;
 * a second person must verify; corrections supersede (never overwrite); critical values raise an alert that
 * must be acknowledged.
 */
class LabWorkflow
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSequence $sequences,
        private readonly ReferenceRangeEvaluator $ranges,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------------ requests

    public const OVERRIDE_MIN_LENGTH = 15;

    /**
     * @param  array<int,string>  $testIds
     *
     * Ordering a test the patient already has open (ordered, collected, or resulted but not yet verified) is stopped with 409 `duplicate_test`
     * unless the orderer gives a reason, which is stored on the request and audited. Completed and cancelled orders do not count.
     */
    public function createRequest(array $data, array $testIds, User $actor, ?string $duplicateOverrideReason = null): LabRequest
    {
        $tests = $this->activeTests($testIds);
        $duplicates = $this->openDuplicates($data['patient_id'], $tests->pluck('id')->all(), null);
        $this->assertDuplicatesJustified($duplicates, $duplicateOverrideReason);

        return DB::transaction(function () use ($data, $tests, $actor, $duplicates, $duplicateOverrideReason) {
            $request = new LabRequest($data + ['status' => 'ordered', 'ordered_by' => $actor->id,
                'request_number' => 'LAB-'.str_pad((string) $this->sequences->next($this->tenant->requireId(), 'lab-request'), 6, '0', STR_PAD_LEFT),
                'duplicate_override_reason' => $duplicates ? trim((string) $duplicateOverrideReason) : null]);
            $request->save();
            foreach ($tests as $test) {
                $this->addItem($request, $test);
            }
            if ($duplicates) {
                $this->audit->record('lab_request.duplicate_override', ['entity_type' => 'lab_request', 'entity_id' => $request->id, 'facility_id' => $request->facility_id,
                    'justification' => $duplicateOverrideReason, 'changes' => ['duplicate_count' => count($duplicates)]]);
            }

            return $request;
        });
    }

    /** Add tests to a request that is still open. A completed request is closed: order the new tests on a new request. */
    public function addTests(LabRequest $request, array $testIds, User $actor, ?string $duplicateOverrideReason = null): LabRequest
    {
        $tests = $this->activeTests($testIds);

        return DB::transaction(function () use ($request, $tests, $duplicateOverrideReason) {
            $request = LabRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! in_array($request->status, ['ordered', 'collected', 'in_progress'], true)) {
                throw new LabException('request_closed', "A {$request->status} request cannot take more tests. Order them on a new request.", 409);
            }
            $live = LabRequestItem::query()->where('request_id', $request->id)->where('status', '!=', 'cancelled')->pluck('test_id')->all();
            if ($already = $tests->first(fn ($t) => in_array($t->id, $live, true))) {
                throw new LabException('already_on_request', "{$already->name} is already on this request.", 422);
            }
            $duplicates = $this->openDuplicates($request->patient_id, $tests->pluck('id')->all(), $request->id);
            $this->assertDuplicatesJustified($duplicates, $duplicateOverrideReason);

            foreach ($tests as $test) {
                $cancelled = LabRequestItem::query()->where('request_id', $request->id)->where('test_id', $test->id)->where('status', 'cancelled')->first();
                if ($cancelled) {   // (request, test) is unique: a cancelled line is brought back with a fresh price and due time
                    $cancelled->forceFill(['status' => 'pending', 'cancel_reason' => null, 'test_name' => $test->name, 'price_minor' => $test->price_minor,
                        'due_at' => $test->turnaround_hours ? now()->addHours($test->turnaround_hours) : null])->save();
                } else {
                    $this->addItem($request, $test);
                }
            }
            if ($duplicates) {
                $this->audit->record('lab_request.duplicate_override', ['entity_type' => 'lab_request', 'entity_id' => $request->id, 'facility_id' => $request->facility_id,
                    'justification' => $duplicateOverrideReason, 'changes' => ['duplicate_count' => count($duplicates)]]);
            }
            $this->audit->record('lab_request.tests_added', ['entity_type' => 'lab_request', 'entity_id' => $request->id, 'facility_id' => $request->facility_id,
                'changes' => ['count' => $tests->count()]]);

            return $request;
        });
    }

    /**
     * Cancel one test while it has no results and is not billed. Cancelling the last open test closes the request: cancelled when nothing was
     * ever verified, completed when something was.
     */
    public function cancelItem(LabRequestItem $item, string $reason): LabRequest
    {
        return DB::transaction(function () use ($item, $reason) {
            $request = LabRequest::query()->whereKey($item->request_id)->lockForUpdate()->firstOrFail();
            $item = LabRequestItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'pending' || LabResult::query()->where('request_item_id', $item->id)->exists()) {
                throw new LabException('cannot_cancel', 'A test with results cannot be cancelled. Correct the result instead.', 409);
            }
            $billed = DB::table('invoice_items as ii')->join('invoices as inv', 'inv.id', '=', 'ii.invoice_id')->where('ii.organization_id', $item->organization_id)
                ->where('ii.source_type', 'lab_request_item')->where('ii.source_id', $item->id)->where('inv.status', '!=', 'void')->exists();
            if ($billed) {
                throw new LabException('already_billed', 'This test is on an invoice. Void or adjust the invoice first.', 409);
            }
            $item->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();
            $this->audit->record('lab_request_item.cancelled', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id, 'facility_id' => $request->facility_id, 'justification' => $reason]);

            $items = LabRequestItem::query()->where('request_id', $request->id)->get();
            if ($items->every(fn ($i) => $i->status === 'cancelled')) {
                $request->forceFill(['status' => 'cancelled', 'cancel_reason' => 'Every test was cancelled.'])->save();
            } elseif ($items->whereNotIn('status', ['verified', 'cancelled'])->isEmpty()) {
                $request->forceFill(['status' => 'completed'])->save();
            }

            return $request;
        });
    }

    /** @return Collection<int, LabTest> */
    private function activeTests(array $testIds): Collection
    {
        $ids = array_values(array_unique($testIds));
        $tests = LabTest::query()->whereIn('id', $ids)->where('is_active', true)->get();
        if ($tests->count() !== count($ids) || $ids === []) {
            throw new LabException('unknown_test', 'One or more tests do not exist or are inactive.', 422);
        }

        return $tests;
    }

    private function addItem(LabRequest $request, LabTest $test): LabRequestItem
    {
        return LabRequestItem::query()->create(['request_id' => $request->id, 'test_id' => $test->id, 'test_name' => $test->name, 'price_minor' => $test->price_minor,
            'status' => 'pending', 'due_at' => $test->turnaround_hours ? now()->addHours($test->turnaround_hours) : null]);
    }

    /** @return array<int, array{test: string, request_number: ?string, ordered_at: string}> */
    private function openDuplicates(string $patientId, array $testIds, ?string $exceptRequestId): array
    {
        return LabRequestItem::query()->whereIn('test_id', $testIds)->whereIn('status', ['pending', 'resulted'])
            ->whereIn('request_id', LabRequest::query()->where('patient_id', $patientId)->whereIn('status', ['ordered', 'collected', 'in_progress'])
                ->when($exceptRequestId, fn ($q) => $q->where('id', '!=', $exceptRequestId))->select('id'))
            ->get()->map(fn ($i) => ['test' => $i->test_name, 'request_number' => LabRequest::query()->whereKey($i->request_id)->value('request_number'),
                'ordered_at' => $i->created_at->toIso8601String()])->all();
    }

    private function assertDuplicatesJustified(array $duplicates, ?string $reason): void
    {
        if ($duplicates && ($reason === null || mb_strlen(trim($reason)) < self::OVERRIDE_MIN_LENGTH)) {
            throw new LabException('duplicate_test', 'The patient already has one of these tests on order. Review, or order again with a clinical reason.', 409, ['duplicates' => $duplicates]);
        }
    }

    public function cancel(LabRequest $request, string $reason): LabRequest
    {
        if (! in_array($request->status, ['ordered', 'collected'], true) || LabResult::query()->whereIn('request_item_id', LabRequestItem::query()->where('request_id', $request->id)->select('id'))->exists()) {
            throw new LabException('cannot_cancel', 'A request with results cannot be cancelled.', 409);
        }
        $request->fill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();
        LabRequestItem::query()->where('request_id', $request->id)->update(['status' => 'cancelled']);

        return $request;
    }

    // ------------------------------------------------------------------ samples

    /** @return Collection<int, LabSample> */
    public function collectSamples(LabRequest $request, User $actor): Collection
    {
        if (! in_array($request->status, ['ordered', 'collected', 'in_progress'], true)) {
            throw new LabException('request_closed', "A {$request->status} request cannot have samples collected.", 409);
        }

        return DB::transaction(function () use ($request, $actor) {
            $needed = LabRequestItem::query()->where('request_id', $request->id)->where('status', 'pending')->pluck('test_id')
                ->map(fn ($id) => LabTest::query()->find($id)->specimen_type)->unique();
            $active = LabSample::query()->where('request_id', $request->id)->whereNotIn('status', ['rejected', 'disposed'])->pluck('specimen_type');
            $missing = $needed->diff($active)->values();
            if ($missing->isEmpty()) {
                throw new LabException('nothing_to_collect', 'Every required sample has already been collected.', 409);
            }

            $samples = $missing->map(function ($type) use ($request, $actor) {
                $day = now()->format('Ymd');
                $sample = LabSample::query()->create(['request_id' => $request->id, 'specimen_type' => $type, 'status' => 'collected', 'collected_at' => now(),
                    'collected_by' => $actor->id, 'accession_number' => 'ACC-'.$day.'-'.str_pad((string) $this->sequences->next($this->tenant->requireId(), "accession-{$day}"), 4, '0', STR_PAD_LEFT)]);
                $this->event($sample, 'collected', $actor);

                return $sample;
            });
            if ($request->status === 'ordered') {
                $request->forceFill(['status' => 'collected'])->save();
            }

            return $samples;
        });
    }

    public function receiveSample(LabSample $sample, User $actor): LabSample
    {
        if ($sample->status !== 'collected') {
            throw new LabException('invalid_transition', "A {$sample->status} sample cannot be received.", 422);
        }
        $sample->forceFill(['status' => 'received', 'received_at' => now(), 'received_by' => $actor->id])->save();
        $this->event($sample, 'received', $actor);

        return $sample;
    }

    public function rejectSample(LabSample $sample, string $reason, User $actor): LabSample
    {
        if (! in_array($sample->status, ['collected', 'received'], true)) {
            throw new LabException('invalid_transition', "A {$sample->status} sample cannot be rejected.", 422);
        }
        $sample->forceFill(['status' => 'rejected', 'rejection_reason' => $reason])->save();
        $this->event($sample, 'rejected', $actor, $reason);

        return $sample;
    }

    // ------------------------------------------------------------------ results

    /** @param array<int, array{parameter_id: string, value: string|int|float}> $entries */
    public function enterResults(LabRequestItem $item, array $entries, User $actor): Collection
    {
        return DB::transaction(function () use ($item, $entries, $actor) {
            // Lock the item so two simultaneous entries cannot both pass the status check.
            $item = LabRequestItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $request = LabRequest::query()->findOrFail($item->request_id);
            if ($item->status !== 'pending') {
                throw new LabException('results_already_entered', 'Results exist for this test. Use a correction.', 409);
            }
            $test = LabTest::query()->findOrFail($item->test_id);
            if ($test->kind === 'microbiology') {
                throw new LabException('use_microbiology_entry', 'This is a culture and sensitivity test: enter it with the microbiology report.', 409);
            }
            $sample = LabSample::query()->where('request_id', $request->id)->where('specimen_type', $test->specimen_type)
                ->whereIn('status', ['received', 'processing'])->first();
            if (! $sample) {
                throw new LabException('sample_not_received', 'There is no received, accepted sample for this test.', 409);
            }

            $parameters = LabTestParameter::query()->where('test_id', $test->id)->get()->keyBy('id');
            $given = collect($entries)->keyBy('parameter_id');
            if ($given->count() !== count($entries) || $given->keys()->diff($parameters->keys())->isNotEmpty()) {
                throw new LabException('invalid_parameter', 'Each parameter must belong to the test and appear once.', 422);
            }
            $missing = $parameters->keys()->diff($given->keys());
            if ($missing->isNotEmpty()) {
                throw new LabException('incomplete_results', 'Every parameter of the test needs a value.', 422, ['missing_parameter_ids' => $missing->values()->all()]);
            }
            foreach ($parameters as $parameter) {
                $this->assertQcPassing($parameter, $request->facility_id);
            }

            $patient = Patient::query()->findOrFail($request->patient_id);
            // After a rejected verification the test is re-entered: the new rows supersede the rejected ones.
            $previous = $this->currentResults($item)->keyBy('parameter_id');
            $rows = collect();
            foreach ($parameters as $id => $parameter) {
                $prior = $previous->get($id);
                $rows->push($this->record($parameter, $given[$id]['value'], $item, $patient, $request, $actor, $prior?->id,
                    $prior ? 'Re-entered after verification was rejected' : null, $given[$id]['comment'] ?? null));
            }
            $item->forceFill(['status' => 'resulted'])->save();
            if ($sample->status === 'received') {
                $sample->forceFill(['status' => 'processing'])->save();
                $this->event($sample, 'processing', $actor);
            }
            if (in_array($request->status, ['collected', 'ordered'], true)) {
                $request->forceFill(['status' => 'in_progress'])->save();
            }
            $this->tryAutoVerify($item, $test, $rows, $actor);

            return $rows;
        });
    }

    /** Replace a result. The old row stays; the new row points at it and must be verified again. */
    public function correct(LabResult $result, string $value, string $reason, User $actor, ?string $comment = null): LabResult
    {
        try {
            return $this->correctLocked($result, $value, $reason, $actor, $comment);
        } catch (UniqueConstraintViolationException) {
            // The unique index on supersedes_id is the backstop if two corrections race past the lock.
            throw new LabException('already_superseded', 'This result has already been corrected. Correct the latest one.', 409);
        }
    }

    private function correctLocked(LabResult $result, string $value, string $reason, User $actor, ?string $comment): LabResult
    {
        return DB::transaction(function () use ($result, $value, $reason, $actor, $comment) {
            $item = LabRequestItem::query()->whereKey($result->request_item_id)->lockForUpdate()->firstOrFail();
            if (LabResult::query()->where('supersedes_id', $result->id)->exists()) {
                throw new LabException('already_superseded', 'This result has already been corrected. Correct the latest one.', 409);
            }
            if (! in_array($item->status, ['resulted', 'verified'], true)) {
                throw new LabException('invalid_transition', "Results of a {$item->status} test cannot be corrected.", 409);
            }
            $request = LabRequest::query()->findOrFail($item->request_id);
            $parameter = LabTestParameter::query()->findOrFail($result->parameter_id);
            $this->assertQcPassing($parameter, $request->facility_id);

            $new = $this->record($parameter, $value, $item, Patient::query()->findOrFail($request->patient_id), $request, $actor, $result->id, $reason, $comment);
            $item->forceFill(['status' => 'resulted'])->save();   // needs a fresh verification
            if ($request->status === 'completed') {
                $request->forceFill(['status' => 'in_progress'])->save();
            }
            $this->audit->record('lab_result.corrected', ['entity_type' => 'lab_result', 'entity_id' => $new->id, 'facility_id' => $request->facility_id,
                'justification' => $reason, 'changes' => ['supersedes' => $result->id]]);

            return $new;
        });
    }

    public function verify(LabRequestItem $item, string $outcome, ?string $comment, User $actor, bool $deltaReviewed = false): LabRequestItem
    {
        return DB::transaction(function () use ($item, $outcome, $comment, $actor, $deltaReviewed) {
            if ($item->status !== 'resulted') {
                throw new LabException('invalid_transition', "A {$item->status} test cannot be verified.", 409);
            }
            $current = $this->currentResults($item);
            if ($this->needsSecondPerson($item, $actor)) {
                throw new LabException('second_person_required', 'Results must be verified by someone other than the person who entered them.', 403);
            }
            if ($outcome === 'approved' && $current->contains(fn ($r) => $r->delta_flag) && ! $deltaReviewed) {
                throw new LabException('delta_review_required', 'A result changed by more than the laboratory\'s limit since the last verified value. Confirm you have reviewed it (delta_reviewed) before approving.', 409,
                    ['flagged' => $current->filter(fn ($r) => $r->delta_flag)->map(fn ($r) => ['parameter_id' => $r->parameter_id, 'previous' => $r->delta_previous, 'change_percent' => $r->delta_change_percent])->values()->all()]);
            }
            LabResultVerification::query()->create(['request_item_id' => $item->id, 'outcome' => $outcome, 'verified_by' => $actor->id,
                'comment' => $comment, 'verified_at' => now(), 'delta_reviewed' => $deltaReviewed && $current->contains(fn ($r) => $r->delta_flag)]);
            $item->forceFill(['status' => $outcome === 'approved' ? 'verified' : 'pending'])->save();
            $this->audit->record('lab_result.'.($outcome === 'approved' ? 'verified' : 'rejected'), ['entity_type' => 'lab_request_item', 'entity_id' => $item->id,
                'justification' => $comment]);

            $request = LabRequest::query()->findOrFail($item->request_id);
            $open = LabRequestItem::query()->where('request_id', $request->id)->whereNotIn('status', ['verified', 'cancelled'])->exists();
            if (! $open && $request->status !== 'completed') {
                $request->forceFill(['status' => 'completed'])->save();
            }

            return $item;
        });
    }

    /** Whether this person entered any of the current results, so that somebody else has to verify them. */
    public function needsSecondPerson(LabRequestItem $item, User $actor): bool
    {
        if (! config('salora.lab.require_second_person', true)) {
            return false;
        }
        $micro = \App\Modules\Laboratory\Models\MicroReport::query()->where('request_item_id', $item->id)->orderByDesc('version')->first();

        return $this->currentResults($item)->contains(fn ($r) => (int) $r->entered_by === $actor->id) || ($micro && (int) $micro->entered_by === $actor->id);
    }

    /** @return Collection<int, LabResult> the latest (non-superseded) result per parameter */
    public function currentResults(LabRequestItem $item): Collection
    {
        $all = LabResult::query()->where('request_item_id', $item->id)->orderBy('entered_at')->get();
        $superseded = $all->pluck('supersedes_id')->filter()->all();

        return $all->reject(fn ($r) => in_array($r->id, $superseded, true))->values();
    }

    // ------------------------------------------------------------------ quality control

    public function recordQc(array $data, User $actor): LabQualityControl
    {
        $outcome = ($data['measured_value'] >= $data['acceptable_low'] && $data['measured_value'] <= $data['acceptable_high']) ? 'pass' : 'fail';

        return LabQualityControl::query()->create($data + ['outcome' => $outcome, 'performed_by' => $actor->id, 'performed_at' => now()]);
    }

    /**
     * Patient results need a recent PASSING quality-control run for the parameter at this facility. A failed latest
     * run always blocks; with `qc_required` (default) a missing or stale run blocks too.
     */
    private function assertQcPassing(LabTestParameter $parameter, string $facilityId): void
    {
        if ($problem = $this->qcProblem($parameter, $facilityId)) {
            throw $problem;
        }
    }

    /** Why patient results cannot be reported for this parameter right now, or null when quality control is in order. */
    public function qcProblem(LabTestParameter $parameter, string $facilityId): ?LabException
    {
        $latest = LabQualityControl::query()->where('parameter_id', $parameter->id)->where('facility_id', $facilityId)->orderByDesc('performed_at')->orderByDesc('id')->first();
        if ($latest && $latest->outcome === 'fail') {
            return new LabException('qc_failed', "The latest quality-control run for {$parameter->name} failed. Repeat QC successfully before reporting patient results.", 409);
        }
        if (config('salora.lab.qc_required', true)) {
            $hours = (int) config('salora.lab.qc_max_age_hours', 24);
            if (! $latest || $latest->performed_at->lt(now()->subHours($hours))) {
                return new LabException('qc_required', "No passing quality-control run for {$parameter->name} in the last {$hours} hours. Run QC before reporting patient results.", 409);
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ internals

    private function record(LabTestParameter $parameter, mixed $raw, LabRequestItem $item, Patient $patient, LabRequest $request, User $actor, ?string $supersedes, ?string $reason, ?string $comment = null): LabResult
    {
        $value = trim((string) $raw);
        $numeric = null;
        $flag = 'unflagged';
        $reference = null;

        if ($parameter->result_type === 'numeric') {
            if (! is_numeric($value)) {
                throw new LabException('invalid_value', "{$parameter->name} needs a numeric value.", 422);
            }
            $numeric = (float) $value;
            $ageDays = (int) $patient->date_of_birth->diffInDays(now());
            ['flag' => $flag, 'reference_text' => $reference] = $this->ranges->evaluate($parameter, $numeric, $patient->sex, $ageDays);
        } elseif ($parameter->result_type === 'option' && ! in_array($value, $parameter->options ?? [], true)) {
            throw new LabException('invalid_value', "{$parameter->name} must be one of: ".implode(', ', $parameter->options ?? []), 422);
        }

        [$deltaFlag, $deltaPrevious, $deltaPercent] = $numeric === null ? [false, null, null] : $this->deltaCheck($parameter, $patient->id, $item->id, $numeric);
        $result = LabResult::query()->create(['request_item_id' => $item->id, 'parameter_id' => $parameter->id, 'patient_id' => $patient->id, 'value' => $value,
            'delta_flag' => $deltaFlag, 'delta_previous' => $deltaPrevious, 'delta_change_percent' => $deltaPercent,
            'numeric_value' => $numeric, 'unit' => $parameter->unit, 'flag' => $flag, 'reference_text' => $reference, 'supersedes_id' => $supersedes,
            'correction_reason' => $reason, 'entered_by' => $actor->id, 'entered_at' => now(),
            'comment' => $comment !== null && trim($comment) !== '' ? trim($comment) : null]);

        if (in_array($flag, ['critical_low', 'critical_high'], true)) {
            CriticalResultAlert::query()->create(['facility_id' => $request->facility_id, 'patient_id' => $patient->id, 'result_id' => $result->id,
                'request_id' => $request->id, 'ordered_by' => $request->ordered_by, 'status' => 'open',
                'summary' => "Critical {$parameter->name}: {$value} {$parameter->unit} ({$flag})"]);
            if ($request->ordered_by) {
                \App\Modules\Communication\Services\Notifier::safely(fn () => app(\App\Modules\Communication\Services\Notifier::class)->toUser((int) $request->ordered_by, 'critical_result',
                    'A critical lab result needs acknowledgement', 'Open the critical results list. The value is shown once the laboratory has verified it.', 'lab_request', $request->id, $request->facility_id));
            }
        }

        return $result;
    }

    /**
     * Compare a numeric value with the same patient's last VERIFIED value of that parameter (within `salora.lab.delta_window_days`, default 30). The limit is the
     * laboratory's own, set on the parameter (`delta_percent`); a parameter without one is never flagged.
     *
     * @return array{0: bool, 1: ?float, 2: ?float} flagged, previous value, percentage change
     */
    private function deltaCheck(LabTestParameter $parameter, string $patientId, string $itemId, float $value): array
    {
        if ($parameter->delta_percent === null) {
            return [false, null, null];
        }
        $window = now()->subDays((int) config('salora.lab.delta_window_days', 30));
        $previous = LabResult::query()->where('patient_id', $patientId)->where('parameter_id', $parameter->id)->where('request_item_id', '!=', $itemId)->whereNotNull('numeric_value')
            ->where('entered_at', '>=', $window)->whereIn('request_item_id', LabRequestItem::query()->where('status', 'verified')->select('id'))
            ->whereNotIn('id', LabResult::query()->whereNotNull('supersedes_id')->select('supersedes_id'))->orderByDesc('entered_at')->orderByDesc('id')->first();
        if (! $previous || (float) $previous->numeric_value === 0.0) {
            return [false, $previous?->numeric_value, null];
        }
        $change = round(($value - (float) $previous->numeric_value) / abs((float) $previous->numeric_value) * 100, 1);

        return [abs($change) > (float) $parameter->delta_percent, (float) $previous->numeric_value, $change];
    }

    /**
     * Auto-verification, only where the organization has switched it on (`salora.lab.auto_verification`, off by default) AND the laboratory marked this test
     * `auto_verify`: every value must sit inside a range the laboratory configured (flag `normal`), none may be delta-flagged, and QC already had to pass to
     * enter the results. Anything else waits for a second person. The verification is recorded as automatic and audited.
     */
    private function tryAutoVerify(LabRequestItem $item, LabTest $test, Collection $rows, User $actor): void
    {
        if (! config('salora.lab.auto_verification', false) || ! $test->auto_verify || $test->kind !== 'standard') {
            return;
        }
        if ($rows->isEmpty() || $rows->contains(fn ($r) => $r->flag !== 'normal' || $r->delta_flag)) {
            return;
        }
        LabResultVerification::query()->create(['request_item_id' => $item->id, 'outcome' => 'approved', 'verified_by' => $actor->id, 'comment' => 'Auto-verified: every value is inside the laboratory\'s own range.',
            'verified_at' => now(), 'auto' => true]);
        $item->forceFill(['status' => 'verified'])->save();
        $this->audit->record('lab_result.auto_verified', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id]);
        $request = LabRequest::query()->findOrFail($item->request_id);
        if (! LabRequestItem::query()->where('request_id', $request->id)->whereNotIn('status', ['verified', 'cancelled'])->exists() && $request->status !== 'completed') {
            $request->forceFill(['status' => 'completed'])->save();
        }
    }

    private function event(LabSample $sample, string $event, User $actor, ?string $note = null): void
    {
        LabSampleEvent::query()->create(['sample_id' => $sample->id, 'event' => $event, 'actor_user_id' => $actor->id, 'note' => $note]);
    }
}
