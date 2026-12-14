<?php

namespace App\Modules\Communication\Models;

use App\Support\Tenancy\TenantRecord;

class OutboundMessage extends TenantRecord
{
    protected $table = 'outbound_messages';

    protected $fillable = ['channel','recipient','subject','body','purpose','kind','patient_id','entity_type','entity_id','dedupe_key','status','skip_reason','attempts','last_error',
        'provider','provider_ref','send_after','sent_at','created_by'];

    protected function casts(): array
    {
        return ['recipient' => 'encrypted', 'body' => 'encrypted', 'send_after' => 'datetime', 'sent_at' => 'datetime'];
    }
}
