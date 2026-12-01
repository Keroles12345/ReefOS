<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LinkSupplierAccounts extends Command
{
    protected $signature = 'suppliers:link-accounts
        {--tenant= : Limit the operation to one tenant ID}
        {--apply : Create missing supplier accounts; otherwise preview only}';

    protected $description = 'Safely preview or link existing suppliers to dedicated liability accounts';

    public function handle(SupplierAccountingService $accounting): int
    {
        $wasInitialized = TenantContext::isInitialized();
        $previousTenant = TenantContext::id();
        $tenantOption = $this->option('tenant');
        $tenantIds = $tenantOption !== null
            ? [(int) $tenantOption]
            : DB::table('tenants')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($tenantIds === [] || ($tenantOption !== null && ((int) $tenantOption < 1
            || ! DB::table('tenants')->where('id', (int) $tenantOption)->exists()))) {
            $this->error('No matching tenant was found.');

            return self::FAILURE;
        }

        $total = 0;
        try {
            foreach ($tenantIds as $tenantId) {
                TenantContext::initialize($tenantId);
                $suppliers = Supplier::query()->whereNull('account_id')->orderBy('id')->get();
                $count = $suppliers->count();
                $total += $count;
                $this->line("Tenant {$tenantId}: {$count} supplier account(s) need linking.");

                if ($this->option('apply')) {
                    foreach ($suppliers as $supplier) {
                        $accounting->ensureAccountForSupplier($supplier);
                    }
                }
            }
        } finally {
            if ($wasInitialized) {
                TenantContext::initialize($previousTenant);
            } else {
                TenantContext::clear();
            }
        }

        $this->info($this->option('apply')
            ? "Linked {$total} supplier account(s)."
            : "Preview only; {$total} account(s) would be created. Use --apply to make changes.");

        return self::SUCCESS;
    }
}
