<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Services\MarketplaceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Platform review of public listings. It reads only the public-facing marketplace tables, never hospital data. */
class PlatformMarketplaceController extends Controller
{
    public function __construct(private readonly MarketplaceService $market) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', Rule::in(['draft', 'pending_review', 'published', 'rejected', 'suspended'])]])['status'] ?? 'pending_review';

        return response()->json(['data' => MarketplaceProfile::withoutGlobalScopes()->where('status', $status)->orderBy('updated_at')->limit(100)->get()]);
    }

    /** The hospital's own account at the payment provider: where money paid with bookings goes. Only the platform sets it, so nobody at a hospital can redirect payments. */
    public function settlement(Request $request, string $id, \App\Modules\Audit\Services\AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['settlement_account' => ['present', 'nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9_\-]+$/']]);
        $p = MarketplaceProfile::withoutGlobalScopes()->findOrFail($id);
        $was = $p->settlement_account;
        \Illuminate\Support\Facades\DB::table('marketplace_profiles')->where('id', $p->id)->update(['settlement_account' => $data['settlement_account'], 'updated_at' => now()]);
        $audit->record('marketplace.settlement_account_changed', ['organization_id' => $p->organization_id, 'facility_id' => $p->facility_id, 'entity_type' => 'marketplace_profile', 'entity_id' => $p->id, 'changes' => ['from' => $was, 'to' => $data['settlement_account']]]);

        return response()->json(['data' => ['id' => $p->id, 'settlement_account' => $data['settlement_account']]]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'reject', 'suspend', 'reinstate'])], 'note' => ['nullable', 'string', 'max:500'], 'verified' => ['nullable', 'boolean']]);

        return response()->json(['data' => $this->market->review($id, $data['action'], $data['note'] ?? null, $data['verified'] ?? null, $request->user())]);
    }
}
