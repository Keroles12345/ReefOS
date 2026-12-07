<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'operation_id',
        'provider',
        'payment_method',
        'currency_id',
        'account_id',
        'amount',
        'amount_refunded',
        'currency_code',
        'booking_amount',
        'booking_amount_rounding_residual',
        'base_amount',
        'applied_base_amount',
        'unapplied_base_amount',
        'exchange_rate',
        'batch_id',
        'journal_entry_id',
        'status',
        'transaction_reference',
        'idempotency_key_hash',
        'metadata',
        'succeeded_at',
        'refunded_at',
    ];

    protected $hidden = ['idempotency_key_hash', 'metadata'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_refunded' => 'decimal:2',
            'booking_amount' => 'decimal:2',
            'booking_amount_rounding_residual' => 'decimal:8',
            'base_amount' => 'decimal:2',
            'applied_base_amount' => 'decimal:2',
            'unapplied_base_amount' => 'decimal:2',
            'exchange_rate' => 'decimal:8',
            'metadata' => 'array',
            'succeeded_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(operations::class, 'operation_id');
    }
}
