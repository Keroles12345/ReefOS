<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class operations extends Model
{
    use BelongsToTenant;

    protected $table = 'operations';

    protected $fillable = [
        'booking_id',
        'id_trip',
        'id_company',
        'supplier_id',
        'customer_id',
        'trip_hotel_id',
        'custom_hotel_name',
        'id_currency',
        'trip_date',
        'trip_time',
        'time_pickup',
        'without_transfer',
        'number_room',
        'adults',
        'children',
        'infants',
        'price_adult',
        'price_child',
        'price_infant',
        'subtotal',
        'amount_extra',
        'amount_discount',
        'rate_tax',
        'amount_tax',
        'amount_total',
        'totalamount',
        'method_payment',
        'status_payment',
        'amount_paid',
        'amount_remaining',
        'remarks',
        'status',
        'booking_status',
        'by_created',
    ];

    protected $casts = [
        'trip_date' => 'date',
        'trip_time' => 'string',
        'time_pickup' => 'string',
        'without_transfer' => 'boolean',

        'adults' => 'integer',
        'children' => 'integer',
        'infants' => 'integer',

        'price_adult' => 'decimal:2',
        'price_child' => 'decimal:2',
        'price_infant' => 'decimal:2',

        'subtotal' => 'decimal:2',
        'amount_extra' => 'decimal:2',
        'amount_discount' => 'decimal:2',
        'rate_tax' => 'decimal:2',
        'amount_tax' => 'decimal:2',
        'amount_total' => 'decimal:2',
        'totalamount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'amount_remaining' => 'decimal:2',
    ];

    public function ticket()
    {
        return $this->hasOne(Ticket::class, 'operation_id');
    }

    public function tripHotel()
    {
        return $this->belongsTo(Trips_hotels::class, 'trip_hotel_id');
    }

    public function trip()
    {
        return $this->belongsTo(Trips::class, 'id_trip');
    }

    public function customer()
    {
        return $this->belongsTo(customers::class, 'customer_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_created');
    }

    public function currency()
    {
        return $this->belongsTo(Currencies::class, 'id_currency');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'operation_id');
    }
}
