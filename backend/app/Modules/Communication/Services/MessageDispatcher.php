<?php

namespace App\Modules\Communication\Services;

use App\Modules\Communication\Models\OutboundMessage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Delivers queued messages. Drivers (config `salora.messaging`):
 *   email `mail`  Laravel's mailer, so delivery depends on the MAIL_* settings (MAIL_MAILER=log writes to the log instead of sending).
 *   sms   `http`  POSTs JSON {to, message} with a bearer token to SMS_GATEWAY_URL. A generic shape, not any particular provider's API.
 *   `log`         records the message in the application log and marks it `logged`, never `sent`: nothing left the system.
 * A failure is retried with a growing delay up to `max_attempts`, then the message is `failed` for someone to look at. Neither the `mail` nor the
 * `http` driver has been run against a real mail server or SMS provider.
 */
class MessageDispatcher
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @return array{sent: int, logged: int, failed: int, retry: int} */
    public function dispatch(int $limit = 200): array
    {
        $out = ['sent' => 0, 'logged' => 0, 'failed' => 0, 'retry' => 0];
        $due = OutboundMessage::withoutGlobalScopes()->where('status', 'queued')->where(fn ($q) => $q->whereNull('send_after')->orWhere('send_after', '<=', now()))->orderBy('created_at')->limit($limit)->get();
        foreach ($due->groupBy('organization_id') as $orgId => $rows) {
            $this->tenant->runAs($orgId, function () use ($rows, &$out) {
                foreach ($rows as $row) {
                    $result = $this->deliver(OutboundMessage::query()->find($row->id) ?? $row);
                    $out[$result]++;
                }
            });
        }

        return $out;
    }

    /** @return 'sent'|'logged'|'failed'|'retry' */
    public function deliver(OutboundMessage $m): string
    {
        $driver = (string) config($m->channel === 'email' ? 'salora.messaging.email_driver' : 'salora.messaging.sms_driver', 'log');
        $m->attempts = (int) $m->attempts + 1;
        $m->provider = $driver;
        try {
            if ($driver === 'log') {
                Log::info('outbound message (not sent)', ['channel' => $m->channel, 'kind' => $m->kind, 'message_id' => $m->id]);
                $m->forceFill(['status' => 'logged', 'sent_at' => now(), 'last_error' => null])->save();

                return 'logged';
            }
            if ($m->channel === 'email' && $driver === 'mail') {
                Mail::raw((string) $m->body, fn ($msg) => $msg->to((string) $m->recipient)->subject((string) $m->subject));
            } elseif ($m->channel === 'sms' && $driver === 'http') {
                $url = (string) config('salora.messaging.sms_gateway_url');
                if ($url === '') {
                    throw new \RuntimeException('SMS_GATEWAY_URL is not set.');
                }
                $res = Http::withToken((string) config('salora.messaging.sms_gateway_token'))->timeout(10)->acceptJson()->post($url, ['to' => (string) $m->recipient, 'message' => (string) $m->body]);
                if (! $res->successful()) {
                    throw new \RuntimeException('The SMS gateway answered '.$res->status().'.');
                }
                $m->provider_ref = mb_substr((string) ($res->json('id') ?? $res->json('message_id') ?? ''), 0, 100) ?: null;
            } else {
                throw new \RuntimeException("No usable {$m->channel} driver '{$driver}'.");
            }
            $m->forceFill(['status' => 'sent', 'sent_at' => now(), 'last_error' => null])->save();

            return 'sent';
        } catch (\Throwable $e) {
            $max = (int) config('salora.messaging.max_attempts', 5);
            $m->last_error = mb_substr($e->getMessage(), 0, 300);
            if ($m->attempts >= $max) {
                $m->status = 'failed';
                $m->save();

                return 'failed';
            }
            $m->send_after = now()->addMinutes(2 ** $m->attempts);
            $m->save();

            return 'retry';
        }
    }
}
