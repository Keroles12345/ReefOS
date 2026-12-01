<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Supplier extends Model
{
    use BelongsToTenant;

    protected $table = 'suppliers';

    protected $fillable = ['name', 'address', 'phone', 'email', 'status'];

    protected $casts = ['status' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (): void {
            if (app(\App\Services\SupplierAccountingService::class)->schemaReady()
                && DB::connection()->transactionLevel() === 0) {
                throw ValidationException::withMessages([
                    'supplier' => 'يجب إنشاء المورد وربط حسابه المحاسبي ضمن معاملة واحدة.',
                ]);
            }
        });

        static::created(function (Supplier $supplier): void {
            $accounting = app(\App\Services\SupplierAccountingService::class);
            if ($accounting->schemaReady()) {
                $accounting->ensureAccountForSupplier($supplier);
            }
        });

        static::updated(function (Supplier $supplier): void {
            if ($supplier->wasChanged('name') && $supplier->account_id
                && app(\App\Services\SupplierAccountingService::class)->schemaReady()) {
                app(\App\Services\SupplierAccountingService::class)->syncAccountName($supplier);
            }
        });
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(\App\Models\SupplierTransaction::class);
    }

    public function boats(): HasMany
    {
        return $this->hasMany(Boat::class, 'supplier_id');
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class, 'supplier_id');
    }
}
