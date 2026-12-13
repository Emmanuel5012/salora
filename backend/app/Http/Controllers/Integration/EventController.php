<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Services\EventStreams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pull and acknowledge. Only the calling connection's own events are ever visible. */
class EventController extends Controller
{
    public function index(Request $request, EventStreams $streams): JsonResponse
    {
        $q = $request->validate(['cursor' => ['nullable', 'integer', 'min:0'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100'], 'wait' => ['nullable', 'integer', 'min:0', 'max:25']]);
        $page = $streams->pull($request->attributes->get('integration.connection'), isset($q['cursor']) ? (int) $q['cursor'] : null, (int) ($q['limit'] ?? 50), (int) ($q['wait'] ?? 0));

        return response()->json($page);
    }

    public function ack(Request $request, EventStreams $streams): JsonResponse
    {
        $extra = array_values(array_diff(array_keys($request->json()->all()), ['acks']));
        if ($extra) {
            throw new IntegrationException('validation_failed', 'Unknown field(s) in the request.', 422, ['unknown' => $extra]);
        }
        $data = $request->validate(['acks' => ['required', 'array', 'min:1', 'max:100'], 'acks.*.event_id' => ['required', 'string', 'max:40'],
            'acks.*.result' => ['required', 'in:received,processed,failed'], 'acks.*.error_code' => ['nullable', 'string', 'max:60']]);
        $c = $request->attributes->get('integration.connection');
        $out = [];
        foreach ($data['acks'] as $ack) {
            $out[] = ['event_id' => $ack['event_id'], 'outcome' => $streams->acknowledge($c, $ack['event_id'], $ack['result'], $ack['error_code'] ?? null)];
        }

        return response()->json(['results' => $out]);
    }
}
