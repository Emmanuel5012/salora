<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One immutable step in a sample's chain of custody (auto-increment id keeps strict order). */
class LabSampleEvent extends Model
{
    use BelongsToTenant, StampsCreation;

    public $timestamps = false;

    protected $table = 'lab_sample_events';

    protected $fillable = ['sample_id', 'event', 'actor_user_id', 'note'];
}
