<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The caller's CURRENT organization (resolved from authenticated context, never from a URL id). */
class OrganizationController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('organization.view');
        /** @var Organization $organization */
        $organization = $request->attributes->get('organization');

        return response()->json(['data' => [
            'id' => $organization->id,
            'name' => $organization->name,
            'legal_name' => $organization->legal_name,
            'slug' => $organization->slug,
            'type' => $organization->type,
            'status' => $organization->status,
            'country_code' => $organization->country_code,
            'timezone' => $organization->timezone,
            'default_currency' => $organization->default_currency,
            'modules' => $organization->modules()->pluck('modules.code'),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('organization.update');
        $organization = $request->attributes->get('organization');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'timezone' => ['sometimes', 'timezone'],
            'default_currency' => ['sometimes', 'string', 'size:3'],
        ]);
        $organization->update($data);

        return response()->json(['data' => $organization->refresh()->only(['id', 'name', 'legal_name', 'timezone', 'default_currency'])]);
    }

    /** What this organization's package allows and how much is used. Read-only: the platform operator changes packages. */
    public function entitlements(Request $request, \App\Modules\Platform\Services\Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('subscriptions.view');

        return response()->json(['data' => $entitlements->summary($request->attributes->get('organization'))]);
    }

    /** The package invoices addressed to this organization (read-only: they are paid to the platform outside the system). */
    public function invoices(Request $request, \App\Modules\Platform\Services\SubscriptionBilling $billing): JsonResponse
    {
        Gate::authorize('subscriptions.view');
        $rows = \Illuminate\Support\Facades\DB::table('subscription_invoices')->where('organization_id', $request->attributes->get('organization')->id)->orderByDesc('issued_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($i) => $billing->present($i))]);
    }

    public function subscription(Request $request): JsonResponse
    {
        Gate::authorize('subscriptions.view');
        $subscription = Subscription::query()
            ->where('organization_id', $request->attributes->get('organization')->id)
            ->with('plan')->latest()->first();

        return response()->json(['data' => $subscription]);
    }
}
