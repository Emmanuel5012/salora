<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** For load balancers and uptime monitors. Deliberately tells the outside world nothing about versions, hosts or which dependency failed. */
class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    public function ready(): JsonResponse
    {
        try {
            DB::select('select 1');
            Cache::put('health-check', 1, 10);
            $ok = Cache::get('health-check') === 1;
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }

        return response()->json(['status' => $ok ? 'ok' : 'unavailable'], $ok ? 200 : 503);
    }
}
