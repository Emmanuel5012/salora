<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\PatientPortal\Services\BookingPaymentService;
use App\Modules\PatientPortal\Services\PatientLinkService;
use App\Modules\PatientPortal\Services\PatientRecordService;
use App\Modules\PatientPortal\Services\SlotBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Everything a signed-in patient can do. They are only ever the account behind the token: no id of a person is accepted from the client. */
class PatientPortalController extends Controller
{
    public function __construct(private readonly SlotBookingService $bookings, private readonly BookingPaymentService $payments, private readonly PatientRecordService $records, private readonly PatientLinkService $links) {}

    private function profile(string $slug): MarketplaceProfile
    {
        return MarketplaceProfile::withoutGlobalScopes()->listed()->where('slug', $slug)->firstOrFail();
    }

    public function slots(Request $request, string $slug): JsonResponse
    {
        $f = $request->validate(['provider_id' => ['nullable', 'string', 'size:26']]);

        return response()->json(['data' => $this->bookings->openSlots($this->profile($slug), $f['provider_id'] ?? null)]);
    }

    public function book(Request $request, string $slug): JsonResponse
    {
        $d = $request->validate(['slot_id' => ['required', 'string', 'size:26'], 'service_id' => ['required', 'string', 'size:26'], 'note' => ['nullable', 'string', 'max:300'], 'consent' => ['required', 'accepted']]);
        [$booking, $existed] = $this->bookings->book($request->user(), $this->profile($slug), $d['slot_id'], $d['service_id'], $d['note'] ?? null);

        return response()->json(['data' => $this->bookings->present($booking)], $existed ? 200 : 201);
    }

    public function booking(Request $request, string $reference): JsonResponse
    {
        return response()->json(['data' => $this->bookings->present($this->bookings->mine($request->user(), $reference))]);
    }

    public function cancel(Request $request, string $reference): JsonResponse
    {
        return response()->json(['data' => $this->bookings->present($this->bookings->cancel($request->user(), $reference))]);
    }

    public function pay(Request $request, string $reference): JsonResponse
    {
        return response()->json(['data' => ['checkout_url' => $this->payments->start($this->bookings->mine($request->user(), $reference), $request->user())]]);
    }

    /** Called when the person comes back from the payment page. The provider is asked; what the browser says is ignored. */
    public function checkPayment(Request $request, string $reference): JsonResponse
    {
        return response()->json(['data' => $this->bookings->present($this->payments->check($this->bookings->mine($request->user(), $reference)))]);
    }

    public function connectCode(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->links->issueCode($request->user())]);
    }

    public function appointments(Request $request): JsonResponse
    {
        return $this->list($request, $this->records->appointments($request->user()));
    }

    public function prescriptions(Request $request): JsonResponse
    {
        return $this->list($request, $this->records->prescriptions($request->user()));
    }

    public function bills(Request $request): JsonResponse
    {
        return $this->list($request, $this->records->bills($request->user()));
    }

    public function labResults(Request $request): JsonResponse
    {
        return $this->list($request, $this->records->labResults($request->user()));
    }

    /** `hospitals` tells the client whether an empty list means "nothing yet" or "no hospital has connected you yet". */
    private function list(Request $request, Collection $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['hospitals' => $this->records->hospitals($request->user()), 'limit' => PatientRecordService::LIMIT]])->header('Cache-Control', 'no-store');
    }
}
