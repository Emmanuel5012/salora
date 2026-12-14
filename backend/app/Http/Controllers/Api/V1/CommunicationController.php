<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Communication\Models\OutboundMessage;
use App\Modules\Communication\Models\StaffMessage;
use App\Modules\Communication\Models\UserNotification;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Notifications (the signed-in person's own), the email/SMS outbox (for messaging managers), and direct messages between staff.
 * Staff messages are for work coordination: they are not part of the clinical record and must not carry patient details that belong there.
 */
class CommunicationController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    // ------------------------------------------------------------ notifications

    public function notifications(Request $request): JsonResponse
    {
        $q = UserNotification::query()->where('user_id', $request->user()->id)->orderByDesc('created_at')->orderByDesc('id');
        if ($request->boolean('unread')) {
            $q->whereNull('read_at');
        }
        $page = $q->cursorPaginate(30);

        return response()->json($page);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread' => UserNotification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->count()]]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $n = UserNotification::query()->where('user_id', $request->user()->id)->findOrFail($id);   // someone else's notification does not exist
        $n->read_at ??= now();
        $n->save();

        return response()->json(['data' => $n]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $count = UserNotification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked' => $count]]);
    }

    // ------------------------------------------------------------ outbox

    public function outbox(Request $request): JsonResponse
    {
        Gate::authorize('messaging.manage');
        $f = $request->validate(['status' => ['nullable', Rule::in(['queued', 'sent', 'logged', 'failed', 'skipped', 'cancelled'])], 'channel' => ['nullable', Rule::in(['email', 'sms'])], 'patient_id' => ['nullable', 'string', 'size:26']]);
        $q = OutboundMessage::query()->orderByDesc('created_at')->orderByDesc('id');
        foreach (['status', 'channel', 'patient_id'] as $k) {
            isset($f[$k]) && $q->where($k, $f[$k]);
        }
        $page = $q->cursorPaginate(50);
        // The list shows that a message exists and what happened to it; the text and address are not returned.
        $page->through(fn (OutboundMessage $m) => $m->only(['id', 'channel', 'purpose', 'kind', 'patient_id', 'entity_type', 'entity_id', 'status', 'skip_reason', 'attempts', 'last_error', 'provider', 'sent_at', 'created_at']));

        return response()->json($page);
    }

    public function retry(string $id): JsonResponse
    {
        Gate::authorize('messaging.manage');
        $m = OutboundMessage::query()->findOrFail($id);
        abort_unless(in_array($m->status, ['failed', 'cancelled'], true), 409, 'Only a failed or cancelled message can be retried.');
        $m->forceFill(['status' => 'queued', 'attempts' => 0, 'last_error' => null, 'send_after' => now()])->save();

        return response()->json(['data' => $m->only(['id', 'status'])]);
    }

    public function cancel(string $id): JsonResponse
    {
        Gate::authorize('messaging.manage');
        $m = OutboundMessage::query()->findOrFail($id);
        abort_unless($m->status === 'queued', 409, 'Only a message still waiting to go can be cancelled.');
        $m->forceFill(['status' => 'cancelled'])->save();

        return response()->json(['data' => $m->only(['id', 'status'])]);
    }

    // ------------------------------------------------------------ staff messages

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate(['to_user_id' => ['required', 'integer'], 'subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'min:1', 'max:5000'], 'thread_id' => ['nullable', 'string', 'size:26']]);
        $recipient = OrganizationMembership::query()->where('status', 'active')->where('user_id', $data['to_user_id'])->first();
        abort_if($recipient === null || (int) $data['to_user_id'] === $request->user()->id, 422, 'Choose another active member of staff in this organization.');
        $thread = $data['thread_id'] ?? null;
        if ($thread !== null) {
            abort_unless(StaffMessage::query()->where('thread_id', $thread)->where(fn ($q) => $q->where('from_user_id', $request->user()->id)->orWhere('to_user_id', $request->user()->id))->exists(), 404);
        }
        $msg = StaffMessage::query()->create(['thread_id' => $thread ?? (string) Str::ulid(), 'from_user_id' => $request->user()->id, 'to_user_id' => $data['to_user_id'],
            'subject' => $data['subject'], 'body' => $data['body']]);
        \App\Modules\Communication\Services\Notifier::safely(fn () => app(\App\Modules\Communication\Services\Notifier::class)->toUser((int) $data['to_user_id'], 'staff_message', 'New message: '.mb_substr($data['subject'], 0, 120), null, 'staff_message', $msg->id));

        return response()->json(['data' => $this->present($msg, true)], 201);
    }

    public function inbox(Request $request): JsonResponse
    {
        $page = StaffMessage::query()->where('to_user_id', $request->user()->id)->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(30);
        $page->through(fn (StaffMessage $m) => $this->present($m, false));

        return response()->json($page);
    }

    public function sent(Request $request): JsonResponse
    {
        $page = StaffMessage::query()->where('from_user_id', $request->user()->id)->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(30);
        $page->through(fn (StaffMessage $m) => $this->present($m, false));

        return response()->json($page);
    }

    /** Open one message (marks it read when you are the recipient). Only its sender and recipient can read it. */
    public function show(Request $request, string $id): JsonResponse
    {
        $m = StaffMessage::query()->where(fn ($q) => $q->where('from_user_id', $request->user()->id)->orWhere('to_user_id', $request->user()->id))->findOrFail($id);
        if ($m->to_user_id === $request->user()->id && $m->read_at === null) {
            $m->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['data' => $this->present($m, true) + ['thread' => StaffMessage::query()->where('thread_id', $m->thread_id)->orderBy('created_at')->orderBy('id')->get()->map(fn ($t) => $this->present($t, true))]]);
    }

    private function present(StaffMessage $m, bool $withBody): array
    {
        $names = User::query()->whereIn('id', [$m->from_user_id, $m->to_user_id])->pluck('name', 'id');

        return ['id' => $m->id, 'thread_id' => $m->thread_id, 'from_user_id' => $m->from_user_id, 'from' => $names[$m->from_user_id] ?? null, 'to_user_id' => $m->to_user_id, 'to' => $names[$m->to_user_id] ?? null,
            'subject' => $m->subject, 'read_at' => $m->read_at, 'created_at' => $m->created_at] + ($withBody ? ['body' => $m->body] : []);
    }
}
