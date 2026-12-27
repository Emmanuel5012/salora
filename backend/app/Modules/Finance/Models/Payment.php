<?php

namespace App\Modules\Finance\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class Payment extends TenantRecord
{
    use StampsCreation;

    protected const STAMPED = 'received_at';

    public $timestamps = false;

    protected $fillable = ['facility_id','invoice_id','patient_id','receipt_number','method','amount_minor','currency','reference','idempotency_key','intent_id','received_by'];

    protected function casts(): array
    {
        return ['amount_minor'=>'integer', 'received_at'=>'datetime'];
    }
}
