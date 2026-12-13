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

    public function review(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'reject', 'suspend', 'reinstate'])], 'note' => ['nullable', 'string', 'max:500'], 'verified' => ['nullable', 'boolean']]);

        return response()->json(['data' => $this->market->review($id, $data['action'], $data['note'] ?? null, $data['verified'] ?? null, $request->user())]);
    }
}
