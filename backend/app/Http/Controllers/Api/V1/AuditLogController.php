<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AuditLogController extends Controller
{
    public function index(Request $request, TenantContext $tenant): JsonResponse
    {
        Gate::authorize('audit.view');

        $query = AuditLog::query()->forOrganization($tenant->requireId())->orderByDesc('chain_seq');

        foreach (['action', 'entity_type', 'entity_id', 'facility_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->string($filter));
            }
        }

        $page = $query->cursorPaginate(50);
        $page->through(fn (AuditLog $l) => [
            'id' => $l->id, 'seq' => $l->chain_seq, 'action' => $l->action, 'entity_type' => $l->entity_type,
            'entity_id' => $l->entity_id, 'facility_id' => $l->facility_id, 'actor_user_id' => $l->actor_user_id,
            'justification' => $l->justification, 'changes' => $l->decodedChanges(),
            'request_id' => $l->request_id, 'occurred_at' => $l->getRawOriginal('occurred_at'),
        ]);

        return response()->json($page);
    }
}
