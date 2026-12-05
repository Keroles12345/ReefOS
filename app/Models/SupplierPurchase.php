<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPurchase extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_purchases';

    protected $fillable = [
        'supplier_id',
        'expense_account_id',
        'cash_account_id',
        'reference_number',
        'purchase_date',
        'payment_method',
        'amount',
        'paid_amount',
        'status',
        'currency_code',
        'region',
        'notes',
        'liability_transaction_id',
        'payment_transaction_id',
        'created_by',
    ];

    protected $casts = [
        'purchase_date' => 'date',
        'amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'cash_account_id');
    }
}
