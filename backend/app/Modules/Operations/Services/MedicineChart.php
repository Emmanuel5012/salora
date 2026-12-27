<?php

namespace App\Modules\Operations\Services;

use App\Models\User;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\MedicationAdministration;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The medicines of a stay in hospital and what has been given. How often a medicine is given is written in the prescriber's own words, so nothing here says
 * when a dose is DUE: it says what was ordered and when each medicine was last recorded, and the nurse decides.
 */
class MedicineChart
{
    /**
     * @param  Collection<int, Admission>  $stays
     * @return array<string, array{medicines: array<int, array<string, mixed>>, before: array<int, array<string, mixed>>, entries: array<int, array<string, mixed>>}>  by admission id
     */
    public function forStays(Collection $stays): array
    {
        if ($stays->isEmpty()) {
            return [];
        }
        $prescriptions = Prescription::query()->whereIn('patient_id', $stays->pluck('patient_id'))
            ->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $stays->pluck('facility_id')->unique())->select('id'))
            ->with('items')->orderBy('created_at')->orderBy('id')->get()->groupBy('patient_id');
        $arrived = EdVisit::query()->whereIn('id', $stays->pluck('ed_visit_id')->filter())->pluck('arrived_at', 'id');

        $during = $before = [];
        foreach ($stays as $stay) {
            $from = Carbon::parse($arrived[$stay->ed_visit_id] ?? $stay->admitted_at);        // someone admitted from the emergency department was treated there first
            [$own, $other] = ($prescriptions[$stay->patient_id] ?? collect())->filter(fn ($rx) => $stay->discharged_at === null || $rx->created_at->lte($stay->discharged_at))
                ->partition(fn ($rx) => ($stay->encounter_id !== null && $rx->encounter_id === $stay->encounter_id) || $rx->created_at->gte($from));
            $during[$stay->id] = $own;
            // Still being taken when the stay began, as far as this hospital knows: not part of the ward's work, but the doctor has to decide about it.
            $before[$stay->id] = $other->reject(fn ($rx) => $this->stopped($rx))->flatMap(fn ($rx) => $rx->items->whereNull('stopped_at')->filter(fn ($i) => $rx->created_at->copy()->addDays($i->duration_days ?? 30)->gte($from))
                ->map(fn ($i) => ['id' => $i->id, 'name' => $i->medication_name, 'dose' => $i->dose, 'route' => $i->route, 'frequency' => $i->frequency, 'prescribed_at' => $rx->created_at]))->values()->all();
        }

        $all = collect($during)->flatten(1);
        $items = $all->flatMap(fn ($rx) => $rx->items);
        $entries = MedicationAdministration::query()->whereIn('prescription_item_id', $items->pluck('id'))->orderByDesc('administered_at')->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('prescription_item_id');
        $formulary = Medication::query()->whereIn('id', $items->pluck('medication_id')->filter()->unique())->get()->keyBy('id');
        $names = User::query()->whereIn('id', $all->pluck('prescriber_user_id')->merge($items->pluck('stopped_by'))->merge($entries->flatten(1)->flatMap(fn ($e) => [$e->administered_by, $e->witnessed_by]))->filter()->unique())->pluck('name', 'id');

        return $stays->mapWithKeys(function ($stay) use ($during, $before, $entries, $formulary, $names) {
            $medicines = $said = [];
            foreach ($during[$stay->id] as $rx) {
                foreach ($rx->items as $item) {
                    $mine = $this->entries($item, $entries[$item->id] ?? collect(), $names);
                    $medicines[] = $this->medicine($rx, $item, $mine, $formulary[$item->medication_id] ?? null, $names);
                    array_push($said, ...$mine);
                }
            }
            usort($medicines, fn ($a, $b) => ($a['state'] === 'stopped') <=> ($b['state'] === 'stopped'));
            usort($said, fn ($a, $b) => $b['administered_at'] <=> $a['administered_at']);

            return [$stay->id => ['medicines' => $medicines, 'before' => $before[$stay->id], 'entries' => $said]];
        })->all();
    }

    private function stopped(Prescription $rx): bool
    {
        return in_array($rx->status, ['cancelled', 'rejected'], true);
    }

    /** @return array<int, array<string, mixed>> newest first */
    private function entries(PrescriptionItem $item, Collection $entries, Collection $names): array
    {
        $replaced = $entries->pluck('corrects_id')->filter()->all();

        return $entries->map(fn ($e) => ['id' => $e->id, 'item_id' => $item->id, 'name' => $item->medication_name, 'status' => $e->status, 'dose_given' => $e->dose_given, 'administered_at' => $e->administered_at,
            'recorded_at' => Carbon::parse($e->created_at), 'by' => $names[$e->administered_by] ?? null, 'witness' => $names[$e->witnessed_by] ?? null, 'reason' => $e->reason,
            'corrects_id' => $e->corrects_id, 'superseded' => in_array($e->id, $replaced, true)])->values()->all();
    }

    /** @param array<int, array<string, mixed>> $entries */
    private function medicine(Prescription $rx, PrescriptionItem $item, array $entries, ?Medication $known, Collection $names): array
    {
        $true = array_filter($entries, fn ($e) => ! $e['superseded']);
        $short = fn (?array $e) => $e ? \Illuminate\Support\Arr::only($e, ['status', 'dose_given', 'administered_at', 'by', 'reason']) : null;
        $given = array_filter($true, fn ($e) => $e['status'] === 'given');

        return ['id' => $item->id, 'name' => $item->medication_name, 'product' => $known ? trim($known->strength.' '.$known->form) : null, 'dose' => $item->dose, 'route' => $item->route, 'frequency' => $item->frequency,
            'instructions' => $item->instructions, 'duration_days' => $item->duration_days, 'prescribed_at' => $rx->created_at, 'prescribed_by' => $names[$rx->prescriber_user_id] ?? null,
            'state' => $item->stopped_at || $this->stopped($rx) ? 'stopped' : 'current', 'prescription_id' => $rx->id, 'prescription_status' => $rx->status,
            'stopped_because' => $item->stop_reason ?? $rx->cancel_reason, 'stopped_at' => $item->stopped_at, 'stopped_by' => $names[$item->stopped_by] ?? null, 'is_controlled' => (bool) $known?->is_controlled,
            // The count goes back with a new entry, so that two people cannot record the same dose without noticing.
            'entries_count' => count($entries), 'last' => $short(reset($true) ?: null), 'last_given' => $short(reset($given) ?: null)];
    }
}
