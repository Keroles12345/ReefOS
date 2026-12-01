<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SupplierAccountingMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no');
            $table->date('entry_date');
            $table->text('description')->nullable();
            $table->string('region');
            $table->string('status');
            $table->string('entry_type');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'supplier_transactions',
            'journal_lines',
            'journal_entries',
            'suppliers',
            'accounts',
            'currencies',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_empty_supplier_accounting_migration_can_be_rolled_back(): void
    {
        $migration = require base_path('database/migrations/2026_12_01_000001_add_supplier_accounting.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('supplier_transactions'));
        $this->assertTrue(Schema::hasColumn('suppliers', 'account_id'));
        $this->assertTrue(Schema::hasColumn('accounts', 'parent_account_id'));

        $migration->down();

        $this->assertFalse(Schema::hasTable('supplier_transactions'));
        $this->assertFalse(Schema::hasColumn('suppliers', 'account_id'));
        $this->assertFalse(Schema::hasColumn('accounts', 'parent_account_id'));
    }

    public function test_migration_rollback_refuses_to_remove_supplier_journal_history(): void
    {
        $migration = require base_path('database/migrations/2026_12_01_000001_add_supplier_accounting.php');
        $migration->up();
        $tenantId = DB::table('tenants')->insertGetId([]);
        $supplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Rollback protection supplier',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $accountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '2100',
            'name' => 'Supplier payables',
            'type' => 'خصوم',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $currencyId = DB::table('currencies')->insertGetId([]);
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => 'SUP-ROLLBACK',
            'entry_date' => '2026-12-01',
            'region' => 'Operations',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('supplier_transactions')->insert([
            'tenant_id' => $tenantId,
            'supplier_id' => $supplierId,
            'journal_entry_id' => $entryId,
            'currency_id' => $currencyId,
            'counterpart_account_id' => $accountId,
            'transaction_type' => 'liability',
            'request_key' => '11111111-1111-4111-8111-111111111111',
            'request_hash' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $migration->down();
            $this->fail('Migration rollback removed supplier journal history.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Supplier journal history exists', $exception->getMessage());
            $this->assertTrue(Schema::hasTable('supplier_transactions'));
            $this->assertTrue(Schema::hasColumn('suppliers', 'account_id'));
        }
    }
}
