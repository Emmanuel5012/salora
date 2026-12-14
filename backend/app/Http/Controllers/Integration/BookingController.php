<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Modules\Integration\Services\ProviderBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The hospital's side of a booking request. Only requests addressed to the calling connection exist for it. */
class BookingController extends Controller
{
    public function __construct(private readonly ProviderBookingService $bookings) {}

    public function show(Request $request, string $bookingId): JsonResponse
    {
        return response()->json(['data' => $this->bookings->show($request->attributes->get('integration.connection'), $bookingId)]);
    }

    public function decision(Request $request, string $bookingId): JsonResponse
    {
        return response()->json(['data' => $this->bookings->decide($request->attributes->get('integration.connection'), $bookingId, $request->json()->all())]);
    }

    public function payment(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->bookings->reportPayment($request->attributes->get('integration.connection'), $request->json()->all())]);
    }

    public function notify(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->bookings->notify($request->attributes->get('integration.connection'), $request->json()->all())]);
    }

    public function status(Request $request, string $bookingId): JsonResponse
    {
        return response()->json(['data' => $this->bookings->changeStatus($request->attributes->get('integration.connection'), $bookingId, $request->json()->all())]);
    }
}
