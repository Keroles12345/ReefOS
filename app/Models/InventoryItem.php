<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    use BelongsToTenant;

    protected $table = 'inventory_items';

    protected $fillable = [
        'name',
        'unit',
        'is_active',
    ];

    protected $casts = [
        'quantity_on_hand' => 'decimal:3',
        'carrying_value' => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
