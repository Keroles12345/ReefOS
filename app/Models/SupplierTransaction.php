<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class SupplierTransaction extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_transactions';
}
