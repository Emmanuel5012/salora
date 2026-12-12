<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Laboratory\Models\LabReferenceRange;
use App\Modules\Laboratory\Models\LabTest;
use App\Modules\Laboratory\Models\LabTestCategory;
use App\Modules\Laboratory\Models\LabTestParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LabCatalogueController extends Controller
{
    private const SPECIMENS = ['blood', 'serum', 'plasma', 'urine', 'stool', 'swab', 'csf', 'sputum', 'tissue', 'other'];

    public function tests(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['lab-tests.manage', 'lab-requests.create', 'lab-results.view']), 403);
        $query = LabTest::query()->orderBy('name');
        if (! Gate::allows('lab-tests.manage')) {
            $query->where('is_active', true);
        }
        if ($request->filled('q')) {
            $q = addcslashes($request->string('q'), '%_\\');
            $query->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "{$q}%"));
        }

        return response()->json(['data' => $query->limit(100)->get()->map(fn ($t) => $t->toArray() + [
            'parameters' => LabTestParameter::query()->where('test_id', $t->id)->orderBy('sort_order')->get()])]);
    }

    public function createCategory(Request $request): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $name = $request->validate(['name' => ['required', 'string', 'max:255']])['name'];
        abort_if(LabTestCategory::query()->where('name', $name)->exists(), 422, 'That category already exists.');

        return response()->json(['data' => LabTestCategory::query()->create(['name' => $name])], 201);
    }

    public function createTest(Request $request): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $data = $request->validate([
            'category_id' => ['nullable', Rule::exists('lab_test_categories', 'id')->where('organization_id', app(\App\Support\Tenancy\TenantContext::class)->id())],
            'code' => ['required', 'string', 'max:30', 'alpha_dash'], 'name' => ['required', 'string', 'max:255'],
            'specimen_type' => ['required', Rule::in(self::SPECIMENS)], 'container' => ['nullable', 'string', 'max:60'],
            'collection_instructions' => ['nullable', 'string', 'max:2000'], 'turnaround_hours' => ['nullable', 'integer', 'between:1,2000'],
            'price_minor' => ['nullable', 'integer', 'min:0'],
        ]);
        abort_if(LabTest::query()->where('code', $data['code'])->exists(), 422, 'That test code already exists.');

        return response()->json(['data' => LabTest::query()->create($data)], 201);
    }

    public function updateTest(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $test = LabTest::query()->findOrFail($id);
        $test->update($request->validate([
            'name' => ['sometimes', 'string', 'max:255'], 'container' => ['nullable', 'string', 'max:60'], 'is_active' => ['sometimes', 'boolean'],
            'collection_instructions' => ['nullable', 'string', 'max:2000'], 'turnaround_hours' => ['nullable', 'integer', 'between:1,2000'],
            'price_minor' => ['nullable', 'integer', 'min:0'],
        ]));

        return response()->json(['data' => $test]);
    }

    public function addParameter(Request $request, string $testId): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $test = LabTest::query()->findOrFail($testId);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'alpha_dash'], 'name' => ['required', 'string', 'max:255'], 'unit' => ['nullable', 'string', 'max:30'],
            'result_type' => ['sometimes', Rule::in(['numeric', 'text', 'option'])], 'options' => ['required_if:result_type,option', 'nullable', 'array', 'min:1'],
            'options.*' => ['string', 'max:100'], 'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        abort_if(LabTestParameter::query()->where('test_id', $test->id)->where('code', $data['code'])->exists(), 422, 'That parameter code already exists on this test.');

        return response()->json(['data' => LabTestParameter::query()->create($data + ['test_id' => $test->id])], 201);
    }

    /** Ranges are authored by the laboratory. The system ships none. */
    public function addRange(Request $request, string $parameterId): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $parameter = LabTestParameter::query()->findOrFail($parameterId);
        abort_unless($parameter->result_type === 'numeric', 422, 'Reference ranges apply to numeric parameters.');
        $data = $request->validate([
            'sex' => ['sometimes', Rule::in(['any', 'male', 'female'])],
            'age_min_days' => ['sometimes', 'integer', 'min:0'], 'age_max_days' => ['sometimes', 'integer', 'gte:age_min_days'],
            'low' => ['nullable', 'numeric'], 'high' => ['nullable', 'numeric', 'gte:low'],
            'critical_low' => ['nullable', 'numeric', 'lte:low'], 'critical_high' => ['nullable', 'numeric', 'gte:high'],
            'text_range' => ['nullable', 'string', 'max:255'],
        ]);
        abort_if(collect($data)->only(['low', 'high', 'critical_low', 'critical_high'])->filter(fn ($v) => $v !== null)->isEmpty(), 422, 'Give at least one limit.');

        return response()->json(['data' => LabReferenceRange::query()->create($data + ['parameter_id' => $parameter->id])], 201);
    }
}
