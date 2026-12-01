<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToTenant;

class accounts extends Model
{
   use BelongsToTenant;

   protected $table = 'accounts';

    protected $fillable = [
        'acc_no',
        'name',
        'type',
        'opening_balance',
        'budget',
        'is_system',
        'is_cashbox',
        'is_active',
        'parent_account_id',
        'is_supplier_payables_parent',
        'is_supplier_payables_parent_generated',
        'is_supplier_account',
    ];

    protected $casts = [
        'is_system' => 'boolean',
        'is_cashbox' => 'boolean',
        'is_active' => 'boolean',
        'is_supplier_payables_parent' => 'boolean',
        'is_supplier_payables_parent_generated' => 'boolean',
        'is_supplier_account' => 'boolean',
    ];

}
