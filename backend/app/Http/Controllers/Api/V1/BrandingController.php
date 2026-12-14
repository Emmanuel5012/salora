<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** The organization's name, colour and logo as shown on its own domains. Presentation only. */
class BrandingController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function show(): JsonResponse
    {
        Gate::authorize('organization.view');

        return response()->json(['data' => $this->current()]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('organization.update');
        $data = $request->validate([
            'display_name' => ['nullable', 'string', 'max:120'],
            'primary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo_url' => ['nullable', 'string', 'max:500', 'url:https'],
        ]);
        $org = $this->tenant->requireId();
        if (isset($data['primary_color']) && app(\App\Modules\Platform\Services\Entitlements::class)->value($org, 'branding') !== 'full') {
            throw new \App\Modules\Platform\Domains\DomainException('not_in_package', 'Brand colours are not part of this organization\'s package. The name and logo are.', 403);
        }
        $value = json_encode(array_filter($data, fn ($v) => $v !== null && $v !== ''));
        $existing = DB::table('organization_settings')->where('organization_id', $org)->where('key', 'branding')->first();
        if ($existing) {
            DB::table('organization_settings')->where('id', $existing->id)->update(['value' => $value, 'updated_at' => now()]);
        } else {
            DB::table('organization_settings')->insert(['id' => (string) Str::ulid(), 'organization_id' => $org, 'key' => 'branding', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['data' => $this->current()]);
    }

    private function current(): array
    {
        $raw = DB::table('organization_settings')->where('organization_id', $this->tenant->requireId())->where('key', 'branding')->value('value');
        $b = json_decode((string) $raw, true) ?: [];

        return ['display_name' => $b['display_name'] ?? null, 'primary_color' => $b['primary_color'] ?? null, 'logo_url' => $b['logo_url'] ?? null];
    }
}
