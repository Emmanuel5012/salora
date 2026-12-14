<?php

namespace App\Modules\Finance\Models;

use App\Support\Tenancy\TenantRecord;

class Refund extends TenantRecord
{
    protected $fillable = ['payment_id','invoice_id','amount_minor','reason','requested_by'];

    protected function casts(): array
    {
        return ['amount_minor'=>'integer', 'decided_at'=>'datetime', 'paid_out_at'=>'datetime'];
    }
}
