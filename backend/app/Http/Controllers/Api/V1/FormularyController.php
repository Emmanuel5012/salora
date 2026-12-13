<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\MedicationCategory;
use App\Modules\Pharmacy\Models\MedicationIngredient;
use App\Modules\Pharmacy\Models\MedicationInteraction;
use App\Modules\Pharmacy\Services\InteractionChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The organization's formulary: medications, their ingredients, and the interaction rules IT chooses to load. */
class FormularyController extends Controller
{
    private const FORMS = ['tablet', 'capsule', 'syrup', 'injection', 'cream', 'drops', 'inhaler', 'suppository', 'other'];

    public function categories(): JsonResponse
    {
        $this->canView();

        return response()->json(['data' => MedicationCategory::query()->orderBy('name')->get()]);
    }

    public function createCategory(Request $request): JsonResponse
    {
        Gate::authorize('formulary.manage');
        $name = $request->validate(['name' => ['required', 'string', 'max:255']])['name'];
        abort_if(MedicationCategory::query()->where('name', $name)->exists(), 422, 'That category already exists.');

        return response()->json(['data' => MedicationCategory::query()->create(['name' => $name])], 201);
    }

    public function medications(Request $request): JsonResponse
    {
        $this->canView();
        $query = Medication::query()->with('ingredients')->orderBy('generic_name');
        if (! Gate::allows('formulary.manage')) {
            $query->where('is_active', true);
        }
        if ($request->filled('q')) {
            $q = addcslashes($request->string('q'), '%_\\');
            $query->where(fn ($x) => $x->where('generic_name', 'like', "%{$q}%")->orWhere('brand_name', 'like', "%{$q}%")->orWhere('code', 'like', "{$q}%"));
        }

        return response()->json(['data' => $query->limit(100)->get()]);
    }

    public function createMedication(Request $request): JsonResponse
    {
        Gate::authorize('formulary.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'alpha_dash'], 'generic_name' => ['required', 'string', 'max:255'], 'brand_name' => ['nullable', 'string', 'max:255'],
            'form' => ['required', Rule::in(self::FORMS)], 'strength' => ['nullable', 'string', 'max:60'], 'default_route' => ['nullable', 'string', 'max:30'],
            'category_id' => ['nullable', Rule::exists('medication_categories', 'id')->where('organization_id', app(\App\Support\Tenancy\TenantContext::class)->id())],
            'is_controlled' => ['sometimes', 'boolean'], 'requires_prescription' => ['sometimes', 'boolean'], 'sale_price_minor' => ['nullable', 'integer', 'min:0'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0'],
            'ingredients' => ['sometimes', 'array', 'max:20'], 'ingredients.*.name' => ['required', 'string', 'max:150'], 'ingredients.*.strength' => ['nullable', 'string', 'max:60'],
        ]);
        abort_if(Medication::query()->where('code', $data['code'])->exists() || InventoryItem::query()->where('code', $data['code'])->exists(), 422, 'That code is already in use.');
        // A controlled medicine can never be sold over the counter.
        if (($data['is_controlled'] ?? false) && ($data['requires_prescription'] ?? true) === false) {
            abort(422, 'A controlled medicine must require a prescription.');
        }

        $medication = DB::transaction(function () use ($data) {
            $item = InventoryItem::query()->create(['code' => $data['code'], 'name' => trim($data['generic_name'].' '.($data['strength'] ?? '')), 'type' => 'medication',
                'unit' => $data['form'], 'reorder_level' => $data['reorder_level'] ?? 0, 'track_expiry' => true]);
            $medication = Medication::query()->create(collect($data)->except(['ingredients', 'reorder_level'])->all() + ['inventory_item_id' => $item->id]);
            $ingredients = $data['ingredients'] ?? [['name' => $data['generic_name'], 'strength' => $data['strength'] ?? null]];
            foreach ($ingredients as $i) {
                MedicationIngredient::query()->create(['medication_id' => $medication->id, 'name' => mb_strtolower(trim($i['name'])), 'strength' => $i['strength'] ?? null]);
            }

            return $medication;
        });

        return response()->json(['data' => $medication->load('ingredients')], 201);
    }

    public function updateMedication(Request $request, string $id): JsonResponse
    {
        Gate::authorize('formulary.manage');
        $medication = Medication::query()->findOrFail($id);
        $data = $request->validate(['brand_name' => ['nullable', 'string', 'max:255'], 'sale_price_minor' => ['nullable', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean'],
            'requires_prescription' => ['sometimes', 'boolean']]);
        if ($medication->is_controlled && ($data['requires_prescription'] ?? true) === false) {
            abort(422, 'A controlled medicine must require a prescription.');
        }
        $medication->update($data);

        return response()->json(['data' => $medication->load('ingredients')]);
    }

    // ---------------------------------------------------------------- interaction rules (organization-supplied)

    public function interactions(): JsonResponse
    {
        Gate::authorize('formulary.manage');

        return response()->json(['data' => MedicationInteraction::query()->orderBy('ingredient_a')->limit(500)->get()]);
    }

    public function createInteraction(Request $request): JsonResponse
    {
        Gate::authorize('formulary.manage');
        $data = $request->validate(['ingredient_a' => ['required', 'string', 'max:150'], 'ingredient_b' => ['required', 'string', 'max:150', 'different:ingredient_a'],
            'severity' => ['required', Rule::in(['minor', 'moderate', 'major', 'contraindicated'])], 'description' => ['required', 'string', 'min:10', 'max:1000'],
            'source' => ['required', 'string', 'max:150']]);   // where the rule comes from must always be recorded
        [$a, $b] = InteractionChecker::pair($data['ingredient_a'], $data['ingredient_b']);
        abort_if(MedicationInteraction::query()->where('ingredient_a', $a)->where('ingredient_b', $b)->exists(), 422, 'That pair already has a rule.');

        return response()->json(['data' => MedicationInteraction::query()->create(['ingredient_a' => $a, 'ingredient_b' => $b] + collect($data)->only(['severity', 'description', 'source'])->all())], 201);
    }

    private function canView(): void
    {
        abort_unless(Gate::any(['formulary.manage', 'prescriptions.write', 'prescriptions.dispense', 'pharmacy.manage', 'inventory.view']), 403);
    }
}
