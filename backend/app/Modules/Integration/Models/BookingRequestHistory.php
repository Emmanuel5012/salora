<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Append-only: rows are written once and never changed or removed (the model refuses). */
class BookingRequestHistory extends Model
{
    use HasUlids;

    protected $table = 'booking_request_history';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Booking history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Booking history is append-only.'));
    }
}
