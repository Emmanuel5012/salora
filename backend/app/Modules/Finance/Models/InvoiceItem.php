<?php

namespace App\Modules\Finance\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class InvoiceItem extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['invoice_id','source_type','source_id','source_key','category','description','quantity','unit_price_minor','line_total_minor'];

    protected function casts(): array
    {
        return ['unit_price_minor'=>'integer','line_total_minor'=>'integer', 'quantity'=>'string'];
    }
}
