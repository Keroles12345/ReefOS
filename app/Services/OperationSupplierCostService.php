<?php

namespace App\Services;

use App\Models\Boat;
use App\Models\OperationAssignment;
use App\Models\operations;
use App\Models\Supplier;
use App\Models\Vehicle;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationSupplierCostService
{
    private const RESOURCE_EXPENSE_ACCOUNTS = [
        'boat' => 'مصروف تشغيل المراكب الخارجية',
        'vehicle' => 'مصروف تشغيل السيارات الخارجية',
    ];

    public function __construct(private SupplierAccountingService $supplierAccounting) {}

    public function assertSchemaReady(): void
    {
        $this->supplierAccounting->assertSchemaReady();
    }

    /**
     * Post one supplier liability for each external resource assignment.
     *
     * This method deliberately participates in the operation-posting transaction:
     * a failed cost must also roll back the operation revenue and cash journals.
     */
    public function postExternalLiabilities(
        operations $operation,
        int $operationJournalEntryId,
        string $region,
    ): int {
        if (DB::connection()->transactionLevel() < 1) {
            throw new \LogicException('Operation supplier costs must be posted inside the operation transaction.');
        }

        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $operation->tenant_id !== $tenantId) {
            throw ValidationException::withMessages([
                'operation_ids' => 'The operation does not belong to the active tenant.',
            ]);
        }

        $tripRegionId = TenantDatabase::table('trips')
            ->where('id', $operation->id_trip)
            ->value('region_id');
        $regionRow = TenantDatabase::table('regions')
            ->where('name', $region)
            ->where('is_active', true)
            ->first();
        $operationEntry = TenantDatabase::table('journal_entries')
            ->where('id', $operationJournalEntryId)
            ->where('status', 'posted')
            ->where('movement_no', 'OPS-'.$operation->id)
            ->first();

        if (! $tripRegionId || ! $regionRow || ! $operationEntry
            || (int) $operationEntry->tenant_id !== $tenantId
            || (string) $operationEntry->region !== $region) {
            throw ValidationException::withMessages([
                'operation_ids' => 'The operation journal or accounting region is no longer valid.',
            ]);
        }

        $participantCounts = [
            (int) $operation->adults,
            (int) $operation->children,
            (int) $operation->infants,
        ];
        if (min($participantCounts) < 0) {
            throw ValidationException::withMessages([
                'operation_ids' => 'The operation participant total is invalid.',
            ]);
        }
        $participantCount = array_sum($participantCounts);

        $assignments = OperationAssignment::query()
            ->where('operation_id', $operation->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $posted = 0;
        $expenseAccountIds = null;
        foreach ($assignments as $assignment) {
            if (! in_array($assignment->type, ['boat', 'vehicle'], true)) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'An operation assignment has an unsupported resource type.',
                ]);
            }

            $resource = $assignment->type === 'boat'
                ? Boat::query()->whereKey($assignment->resource_id)->lockForUpdate()->first()
                : Vehicle::query()->whereKey($assignment->resource_id)->lockForUpdate()->first();
            $active = $assignment->type === 'boat'
                ? (bool) ($resource?->is_active)
                : $resource?->status === 'active';

            if (! $resource
                || (int) $resource->tenant_id !== $tenantId
                || (int) $resource->region_id !== (int) $tripRegionId
                || ! $active) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'An assigned resource is missing, inactive, or outside the operation tenant or region.',
                ]);
            }

            if ($resource->ownership_type === 'internal') {
                continue;
            }
            if ($resource->ownership_type !== 'external' || ! $resource->supplier_id) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'An external resource must have a valid supplier.',
                ]);
            }

            $supplier = Supplier::query()
                ->whereKey($resource->supplier_id)
                ->where('status', true)
                ->lockForUpdate()
                ->first();
            if (! $supplier || (int) $supplier->tenant_id !== $tenantId) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'The supplier for an assigned external resource is unavailable.',
                ]);
            }

            $unitCost = $resource->supplier_price;
            if (! is_numeric($unitCost) || ! is_finite((float) $unitCost) || (float) $unitCost < 0) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'An external resource has an invalid supplier price.',
                ]);
            }
            $unitCost = round((float) $unitCost, 2);

            $costMode = $resource->supplier_cost_basis ?? 'fixed';
            if (! in_array($costMode, ['fixed', 'per_participant'], true)) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'An external resource has an unsupported supplier cost mode.',
                ]);
            }
            if ($costMode === 'per_participant' && $participantCount < 1) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'A per-participant supplier cost requires at least one participant.',
                ]);
            }

            $amount = round($unitCost * ($costMode === 'per_participant' ? $participantCount : 1), 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'External supplier costs must be greater than zero to post a liability.',
                ]);
            }

            $expenseAccountIds ??= $this->ensureOperationExpenseAccounts();
            $resourceCode = $resource->code ?? null;
            $this->supplierAccounting->postOperationLiability($supplier, [
                'expense_account_id' => $expenseAccountIds[$assignment->type],
                'transaction_date' => $operation->trip_date->toDateString(),
                'region' => $region,
                'amount' => $amount,
                'operation_id' => (int) $operation->id,
                'operation_journal_entry_id' => $operationJournalEntryId,
                'operation_reference' => 'OPS-'.$operation->id,
                'source_assignment_id' => (int) $assignment->id,
                'resource_type' => $assignment->type,
                'resource_id' => (int) $resource->id,
                'resource_name_snapshot' => (string) $resource->name,
                'resource_code_snapshot' => $resourceCode === null ? null : (string) $resourceCode,
                'resource_ownership_snapshot' => (string) $resource->ownership_type,
                'cost_mode' => $costMode,
                'participant_count' => $participantCount,
                'unit_cost' => $unitCost,
            ]);
            $posted++;
        }

        return $posted;
    }

    private function ensureOperationExpenseAccounts(): array
    {
        $this->supplierAccounting->assertSchemaReady();

        $tenantId = TenantContext::id();
        $tenant = DB::table('tenants')
            ->where('id', $tenantId)
            ->where('status', true)
            ->lockForUpdate()
            ->first();
        if (! $tenant) {
            throw ValidationException::withMessages([
                'operation_ids' => 'الشركة الحالية غير صالحة لإنشاء حسابات مصروفات الموردين.',
            ]);
        }

        $accountIds = [];
        foreach (self::RESOURCE_EXPENSE_ACCOUNTS as $resourceType => $accountName) {
            $matches = TenantDatabase::table('accounts')
                ->where('name', $accountName)
                ->lockForUpdate()
                ->get(['id']);
            if ($matches->count() > 1) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'يوجد أكثر من حساب باسم '.$accountName.'؛ راجع دليل الحسابات قبل الترحيل.',
                ]);
            }

            if ($matches->isNotEmpty()) {
                $account = $this->supplierAccounting->assertEligibleOperationExpenseAccount((int) $matches->first()->id);
                $accountIds[$resourceType] = (int) $account->id;

                continue;
            }

            $accountNumber = $this->nextExpenseAccountNumber();
            $accountId = TenantDatabase::table('accounts')->insertGetId([
                'tenant_id' => $tenantId,
                'acc_no' => $accountNumber,
                'name' => $accountName,
                'type' => 'مصروفات',
                'opening_balance' => 0,
                'budget' => 0,
                'is_cashbox' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $account = $this->supplierAccounting->assertEligibleOperationExpenseAccount((int) $accountId);
            $accountIds[$resourceType] = (int) $account->id;

            TenantDatabase::table('audit_log')->insert([
                'tenant_id' => $tenantId,
                'user' => auth()->user()?->name,
                'action' => 'إنشاء حساب مصروف مورد خارجي',
                'details' => $accountNumber.' - '.$accountName,
                'at' => now(),
            ]);
        }

        return $accountIds;
    }

    private function nextExpenseAccountNumber(): string
    {
        for ($sequence = 1; $sequence <= 99; $sequence++) {
            $candidate = '52'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
            if (! TenantDatabase::table('accounts')->where('acc_no', $candidate)->exists()) {
                return $candidate;
            }
        }

        for ($sequence = 100; $sequence <= 100000; $sequence++) {
            $candidate = '52'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            if (! TenantDatabase::table('accounts')->where('acc_no', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw ValidationException::withMessages([
            'operation_ids' => 'لم يتبق رقم حساب مصروف متاح في نطاق مصروفات التشغيل.',
        ]);
    }
}
