<?php

namespace App\Modules\Pharmacy\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Medication extends TenantRecord
{
    use Auditable;

    protected $fillable = ['inventory_item_id','category_id','code','generic_name','brand_name','form','strength','default_route','is_controlled','requires_prescription','sale_price_minor','currency','is_active'];

    protected function casts(): array
    {
        return ['is_controlled' => 'boolean', 'requires_prescription' => 'boolean', 'is_active' => 'boolean'];
    }

    public function ingredients(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(MedicationIngredient::class);
    }
}
