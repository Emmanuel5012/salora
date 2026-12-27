<?php

namespace App\Modules\Pharmacy\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class Dispensation extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['facility_id','location_id','type','prescription_id','patient_id','dispensed_by','currency','sale_number','payment_method','payment_reference','paid_minor','gross_minor','discount_minor','discount_reason','vat_minor','approved_by','shift_id'];
}
