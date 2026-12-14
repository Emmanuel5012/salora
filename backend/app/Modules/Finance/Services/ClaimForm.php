<?php

namespace App\Modules\Finance\Services;

use App\Modules\Clinical\Models\EncounterDiagnosis;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\Claim;
use App\Modules\Finance\Models\Insurer;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\PatientPolicy;
use App\Modules\Finance\Models\PreAuthorization;
use App\Modules\Patients\Models\Patient;
use Illuminate\Support\Facades\DB;

/**
 * The claim as the insurer needs to see it: who, which policy, what was billed line by line, how much is claimed and on what authority.
 * Built from stored records on every request; layout and PDF are the client's job. Unlike the staff screens it shows the member number in full,
 * because the insurer cannot match the claim without it, so every view is audited. Diagnosis codes appear only for a reader who may see diagnoses.
 */
class ClaimForm
{
    /** @return array<string, mixed> */
    public function build(Claim $claim, bool $mayReadDiagnoses): array
    {
        $invoice = Invoice::query()->findOrFail($claim->invoice_id);
        $policy = PatientPolicy::query()->findOrFail($claim->policy_id);
        $insurer = Insurer::query()->find($claim->insurer_id);
        $patient = Patient::query()->find($claim->patient_id);
        $facility = Facility::query()->find($claim->facility_id);
        $preAuth = $claim->pre_authorization_id ? PreAuthorization::query()->find($claim->pre_authorization_id) : null;

        $diagnoses = null;
        if ($mayReadDiagnoses && $invoice->encounter_id) {
            $diagnoses = EncounterDiagnosis::query()->where('encounter_id', $invoice->encounter_id)->where('status', 'active')->orderByDesc('is_primary')->orderBy('id')
                ->get(['system', 'code', 'description', 'is_primary'])->map(fn ($d) => ['system' => $d->system, 'code' => $d->code, 'description' => $d->description, 'primary' => (bool) $d->is_primary])->all();
        }

        return [
            'type' => 'insurance_claim',
            'number' => $claim->number,
            'status' => $claim->status,
            'currency' => 'NGN',
            'provider' => ['organization' => DB::table('organizations')->where('id', $claim->organization_id)->value('name'), 'facility' => $facility?->name,
                'address' => $facility ? trim(implode(', ', array_filter([$facility->address_line, $facility->city, $facility->state]))) : null],
            'insurer' => ['name' => $insurer?->name, 'code' => $insurer?->code],
            'member' => ['member_number' => (string) $policy->member_number, 'plan' => $policy->plan_name, 'coverage_percent' => (int) $policy->coverage_percent,
                'name' => $patient ? trim($patient->first_name.' '.$patient->last_name) : null, 'date_of_birth' => $patient?->date_of_birth?->toDateString(), 'sex' => $patient?->sex, 'mrn' => $patient?->mrn],
            'invoice' => ['number' => $invoice->number, 'issued_at' => $invoice->issued_at?->toIso8601String(), 'total_minor' => (int) $invoice->total_minor,
                'lines' => DB::table('invoice_items')->where('organization_id', $claim->organization_id)->where('invoice_id', $invoice->id)->orderBy('created_at')->orderBy('id')
                    ->get(['category', 'description', 'quantity', 'unit_price_minor', 'line_total_minor'])
                    ->map(fn ($l) => ['category' => $l->category, 'description' => $l->description, 'quantity' => (string) $l->quantity, 'unit_price_minor' => (int) $l->unit_price_minor, 'line_total_minor' => (int) $l->line_total_minor])->all()],
            'claimed_minor' => (int) $claim->claimed_minor,
            'authorization' => $preAuth ? ['pre_authorization' => $preAuth->number, 'code' => $preAuth->authorization_code, 'approved_minor' => $preAuth->approved_minor, 'valid_until' => $preAuth->valid_until?->toDateString()] : null,
            'resubmission' => $claim->resubmission_of ? ['of' => Claim::query()->whereKey($claim->resubmission_of)->value('number'), 'attempt' => (int) $claim->resubmission_count, 'note' => $claim->resubmission_note] : null,
            'diagnoses' => $diagnoses,
            'diagnoses_withheld' => $diagnoses === null && $invoice->encounter_id !== null,
            'submitted_at' => $claim->submitted_at?->toIso8601String(),
        ];
    }
}
