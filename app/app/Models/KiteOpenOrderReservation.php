<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class KiteOpenOrderReservation extends Model
{
    public const ACTIVE_STATES = ['reserved', 'unknown', 'partial'];

    protected $table = 'stox_kite_open_order_reservations';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['reserved_amount' => 'decimal:4', 'filled_quantity' => 'decimal:4', 'metadata' => 'array', 'last_observed_at' => 'datetime'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BrokerConnection::class, 'broker_connection_id');
    }
}
