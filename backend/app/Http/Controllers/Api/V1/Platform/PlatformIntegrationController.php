<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Services\ConnectionPresenter;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Modules\Platform\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The platform approves connections and decides their scopes. It never sees a secret after creation, or any event payload. */
class PlatformIntegrationController extends Controller
{
    public function __construct(private readonly ConnectionRegistry $registry, private readonly ConnectionPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(IntegrationConnection::STATUSES)], 'organization_id' => ['nullable', 'string', 'size:26']]);
        $q = IntegrationConnection::query()->orderBy('created_at')->limit(200);
        isset($f['status']) && $q->where('status', $f['status']);
        isset($f['organization_id']) && $q->where('organization_id', $f['organization_id']);

        return response()->json(['data' => $q->get()->map(fn ($c) => $this->presenter->present($c, true))]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['organization_id' => ['required', 'string', 'size:26'], 'transport' => ['required', Rule::in(IntegrationConnection::TRANSPORTS)], 'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string'], 'environment_id' => ['nullable', 'string', 'size:26'], 'mtls_required' => ['nullable', 'boolean'], 'client_cert_fingerprint' => ['nullable', 'string', 'max:64']]);
        $org = Organization::query()->findOrFail($d['organization_id']);
        $r = $this->registry->create($org, $d['transport'], $d['scopes'], $request->user(), $d['environment_id'] ?? null, (bool) ($d['mtls_required'] ?? false), $d['client_cert_fingerprint'] ?? null);

        return response()->json(['data' => $this->presenter->present($r['connection'], true), 'client_secret' => $r['client_secret'], 'note' => 'The client secret is shown once. Hand it to the hospital through a secure channel.'], 201);
    }

    public function scopes(Request $request, string $id): JsonResponse
    {
        $scopes = $request->validate(['scopes' => ['required', 'array', 'min:1'], 'scopes.*' => ['string']])['scopes'];

        return response()->json(['data' => $this->presenter->present($this->registry->setScopes(IntegrationConnection::query()->findOrFail($id), $scopes, $request->user()), true)]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];

        return response()->json(['data' => $this->presenter->present($this->registry->suspend(IntegrationConnection::query()->findOrFail($id), $reason, $request->user()), true)]);
    }

    public function reinstate(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->presenter->present($this->registry->reinstate(IntegrationConnection::query()->findOrFail($id), $request->user()), true)]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->presenter->present($this->registry->revoke(IntegrationConnection::query()->findOrFail($id), $request->user()), true)]);
    }

    public function providerProfiles(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(['pending_review', 'published', 'rejected', 'suspended', 'withdrawn'])], 'q' => ['nullable', 'string', 'max:100']]);
        $q = \App\Modules\Integration\Models\ProviderPublicProfile::query()->orderBy('created_at')->limit(200);
        isset($f['status']) && $q->where('status', $f['status']);
        isset($f['q']) && $q->where('display_name', 'like', '%'.addcslashes($f['q'], '%_\\').'%');

        return response()->json(['data' => $q->get()->map(fn ($p) => ['id' => $p->id, 'connection_id' => $p->connection_id, 'organization_id' => $p->organization_id, 'external_id' => $p->external_id, 'public_slug' => $p->public_slug,
            'display_name' => $p->display_name, 'facility_type' => $p->facility_type, 'state' => $p->state, 'city' => $p->city, 'status' => $p->status, 'verified' => $p->verified, 'version' => $p->version,
            'review_note' => $p->review_note, 'published_at' => $p->published_at?->toIso8601String()])]);
    }

    public function reviewProfile(Request $request, string $id, \App\Modules\Integration\Services\PublicationService $publication): JsonResponse
    {
        $d = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject', 'suspend'])], 'verified' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        $p = $publication->review(\App\Modules\Integration\Models\ProviderPublicProfile::query()->findOrFail($id), $d['decision'], $d['verified'] ?? null, $d['note'] ?? null, $request->user());

        return response()->json(['data' => ['id' => $p->id, 'status' => $p->status, 'verified' => $p->verified, 'review_note' => $p->review_note]]);
    }

    public function publicKey(Request $request, string $id): JsonResponse
    {
        $pem = $request->validate(['public_key' => ['required', 'string', 'max:4000']])['public_key'];
        $cred = $this->registry->addPublicKey(IntegrationConnection::query()->findOrFail($id), $pem, $request->user());

        return response()->json(['data' => ['key_id' => $cred->key_id, 'kind' => $cred->kind, 'status' => $cred->status]], 201);
    }
}
