<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConflict;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use App\Modules\Integration\Services\ConnectionPresenter;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A hospital administrator's view of its own connection to the central platform. Every lookup is inside the caller's own organization. */
class IntegrationAdminController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly ConnectionRegistry $registry, private readonly ConnectionPresenter $presenter) {}

    public function index(): JsonResponse
    {
        Gate::authorize('integrations.view');
        $rows = IntegrationConnection::query()->where('organization_id', $this->tenant->requireId())->where('status', '<>', 'revoked')->orderBy('created_at')->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->presenter->present($c))]);
    }

    public function events(Request $request, string $id): JsonResponse
    {
        Gate::authorize('integrations.view');
        $c = $this->mine($id);
        $status = $request->validate(['status' => ['nullable', 'in:pending,delivered,acknowledged,failed,dead,expired']])['status'] ?? null;
        $q = IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->orderByDesc('sequence')->limit(100);
        $status && $q->where('status', $status);

        return response()->json(['data' => $q->get()->map(fn ($e) => $this->presenter->event($e))]);
    }

    public function registerWebhook(Request $request, string $id): JsonResponse
    {
        Gate::authorize('integrations.manage');
        $data = $request->validate(['url' => ['required', 'string', 'max:500'], 'event_types' => ['nullable', 'array'], 'event_types.*' => ['string', 'max:60']]);
        $r = $this->registry->registerWebhook($this->mine($id), $data['url'], $data['event_types'] ?? null, $request->user());

        return response()->json(['data' => $this->presenter->present($this->mine($id)), 'signing_secret' => $r['signing_secret'],
            'note' => $r['signing_secret'] ? 'Store the signing secret now. It is not shown again.' : null], $r['signing_secret'] ? 201 : 200);
    }

    public function rotateWebhookSecret(Request $request, string $id): JsonResponse
    {
        Gate::authorize('integrations.manage');

        return response()->json(['signing_secret' => $this->registry->rotateWebhookSecret($this->mine($id), $request->user()), 'note' => 'Both secrets sign until the old one is retired.'], 201);
    }

    public function rotate(Request $request, string $id): JsonResponse
    {
        Gate::authorize('integrations.manage');
        $r = $this->registry->rotate($this->mine($id), $request->user());

        return response()->json(['key_id' => $r['key_id'], 'client_secret' => $r['client_secret'], 'note' => 'Shown once. Switch the connector to it, then retire the old credential.'], 201);
    }

    public function retire(Request $request, string $id, string $keyId): JsonResponse
    {
        Gate::authorize('integrations.manage');
        $cred = $this->registry->retire($this->mine($id), $keyId, $request->user());

        return response()->json(['data' => ['key_id' => $cred->key_id, 'status' => $cred->status]]);
    }

    public function conflicts(): JsonResponse
    {
        Gate::authorize('integrations.view');
        $ids = IntegrationConnection::query()->where('organization_id', $this->tenant->requireId())->pluck('id');
        $rows = IntegrationConflict::query()->whereIn('connection_id', $ids)->orderByRaw("status = 'open' desc")->orderByDesc('created_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($x) => $x->only(['id', 'connection_id', 'kind', 'local_summary', 'remote_summary', 'status', 'resolution_note']) + ['created_at' => $x->created_at->toIso8601String()])]);
    }

    public function resolveConflict(Request $request, string $id): JsonResponse
    {
        Gate::authorize('integrations.manage');
        $note = $request->validate(['resolution_note' => ['required', 'string', 'min:3', 'max:300'], 'retry' => ['nullable', 'boolean']]);
        $ids = IntegrationConnection::query()->where('organization_id', $this->tenant->requireId())->pluck('id');
        $conflict = IntegrationConflict::query()->whereIn('connection_id', $ids)->findOrFail($id);
        if ($conflict->status === 'resolved') {
            throw new IntegrationException('invalid_state', 'Already resolved.', 409);
        }
        if (($note['retry'] ?? false) && $conflict->kind === 'dead_letter' && $conflict->event_row_id) {
            // Try the undelivered event again: it keeps its id, so the receiver's duplicate protection still applies.
            IntegrationEvent::query()->whereKey($conflict->event_row_id)->where('status', 'dead')->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'expires_at' => now()->addHours((int) config('salora.integration.give_up_after_hours', 24)), 'last_error' => null]);
        }
        $conflict->forceFill(['status' => 'resolved', 'resolved_by' => $request->user()->id, 'resolution_note' => $note['resolution_note'], 'resolved_at' => now()])->save();

        return response()->json(['data' => $conflict->only(['id', 'status', 'resolution_note'])]);
    }

    /** Another organization's connection is a 404: its existence is not shared. */
    private function mine(string $id): IntegrationConnection
    {
        return IntegrationConnection::query()->where('organization_id', $this->tenant->requireId())->where('status', '<>', 'revoked')->findOrFail($id);
    }
}
