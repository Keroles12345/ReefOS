<?php

namespace App\Console\Commands;

use App\Models\Supplier;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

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

        if ($tenantIds === [] || ($tenantOption !== null
            && (! ctype_digit((string) $tenantOption)
                || (int) $tenantOption < 1
                || ! DB::table('tenants')->where('id', (int) $tenantOption)->exists()))) {
            $this->error('No matching tenant was found.');

            return self::FAILURE;
        }

        $totals = ['processed' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0, 'pending' => 0];

        try {
            foreach ($tenantIds as $tenantId) {
                TenantContext::initialize($tenantId);
                $parent = $this->parentStatus($tenantId);
                $suppliers = Supplier::query()->orderBy('id')->get();
                $counts = ['processed' => 0, 'linked' => 0, 'skipped' => 0, 'failed' => 0, 'pending' => 0];

                $parentLabel = $parent['valid']
                    ? 'valid (2101 #'.$parent['id'].')'
                    : $parent['status'];
                $this->line("Tenant {$tenantId}: parent {$parentLabel}; processing {$suppliers->count()} supplier(s).");

                foreach ($suppliers as $supplier) {
                    $counts['processed']++;
                    if ($supplier->account_id) {
                        try {
                            $accounting->ensureAccountForSupplier($supplier);
                            $counts['skipped']++;
                        } catch (Throwable) {
                            $counts['failed']++;
                            $this->warn("Tenant {$tenantId}, supplier #{$supplier->id}: invalid existing link.");
                        }

                        continue;
                    }

                    if (! $parent['valid']) {
                        $counts['failed']++;
                        $this->warn("Tenant {$tenantId}, supplier #{$supplier->id}: exact 2101 parent is not valid.");

                        continue;
                    }

                    if (! $this->option('apply')) {
                        $counts['pending']++;

                        continue;
                    }

                    try {
                        $accounting->ensureAccountForSupplier($supplier);
                        $counts['linked']++;
                    } catch (Throwable) {
                        $counts['failed']++;
                        $this->warn("Tenant {$tenantId}, supplier #{$supplier->id}: linking failed; no chart parent was changed.");
                    }
                }

                foreach ($counts as $key => $count) {
                    $totals[$key] += $count;
                }
                $this->line(
                    "Tenant {$tenantId}: processed {$counts['processed']}, linked {$counts['linked']}, "
                    ."skipped {$counts['skipped']}, failed {$counts['failed']}, pending {$counts['pending']}.",
                );
            }
        } finally {
            if ($wasInitialized) {
                TenantContext::initialize($previousTenant);
            } else {
                TenantContext::clear();
            }
        }

        $this->info(
            ($this->option('apply') ? 'Apply result: ' : 'Preview result: ')
            ."processed {$totals['processed']}, linked {$totals['linked']}, "
            ."skipped {$totals['skipped']}, failed {$totals['failed']}, pending {$totals['pending']}.",
        );

        if ($totals['failed'] > 0) {
            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->comment('Preview only; pending suppliers would be linked only after exact parent validation. Use --apply to write.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{valid:bool, id:?int, status:string}
     */
    private function parentStatus(int $tenantId): array
    {
        if (! DB::table('tenants')->where('id', $tenantId)->where('status', true)->exists()) {
            return ['valid' => false, 'id' => null, 'status' => 'tenant inactive or missing'];
        }

        $parents = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '2101')
            ->get();
        if ($parents->count() !== 1) {
            return [
                'valid' => false,
                'id' => null,
                'status' => $parents->isEmpty() ? 'missing 2101' : 'duplicate 2101',
            ];
        }

        $parent = $parents->first();
        $conflictingMarker = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('is_supplier_payables_parent', true)
            ->where('id', '!=', $parent->id)
            ->exists();
        if ($parent->name !== 'الموردون (الدائنون)'
            || $parent->type !== 'خصوم'
            || ! (bool) $parent->is_active
            || $parent->parent_account_id !== null
            || $conflictingMarker) {
            return ['valid' => false, 'id' => (int) $parent->id, 'status' => 'invalid 2101 configuration'];
        }

        return ['valid' => true, 'id' => (int) $parent->id, 'status' => 'valid'];
    }
}
