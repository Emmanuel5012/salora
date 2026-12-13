<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Modules\Integration\Services\PublicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Publication endpoints (INTEGRATION_API.md section 4). The connection in the token decides whose profile is touched; nothing else can. */
class ProviderController extends Controller
{
    public function __construct(private readonly PublicationService $publication) {}

    public function putProfile(Request $request, string $externalId): JsonResponse
    {
        return response()->json($this->publication->upsertProfile($request->attributes->get('integration.connection'), $externalId, $request->json()->all()));
    }

    public function deleteProfile(Request $request, string $externalId): JsonResponse
    {
        return response()->json($this->publication->withdrawProfile($request->attributes->get('integration.connection'), $externalId));
    }

    public function putItem(Request $request, string $kind, string $externalId): JsonResponse
    {
        return response()->json($this->publication->upsertItem($request->attributes->get('integration.connection'), $kind, $externalId, $request->json()->all()));
    }

    public function deleteItem(Request $request, string $kind, string $externalId): JsonResponse
    {
        $profile = (string) $request->query('profile_external_id', '');

        return response()->json($this->publication->withdrawItem($request->attributes->get('integration.connection'), $kind, $externalId, $profile));
    }

    public function batch(Request $request): JsonResponse
    {
        $items = $request->json()->all();
        $items = array_is_list($items) ? $items : ($items['items'] ?? []);

        return response()->json(['results' => $this->publication->batch($request->attributes->get('integration.connection'), is_array($items) ? $items : [])], 207);
    }

    public function availability(Request $request): JsonResponse
    {
        return response()->json($this->publication->setAvailability($request->attributes->get('integration.connection'), $request->json()->all()));
    }
}
