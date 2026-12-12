<?php

namespace App\Modules\Scheduling\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Append-only status history of an appointment. */
class AppointmentHistory extends Model
{
    use BelongsToTenant;

    protected $table = 'appointment_history';

    public $timestamps = false;

    protected $fillable = ['appointment_id', 'from_status', 'to_status', 'actor_user_id', 'note'];
}
