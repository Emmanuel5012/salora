<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Facilities\Models\Facility;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Patient extends TenantRecord
{
    use Auditable;

    // organization_id, mrn, status, search_name and phone_hash are set by PatientService, never by input.
    protected $fillable = ['first_name', 'middle_name', 'last_name', 'date_of_birth', 'sex', 'marital_status', 'blood_group', 'registered_facility_id'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date:Y-m-d', 'deceased_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['mrn', 'merged_into_id', 'registered_facility_id'];
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class, 'registered_facility_id');
    }

    public function identifiers(): HasMany { return $this->hasMany(PatientIdentifier::class); }
    public function contacts(): HasMany { return $this->hasMany(PatientContact::class); }
    public function addresses(): HasMany { return $this->hasMany(PatientAddress::class); }
    public function guardians(): HasMany { return $this->hasMany(PatientGuardian::class); }
    public function consents(): HasMany { return $this->hasMany(PatientConsent::class); }
    public function allergies(): HasMany { return $this->hasMany(PatientAllergy::class); }
    public function conditions(): HasMany { return $this->hasMany(PatientCondition::class); }
    public function alerts(): HasMany { return $this->hasMany(PatientAlert::class); }
    public function documents(): HasMany { return $this->hasMany(PatientDocument::class); }

    public function fullName(): string
    {
        return trim(preg_replace('/\s+/', ' ', "{$this->first_name} {$this->middle_name} {$this->last_name}"));   // no double space when there is no middle name
    }

    public static function searchName(string $first, ?string $middle, string $last): string
    {
        return mb_strtolower(trim("$last $first ".($middle ?? '')));
    }
}
