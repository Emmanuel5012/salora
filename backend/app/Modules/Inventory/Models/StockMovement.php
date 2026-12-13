<?php

namespace App\Modules\Inventory\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'stock_movements';

    protected $fillable = ['item_id','batch_id','location_id','quantity_delta','reason','reference_type','reference_id','actor_user_id','note'];

    protected function casts(): array
    {
        return ['quantity_delta' => 'string'];
    }
}
