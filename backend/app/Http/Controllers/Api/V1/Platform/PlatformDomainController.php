<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Domains\DomainPresenter;
use App\Modules\Platform\Domains\DomainRegistry;
use App\Modules\Platform\Models\TenantDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The platform's view of every domain: status, certificate, and the power to suspend or reinstate. It never shows tenant data. */
class PlatformDomainController extends Controller
{
    public function __construct(private readonly DomainRegistry $registry, private readonly DomainPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(TenantDomain::STATUSES)], 'q' => ['nullable', 'string', 'max:100'], 'organization_id' => ['nullable', 'string', 'size:26'],
            'certificate_status' => ['nullable', Rule::in(['unknown', 'valid', 'expiring', 'expired', 'mismatch', 'untrusted', 'unreachable'])]]);
        $q = TenantDomain::query()->orderBy('hostname');
        foreach (['status', 'organization_id', 'certificate_status'] as $col) {
            isset($f[$col]) && $q->where($col, $f[$col]);
        }
        isset($f['q']) && $q->where('hostname', 'like', '%'.addcslashes(mb_strtolower($f['q']), '%_\\').'%');
        $rows = $q->limit(200)->get();
        $names = DB::table('organizations')->whereIn('id', $rows->pluck('organization_id'))->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn ($d) => $this->presenter->present($d, true) + ['organization_name' => $names[$d->organization_id] ?? null])]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];

        return response()->json(['data' => $this->presenter->present($this->registry->suspend(TenantDomain::query()->findOrFail($id), $reason, $request->user()), true)]);
    }

    public function reinstate(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->presenter->present($this->registry->reinstate(TenantDomain::query()->findOrFail($id), $request->user()), true)]);
    }
}
