<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->foreignId('parent_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_supplier_payables_parent')->default(false);
            $table->boolean('is_supplier_payables_parent_generated')->default(false);
            $table->boolean('is_supplier_account')->default(false);
            $table->index(['tenant_id', 'parent_account_id'], 'accounts_tenant_parent_index');
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->foreignId('account_id')->nullable()->unique()
                ->constrained('accounts')->restrictOnDelete();
        });

        Schema::create('supplier_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()
                ->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
            $table->foreignId('counterpart_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->unique()
                ->constrained('supplier_transactions')->restrictOnDelete();
            $table->foreignId('opening_supplier_id')->nullable()->unique()
                ->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('transaction_type', 20);
            $table->string('request_key', 36);
            $table->char('request_hash', 64);
            $table->string('reference_number', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'request_key'], 'supplier_tx_tenant_request_unique');
            $table->unique(
                ['tenant_id', 'supplier_id', 'transaction_type', 'reference_number'],
                'supplier_tx_reference_unique',
            );
            $table->index(['tenant_id', 'supplier_id', 'created_at'], 'supplier_tx_statement_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_transactions') && DB::table('supplier_transactions')->exists()) {
            throw new RuntimeException('Supplier journal history exists; refusing to remove its schema.');
        }

        if (Schema::hasColumn('suppliers', 'account_id')
            && DB::table('suppliers')->whereNotNull('account_id')->exists()) {
            throw new RuntimeException('Supplier accounts are linked; refusing to remove their schema.');
        }

        if (Schema::hasColumn('accounts', 'is_supplier_account')) {
            $generatedAccountIds = DB::table('accounts')
                ->where('is_supplier_account', true)
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('journal_lines')
                        ->whereColumn('journal_lines.account_id', 'accounts.id');
                })
                ->pluck('id');
            DB::table('accounts')->whereIn('id', $generatedAccountIds)->delete();
        }

        if (Schema::hasColumn('accounts', 'is_supplier_payables_parent_generated')) {
            DB::table('accounts')
                ->where('is_supplier_payables_parent_generated', true)
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('accounts as child')
                        ->whereColumn('child.parent_account_id', 'accounts.id');
                })
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('journal_lines')
                        ->whereColumn('journal_lines.account_id', 'accounts.id');
                })
                ->delete();
        }

        Schema::dropIfExists('supplier_transactions');
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropUnique('suppliers_account_id_unique');
            $table->dropConstrainedForeignId('account_id');
        });
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropIndex('accounts_tenant_parent_index');
            $table->dropConstrainedForeignId('parent_account_id');
            $table->dropColumn([
                'is_supplier_payables_parent',
                'is_supplier_payables_parent_generated',
                'is_supplier_account',
            ]);
        });
    }
};
