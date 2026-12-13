<?php

namespace App\Modules\Integration\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A person answers a request waiting in the hospital's own inbox. The decision is queued locally and sent by the next pass (or now). */
class ConnectorDecide extends Command
{
    protected $signature = 'connector:decide {booking_id} {decision : accept|reject|propose} {--when= : ISO time for accept/propose} {--reference= : the hospital\'s own reference} {--reason= : reason code for reject} {--message= : message the visitor will read}';

    protected $description = 'Answer a booking request waiting in the hospital inbox.';

    public function handle(): int
    {
        $row = DB::table('connector_booking_inbox')->where('booking_id', $this->argument('booking_id'))->first();
        if (! $row || $row->status !== 'new') {
            $this->error('No open request with that id in the inbox.');

            return self::FAILURE;
        }
        $d = $this->argument('decision');
        $body = array_filter(['decision' => $d, 'confirmed_for' => $d === 'accept' ? $this->option('when') : null, 'proposed_for' => $d === 'propose' ? $this->option('when') : null,
            'hospital_reference' => $this->option('reference'), 'reason_code' => $this->option('reason'), 'public_message' => $this->option('message')], fn ($v) => $v !== null && $v !== '');
        DB::transaction(function () use ($row, $body, $d) {
            DB::table('connector_outbox')->insert(['id' => (string) Str::ulid(), 'kind' => 'decision', 'booking_id' => $row->booking_id, 'payload' => json_encode($body),
                'idempotency_key' => 'decision-'.$row->booking_id.'-'.Str::lower(Str::random(6)), 'status' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('connector_booking_inbox')->where('id', $row->id)->update(['status' => $d === 'propose' ? 'new' : 'decided', 'updated_at' => now()]);
        });
        $this->info('Queued. It is sent on the next connector pass.');
        return self::SUCCESS;
    }
}
