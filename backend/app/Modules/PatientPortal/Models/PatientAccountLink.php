<?php

namespace App\Modules\PatientPortal\Models;

use App\Support\Tenancy\TenantRecord;

/** Opens one hospital's record of one patient to one account. Created only by staff of that hospital. */
class PatientAccountLink extends TenantRecord
{
    protected $fillable = ['patient_account_id', 'patient_id', 'linked_by'];
}
