<?php

namespace App\Modules\Finance\Models;

use App\Support\Tenancy\TenantRecord;

class PaymentIntent extends TenantRecord
{
    protected $fillable = ['invoice_id','gateway','reference','amount_minor','currency','checkout_url','created_by'];

    protected function casts(): array
    {
        return ['amount_minor'=>'integer', 'completed_at'=>'datetime'];
    }
}
