<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ACCOUNT_NUMBER = '2101';

    private const ACCOUNT_NAME = 'الموردون (الدائنون)';

    private const ACCOUNT_TYPE = 'خصوم';

    public function up(): void
    {
        $this->requireTables(['tenants', 'accounts', 'account_templates']);
        $this->requireColumns('tenants', ['id']);
        $this->requireColumns('accounts', [
            'id',
            'tenant_id',
            'acc_no',
            'name',
            'type',
            'opening_balance',
            'budget',
            'is_system',
            'is_active',
            'is_cashbox',
            'parent_account_id',
            'is_supplier_account',
            'is_supplier_payables_parent',
            'is_supplier_payables_parent_generated',
            'created_at',
            'updated_at',
        ]);
        $this->requireColumns('account_templates', [
            'acc_no',
            'name',
            'type',
            'currency_id',
            'is_cashbox',
            'created_at',
            'updated_at',
        ]);

        DB::transaction(function (): void {
            $tenants = $this->preflight();
            $now = now();

            $this->ensureTemplate($now);

            foreach ($tenants as $tenantId => $tenant) {
                $rootId = $tenant['root_id'];
                if ($rootId === null) {
                    $rootId = (int) DB::table('accounts')->insertGetId([
                        'tenant_id' => $tenantId,
                        'acc_no' => self::ACCOUNT_NUMBER,
                        'name' => self::ACCOUNT_NAME,
                        'type' => self::ACCOUNT_TYPE,
                        'opening_balance' => 0,
                        'budget' => 0,
                        'is_system' => true,
                        'is_active' => true,
                        'is_cashbox' => false,
                        'parent_account_id' => null,
                        'is_supplier_account' => false,
                        'is_supplier_payables_parent' => false,
                        'is_supplier_payables_parent_generated' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                foreach ($tenant['unparented_supplier_ids'] as $accountId) {
                    DB::table('accounts')
                        ->where('id', $accountId)
                        ->update(['parent_account_id' => $rootId]);
                }
            }
        });
    }

    public function down(): void
    {
        // Keep the root and its relationships; removing them could orphan financial history.
    }

    /**
     * Validate all tenant data and the shared template before any writes occur.
     *
     * @return array<int, array{root_id: ?int, unparented_supplier_ids: array<int, int>}>
     */
    private function preflight(): array
    {
        $conflictingMarker = DB::table('accounts')
            ->where('is_supplier_payables_parent', true)
            ->where('acc_no', '<>', self::ACCOUNT_NUMBER)
            ->first(['id', 'acc_no']);

        if ($conflictingMarker !== null) {
            throw new RuntimeException(
                "Supplier payables parent marker is set on account [{$conflictingMarker->acc_no}] "
                .'instead of [2101].'
            );
        }

        $this->validateTemplate();
        $tenants = [];

        foreach (DB::table('tenants')->pluck('id') as $tenantValue) {
            $tenantId = (int) $tenantValue;
            $roots = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('acc_no', self::ACCOUNT_NUMBER)
                ->get([
                    'id',
                    'name',
                    'type',
                    'is_active',
                    'is_cashbox',
                    'parent_account_id',
                    'is_supplier_account',
                ]);

            if ($roots->count() > 1) {
                throw new RuntimeException(
                    "Tenant [{$tenantId}] has duplicate supplier root accounts [2101]."
                );
            }

            $root = $roots->first();
            if ($root !== null
                && ($root->name !== self::ACCOUNT_NAME
                    || $root->type !== self::ACCOUNT_TYPE
                    || ! (bool) $root->is_active
                    || (bool) $root->is_cashbox
                    || $root->parent_account_id !== null
                    || (bool) $root->is_supplier_account)) {
                throw new RuntimeException(
                    "Tenant [{$tenantId}] account [2101] conflicts with the required active liability root."
                );
            }

            $unparentedSupplierIds = [];
            $supplierAccounts = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('is_supplier_account', true)
                ->get(['id', 'acc_no', 'type', 'is_active', 'parent_account_id']);

            foreach ($supplierAccounts as $supplierAccount) {
                if ($supplierAccount->type !== self::ACCOUNT_TYPE
                    || ! (bool) $supplierAccount->is_active) {
                    throw new RuntimeException(
                        "Tenant [{$tenantId}] marked supplier account [{$supplierAccount->acc_no}] "
                        .'must be an active liability account.'
                    );
                }

                if (DB::table('accounts')
                    ->where('parent_account_id', $supplierAccount->id)
                    ->exists()) {
                    throw new RuntimeException(
                        "Tenant [{$tenantId}] marked supplier account [{$supplierAccount->acc_no}] has child accounts."
                    );
                }

                $parentId = $supplierAccount->parent_account_id === null
                    ? null
                    : (int) $supplierAccount->parent_account_id;
                if ($parentId !== null && ($root === null || $parentId !== (int) $root->id)) {
                    throw new RuntimeException(
                        "Tenant [{$tenantId}] marked supplier account [{$supplierAccount->acc_no}] "
                        .'has a parent other than root account [2101].'
                    );
                }

                if ($parentId === null) {
                    $unparentedSupplierIds[] = (int) $supplierAccount->id;
                }
            }

            $tenants[$tenantId] = [
                'root_id' => $root === null ? null : (int) $root->id,
                'unparented_supplier_ids' => $unparentedSupplierIds,
            ];
        }

        return $tenants;
    }

    private function validateTemplate(): void
    {
        $templates = DB::table('account_templates')
            ->where('acc_no', self::ACCOUNT_NUMBER)
            ->get(['name', 'type', 'currency_id', 'is_cashbox']);

        if ($templates->count() > 1) {
            throw new RuntimeException('Duplicate shared account templates exist for supplier root [2101].');
        }

        $template = $templates->first();
        if ($template !== null
            && ($template->name !== self::ACCOUNT_NAME
                || $template->type !== self::ACCOUNT_TYPE
                || $template->currency_id !== null
                || (bool) $template->is_cashbox)) {
            throw new RuntimeException(
                'Shared account template [2101] conflicts with the required liability non-cashbox contract.'
            );
        }
    }

    private function ensureTemplate(mixed $now): void
    {
        if (DB::table('account_templates')->where('acc_no', self::ACCOUNT_NUMBER)->exists()) {
            return;
        }

        DB::table('account_templates')->insert([
            'acc_no' => self::ACCOUNT_NUMBER,
            'name' => self::ACCOUNT_NAME,
            'type' => self::ACCOUNT_TYPE,
            'currency_id' => null,
            'is_cashbox' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function requireTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Required table [{$table}] is missing; cannot restore supplier root accounts."
                );
            }
        }
    }

    private function requireColumns(string $table, array $columns): void
    {
        $missing = array_values(array_filter(
            $columns,
            fn (string $column): bool => ! Schema::hasColumn($table, $column),
        ));

        if ($missing !== []) {
            throw new RuntimeException(
                "Required columns are missing from [{$table}]: ".implode(', ', $missing).'.'
            );
        }
    }
};
