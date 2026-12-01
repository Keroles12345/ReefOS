<?php

namespace Database\Seeders;

use App\Models\Supplier;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SupplierSeeder extends Seeder
{
    public function run(): void
    {
        $suppliers = [
            ['name' => 'مورد تجريبي - النيل', 'address' => 'القاهرة', 'phone' => null, 'email' => 'nile-supplier@example.test'],
            ['name' => 'مورد تجريبي - البحر الأحمر', 'address' => 'الغردقة', 'phone' => null, 'email' => 'redsea-supplier@example.test'],
            ['name' => 'مورد تجريبي - مرسى علم', 'address' => 'مرسى علم', 'phone' => null, 'email' => 'marsa-supplier@example.test'],
        ];
        $wasInitialized = TenantContext::isInitialized();
        $previousTenant = TenantContext::id();
        $tenantIds = $wasInitialized && $previousTenant !== null
            ? [$previousTenant]
            : DB::table('tenants')->orderBy('id')->pluck('id')->all();

        try {
            foreach ($tenantIds as $tenantId) {
                TenantContext::initialize((int) $tenantId);
                DB::transaction(function () use ($suppliers): void {
                    foreach ($suppliers as $supplier) {
                        Supplier::updateOrCreate(
                            ['name' => $supplier['name']],
                            [...$supplier, 'status' => true]
                        );
                    }
                });
            }
        } finally {
            if ($wasInitialized) {
                TenantContext::initialize($previousTenant);
            } else {
                TenantContext::clear();
            }
        }
    }
}
