<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boats', function (Blueprint $table): void {
            $table->string('supplier_cost_basis', 30)->default('fixed');
        });

        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('supplier_cost_basis', 30)->default('fixed');
        });

        Schema::table('supplier_transactions', function (Blueprint $table): void {
            $table->unsignedBigInteger('source_operation_id')->nullable();
            $table->unsignedBigInteger('source_assignment_id')->nullable();
            $table->foreignId('operation_journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->string('operation_reference', 30)->nullable();
            $table->string('supplier_name_snapshot')->nullable();
            $table->string('resource_type', 20)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->string('resource_name_snapshot', 100)->nullable();
            $table->string('resource_code_snapshot', 50)->nullable();
            $table->string('resource_ownership_snapshot', 20)->nullable();
            $table->string('cost_mode', 30)->nullable();
            $table->unsignedInteger('participant_count')->nullable();
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('total_cost', 15, 2)->nullable();
            $table->foreignId('expense_account_id')
                ->nullable()
                ->constrained('accounts')
                ->restrictOnDelete();

            $table->unique(
                ['tenant_id', 'source_assignment_id'],
                'supplier_tx_tenant_source_assignment_unique',
            );
            $table->index(
                ['tenant_id', 'source_operation_id'],
                'supplier_tx_tenant_operation_index',
            );
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_transactions')
            && Schema::hasColumn('supplier_transactions', 'source_assignment_id')) {
            $operationCostColumns = [
                'source_operation_id',
                'source_assignment_id',
                'operation_journal_entry_id',
                'operation_reference',
                'supplier_name_snapshot',
                'resource_type',
                'resource_id',
                'resource_name_snapshot',
                'resource_code_snapshot',
                'resource_ownership_snapshot',
                'cost_mode',
                'participant_count',
                'unit_cost',
                'total_cost',
                'expense_account_id',
            ];
            $presentOperationCostColumns = array_values(array_filter(
                $operationCostColumns,
                static fn (string $column): bool => Schema::hasColumn('supplier_transactions', $column),
            ));

            if ($presentOperationCostColumns !== [] && DB::table('supplier_transactions')
                ->where(static function ($query) use ($presentOperationCostColumns): void {
                    foreach ($presentOperationCostColumns as $column) {
                        $query->orWhereNotNull($column);
                    }
                })
                ->exists()) {
                throw new RuntimeException(
                    'Supplier operation-cost rows exist; refusing to remove their schema.',
                );
            }
        }

        foreach (['boats', 'vehicles'] as $tableName) {
            if (Schema::hasTable($tableName)
                && Schema::hasColumn($tableName, 'supplier_cost_basis')
                && DB::table($tableName)->where('supplier_cost_basis', '!=', 'fixed')->exists()) {
                throw new RuntimeException(
                    "A {$tableName} supplier cost basis is non-default; refusing to remove its schema.",
                );
            }
        }

        Schema::table('supplier_transactions', function (Blueprint $table): void {
            $table->dropForeign(['operation_journal_entry_id']);
            $table->dropForeign(['expense_account_id']);
            $table->dropUnique('supplier_tx_tenant_source_assignment_unique');
            $table->dropIndex('supplier_tx_tenant_operation_index');
            $table->dropColumn([
                'source_operation_id',
                'source_assignment_id',
                'operation_journal_entry_id',
                'operation_reference',
                'supplier_name_snapshot',
                'resource_type',
                'resource_id',
                'resource_name_snapshot',
                'resource_code_snapshot',
                'resource_ownership_snapshot',
                'cost_mode',
                'participant_count',
                'unit_cost',
                'total_cost',
                'expense_account_id',
            ]);
        });

        Schema::table('boats', function (Blueprint $table): void {
            $table->dropColumn('supplier_cost_basis');
        });

        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn('supplier_cost_basis');
        });
    }
};
