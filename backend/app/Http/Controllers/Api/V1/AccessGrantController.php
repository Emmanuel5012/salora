<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\AccessGrant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Break-glass (emergency, self-service, justified, short, reviewed afterwards) and support grants
 * (requested by platform staff, must be approved by the organization). Grants are honoured by the
 * patient-access policies introduced in Phase 2; in Phase 1 they are created, audited and reviewable.
 */
class AccessGrantController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        abort_unless(request()->user()->can('access_grants.manage') || request()->user()->can('audit.review_break_glass'), 403);

        return response()->json(AccessGrant::query()->latest()->cursorPaginate(50));
    }

    public function breakGlass(Request $request): JsonResponse
    {
        Gate::authorize('break_glass.use');
        $min = config('salora.auth.justification_min_length');
        $data = $request->validate([
            'justification' => ['required', 'string', "min:{$min}", 'max:2000'],
            'scope' => ['required', Rule::in(['patient', 'facility'])],
            'scope_id' => ['required', 'string', 'max:26'],
            'hours' => ['sometimes', 'integer', 'min:1', 'max:'.config('salora.auth.break_glass_max_hours')],
        ]);

        $grant = new AccessGrant([
            'grantee_user_id' => $request->user()->id, 'kind' => 'break_glass', 'scope' => $data['scope'], 'scope_id' => $data['scope_id'],
            'justification' => $data['justification'], 'starts_at' => now(), 'expires_at' => now()->addHours($data['hours'] ?? 1),
        ]);
        $grant->approved_by = $request->user()->id; // self-approved by design; reviewed retrospectively
        $grant->approved_at = now();
        $grant->save();

        $this->audit->record('access.break_glass.invoked', [
            'entity_type' => 'access_grant', 'entity_id' => $grant->id, 'justification' => $data['justification'],
            'changes' => ['scope' => $data['scope'], 'scope_id' => $data['scope_id'], 'expires_at' => $grant->expires_at->toIso8601String()],
        ]);

        return response()->json(['data' => $grant], 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        Gate::authorize('access_grants.manage');
        $grant = AccessGrant::query()->findOrFail($id);
        abort_unless($grant->kind === 'support' && $grant->revoked_at === null && $grant->expires_at->isFuture(), 422, 'This grant cannot be approved.');

        $grant->forceFill(['approved_by' => $request->user()->id, 'approved_at' => now()])->save();
        $this->audit->record('access.support.approved', ['entity_type' => 'access_grant', 'entity_id' => $grant->id]);

        return response()->json(['data' => $grant]);
    }

    public function revoke(string $id): JsonResponse
    {
        Gate::authorize('access_grants.manage');
        $grant = AccessGrant::query()->findOrFail($id);
        $grant->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('access.revoked', ['entity_type' => 'access_grant', 'entity_id' => $grant->id]);

        return response()->json(['data' => $grant]);
    }

    /** Retrospective review of a break-glass event. */
    public function review(Request $request, string $id): JsonResponse
    {
        Gate::authorize('audit.review_break_glass');
        $grant = AccessGrant::query()->where('kind', 'break_glass')->findOrFail($id);
        abort_if($grant->grantee_user_id === $request->user()->id, 403, 'You cannot review your own break-glass access.');

        $grant->forceFill(['reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
        $this->audit->record('access.break_glass.reviewed', ['entity_type' => 'access_grant', 'entity_id' => $grant->id]);

        return response()->json(['data' => $grant]);
    }
}
