<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\ClaimSettlement;
use App\Modules\Finance\Models\Insurer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\PatientPolicy;
use App\Modules\Finance\Services\ClaimForm;
use App\Modules\Finance\Services\InsuranceService;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class InsuranceController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly InsuranceService $insurance, private readonly ClaimForm $forms, private readonly AuditLogger $audit) {}

    // ---------------------------------------------------------------- insurers and policies

    public function insurers(): JsonResponse
    {
        abort_unless(Gate::any(['insurance.manage', 'billing.view']), 403);

        return response()->json(['data' => Insurer::query()->orderBy('name')->get()]);
    }

    public function createInsurer(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_.-]+$/', Rule::unique('insurers', 'code')->where('organization_id', $this->tenant->id())],
            'name' => ['required', 'string', 'max:255'], 'type' => ['required', Rule::in(['hmo', 'insurer', 'corporate', 'government'])], 'contact_email' => ['nullable', 'email', 'max:255'],
            'requires_preauth' => ['sometimes', 'boolean'], 'filing_days' => ['nullable', 'integer', 'between:1,730'],
        ]);

        return response()->json(['data' => Insurer::query()->create($data)->refresh()], 201);
    }

    public function updateInsurer(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $insurer = Insurer::query()->findOrFail($id);
        $insurer->update($request->validate(['name' => ['sometimes', 'string', 'max:255'], 'contact_email' => ['nullable', 'email', 'max:255'], 'is_active' => ['sometimes', 'boolean'],
            'requires_preauth' => ['sometimes', 'boolean'], 'filing_days' => ['nullable', 'integer', 'between:1,730']]));

        return response()->json(['data' => $insurer->refresh()]);
    }

    public function policies(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $patientId = $request->validate(['patient_id' => ['required', 'string', 'size:26']])['patient_id'];

        return response()->json(['data' => PatientPolicy::query()->where('patient_id', $patientId)->get()->map(fn ($p) => $this->maskPolicy($p))]);
    }

    public function showPolicy(string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $policy = PatientPolicy::query()->findOrFail($id);
        $this->audit->record('policy.viewed', ['entity_type' => 'patient_policy', 'entity_id' => $policy->id]);

        return response()->json(['data' => $policy->toArray() + ['valid_now' => $this->insurance->policyIsValid($policy)]]);
    }

    public function createPolicy(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'patient_id' => ['required', Rule::exists('patients', 'id')->where('organization_id', $org)],
            'insurer_id' => ['required', Rule::exists('insurers', 'id')->where('organization_id', $org)->where('is_active', true)],
            'plan_name' => ['nullable', 'string', 'max:255'], 'member_number' => ['required', 'string', 'min:3', 'max:60'],
            'coverage_percent' => ['required', 'integer', 'min:1', 'max:100'], 'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'annual_deductible_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'], 'copay_fixed_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
        ]);
        $data['member_number_index'] = BlindIndex::make($data['member_number']);
        if (PatientPolicy::query()->where('patient_id', $data['patient_id'])->where('insurer_id', $data['insurer_id'])->where('member_number_index', $data['member_number_index'])->exists()) {
            return response()->json(['error' => ['code' => 'duplicate_policy', 'message' => 'This policy is already registered for the patient.']], 422);
        }
        try {
            $policy = PatientPolicy::query()->create($data);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return response()->json(['error' => ['code' => 'duplicate_policy', 'message' => 'This policy is already registered for the patient.']], 422);
        }

        return response()->json(['data' => $this->maskPolicy($policy->refresh())], 201);
    }

    public function updatePolicy(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $policy = PatientPolicy::query()->findOrFail($id);
        $input = $request->validate(['coverage_percent' => ['sometimes', 'integer', 'min:1', 'max:100'], 'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date'], 'is_active' => ['sometimes', 'boolean'], 'annual_deductible_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'], 'copay_fixed_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'], 'plan_name' => ['nullable', 'string', 'max:255']]);
        $from = \array_key_exists('valid_from', $input) ? $input['valid_from'] : $policy->valid_from?->format('Y-m-d');
        $to = \array_key_exists('valid_to', $input) ? $input['valid_to'] : $policy->valid_to?->format('Y-m-d');
        if ($from && $to && $to < $from) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'valid_to must not be before valid_from.']], 422);
        }
        $policy->update($input);

        return response()->json(['data' => $this->maskPolicy($policy->refresh())]);
    }

    // ---------------------------------------------------------------- claims

    public function claims(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['insurance.manage', 'billing.view']), 403);
        $f = $request->validate(['status' => ['nullable', Rule::in(['draft', 'submitted', 'adjudicated', 'rejected', 'settled', 'closed', 'cancelled'])], 'invoice_id' => ['nullable', 'string', 'size:26'], 'insurer_id' => ['nullable', 'string', 'size:26'],
            'patient_id' => ['nullable', 'string', 'size:26'], 'number' => ['nullable', 'string', 'max:30']]);
        $q = Claim::query()->latest('id');
        $this->limit($q);
        isset($f['status']) && $q->where('status', $f['status']);
        isset($f['invoice_id']) && $q->where('invoice_id', $f['invoice_id']);
        isset($f['insurer_id']) && $q->where('insurer_id', $f['insurer_id']);
        isset($f['patient_id']) && $q->where('patient_id', $f['patient_id']);
        isset($f['number']) && $q->where('number', $f['number']);

        return response()->json(['data' => $q->limit(100)->get()]);
    }

    public function showClaim(string $id): JsonResponse
    {
        abort_unless(Gate::any(['insurance.manage', 'billing.view']), 403);
        $claim = $this->claimOr404($id);

        return response()->json(['data' => $claim->toArray() + ['settlements' => ClaimSettlement::query()->where('claim_id', $claim->id)->orderBy('id')->get()]]);
    }

    public function createClaim(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'invoice_id' => ['required', Rule::exists('invoices', 'id')->where('organization_id', $org)],
            'policy_id' => ['required', Rule::exists('patient_policies', 'id')->where('organization_id', $org)],
            'amount_minor' => ['required_without:lines', 'nullable', 'integer', 'min:1', 'max:100000000000'],
            'lines' => ['sometimes', 'array', 'min:1', 'max:100'], 'lines.*.invoice_item_id' => ['required', 'string', 'size:26'], 'lines.*.amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pre_authorization_id' => ['nullable', Rule::exists('pre_authorizations', 'id')->where('organization_id', $org)],
        ]);
        if (isset($data['lines']) && isset($data['amount_minor']) && (int) $data['amount_minor'] !== (int) array_sum(array_column($data['lines'], 'amount_minor'))) {
            return response()->json(['error' => ['code' => 'amount_mismatch', 'message' => 'The amount must equal the sum of the lines (leave it out to use the sum).']], 422);
        }
        $invoice = Invoice::query()->findOrFail($data['invoice_id']);
        abort_unless($this->tenant->membership()->canAccessFacility($invoice->facility_id), 404);

        return response()->json(['data' => $this->insurance->createClaim($invoice->id, $data['policy_id'], (int) ($data['amount_minor'] ?? 0), $request->user(), $data['pre_authorization_id'] ?? null, null, null, $data['lines'] ?? null)], 201);
    }

    public function submitClaim(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');

        return response()->json(['data' => $this->insurance->submit($this->claimOr404($id)->id, $request->user())]);
    }

    public function adjudicateClaim(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $data = $request->validate(['approved_minor' => ['required_without:lines', 'nullable', 'integer', 'min:0', 'max:100000000000'], 'authorization_code' => ['nullable', 'string', 'max:60'], 'rejection_reason' => ['nullable', 'string', 'max:500'],
            'lines' => ['sometimes', 'array', 'min:1', 'max:100'], 'lines.*.invoice_item_id' => ['required', 'string', 'size:26'], 'lines.*.approved_minor' => ['required', 'integer', 'min:0', 'max:100000000000'], 'lines.*.rejection_reason' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->insurance->adjudicate($this->claimOr404($id)->id, isset($data['approved_minor']) ? (int) $data['approved_minor'] : null, $data['authorization_code'] ?? null, $data['rejection_reason'] ?? null, $request->user(), $data['lines'] ?? null)]);
    }

    public function settleClaim(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'], 'reference' => ['required', 'string', 'min:3', 'max:100']]);

        return response()->json(['data' => $this->insurance->settle($this->claimOr404($id)->id, $data['amount_minor'], $data['reference'], $request->user())]);
    }

    public function closeClaim(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:300']]);

        return response()->json(['data' => $this->insurance->closeShort($this->claimOr404($id)->id, $data['reason'], $request->user())]);
    }

    /** Try a rejected claim again as a new draft. `note` says what was corrected. */
    public function resubmitClaim(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $data = $request->validate(['note' => ['required', 'string', 'min:10', 'max:500'], 'amount_minor' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
            'pre_authorization_id' => ['nullable', Rule::exists('pre_authorizations', 'id')->where('organization_id', $this->tenant->id())]]);

        return response()->json(['data' => $this->insurance->resubmit($this->claimOr404($id)->id, $data['amount_minor'] ?? null, $data['note'], $data['pre_authorization_id'] ?? null, $request->user())], 201);
    }

    /** The claim as the insurer needs it, with the full member number. Audited; diagnoses only for readers who may see them. */
    public function claimForm(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $claim = $this->claimOr404($id);
        $this->audit->record('claim.form_viewed', ['entity_type' => 'claim', 'entity_id' => $claim->id, 'facility_id' => $claim->facility_id]);

        return response()->json(['data' => $this->forms->build($claim, $request->user()->can('diagnoses.view'))]);
    }

    /** What insurers still owe, by insurer and age since submission. `as_of` defaults to today. */
    public function aging(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['insurance.manage', 'billing.view']), 403);
        $data = $request->validate(['as_of' => ['nullable', 'date']]);

        return response()->json(['data' => $this->insurance->aging($this->tenant->membership()->accessibleFacilityIds(), isset($data['as_of']) ? Carbon::parse($data['as_of']) : null)]);
    }

    public function cancelClaim(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');

        return response()->json(['data' => $this->insurance->cancel($this->claimOr404($id)->id, $request->user())]);
    }

    // ---------------------------------------------------------------- helpers

    private function claimOr404(string $id): Claim
    {
        $claim = Claim::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($claim->facility_id), 404);

        return $claim;
    }

    private function limit($query): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
    }

    private function maskPolicy(PatientPolicy $p): array
    {
        $number = (string) $p->member_number;
        $out = $p->toArray();
        $out['member_number'] = str_repeat('*', max(0, strlen($number) - 4)).substr($number, -4);

        return $out + ['valid_now' => $this->insurance->policyIsValid($p)];
    }
}
