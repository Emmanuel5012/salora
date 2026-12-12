<?php

namespace App\Modules\Clinical\Models;

use Illuminate\Database\Eloquent\Model;

/** Global (not tenant-owned) diagnosis code catalogue. ICD-10 today; `system` allows ICD-11 side by side. */
class DiagnosisCatalogue extends Model
{
    protected $table = 'diagnosis_catalogue';

    protected $fillable = ['system', 'code', 'title', 'source', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
