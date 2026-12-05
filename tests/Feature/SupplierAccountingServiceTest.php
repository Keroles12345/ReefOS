<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\Admin\SupplierAccountingController;
use App\Http\Controllers\Admin\SupplierBalanceController;
use App\Models\User;
use App\Services\SupplierAccountingService;
use App\Services\InventoryAccountingService;
use App\Support\SystemPermissions;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SupplierAccountingServiceTest extends TestCase
{
    private int $tenantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystemPermissionTables();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('password_hash')->nullable();
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id')->nullable()->unique();
            $table->string('name');
            $table->text('address')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->unsignedBigInteger('parent_account_id')->nullable();
            $table->boolean('is_supplier_payables_parent')->default(false);
            $table->boolean('is_supplier_payables_parent_generated')->default(false);
            $table->boolean('is_supplier_account')->default(false);
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'acc_no']);
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('id_trip');
            $table->string('booking_id');
            $table->date('trip_date');
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('key');
            $table->text('value')->nullable();
            $table->unique(['tenant_id', 'key']);
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no')->unique();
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
        Schema::create('employee_custody_deposits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
        });
        Schema::create('supplier_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('journal_entry_id')->unique();
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('counterpart_account_id');
            $table->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $table->unsignedBigInteger('opening_supplier_id')->nullable()->unique();
            $table->unsignedBigInteger('source_operation_id')->nullable();
            $table->unsignedBigInteger('source_assignment_id')->nullable()->unique();
            $table->unsignedBigInteger('operation_journal_entry_id')->nullable();
            $table->string('operation_reference')->nullable();
            $table->string('resource_type')->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->string('resource_name_snapshot')->nullable();
            $table->string('resource_code_snapshot')->nullable();
            $table->string('resource_ownership_snapshot')->nullable();
            $table->string('supplier_name_snapshot')->nullable();
            $table->string('cost_mode')->nullable();
            $table->unsignedInteger('participant_count')->nullable();
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('total_cost', 15, 2)->nullable();
            $table->unsignedBigInteger('expense_account_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('transaction_type', 20);
            $table->string('request_key', 36);
            $table->char('request_hash', 64);
            $table->string('reference_number', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'request_key']);
        });
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('user')->nullable();
            $table->string('action')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('at')->nullable();
        });

        $this->tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Supplier accounting test',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantContext::initialize($this->tenantId);
        DB::table('accounts')->insert([
            'tenant_id' => $this->tenantId,
            'acc_no' => '2101',
            'name' => 'الموردون (الدائنون)',
            'type' => 'خصوم',
            'opening_balance' => 0,
            'budget' => 0,
            'parent_account_id' => null,
            'is_supplier_payables_parent' => false,
            'is_supplier_payables_parent_generated' => false,
            'is_supplier_account' => false,
            'is_cashbox' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('currencies')->insert(['code' => 'EGP', 'is_active' => true]);
        DB::table('regions')->insert(['tenant_id' => $this->tenantId, 'name' => 'Operations', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach ([
            'inventory_movements',
            'inventory_items',

            'audit_log',
            'supplier_transactions',
            'journal_lines',
            'journal_entries',
            'employee_custody_deposits',
            'operations',
            'trips',
            'settings',
            'boats',
            'regions',
            'currencies',
            'accounts',
            'suppliers',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_supplier_liability_and_payment_create_balanced_posted_entries_and_positive_payable_balance(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'External boat provider']);
        $expenseId = $this->createAccount('5101', 'Boat service expense', 'مصروفات');
        $cashId = $this->createAccount('1101', 'Bank', 'أصول', true);

        $liability = $accounting->postTransaction($supplier, 'liability', $this->transactionData(
            $expenseId,
            '5000.00',
            (string) Str::uuid(),
            'INV-5000',
        ));
        $paymentData = $this->transactionData($cashId, '2000.00', (string) Str::uuid(), 'PAY-2000');
        $payment = $accounting->postTransaction($supplier, 'payment', $paymentData);
        $replay = $accounting->postTransaction($supplier, 'payment', $paymentData);

        $this->assertSame($payment->id, $replay->id);
        $this->assertTrue($replay->replayed);
        $this->assertSame(300000, $accounting->postedPayableCents((int) $supplier->account_id));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $liability->journal_entry_id)->value('status'));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $payment->journal_entry_id)->value('status'));
        $this->assertSame(2, DB::table('journal_lines')->where('entry_id', $liability->journal_entry_id)->count());
        $this->assertSame(5000.0, (float) DB::table('journal_lines')->where('entry_id', $liability->journal_entry_id)->sum('debit'));
        $this->assertSame(5000.0, (float) DB::table('journal_lines')->where('entry_id', $liability->journal_entry_id)->sum('credit'));
    }

    public function test_credit_inventory_purchase_posts_through_real_supplier_ledger(): void
    {
        $inventoryMigration = require database_path('migrations/2026_12_03_000002_create_inventory_tables.php');
        $inventoryMigration->up();
        $supplierInventoryMigration = require database_path('migrations/2026_12_03_000003_extend_inventory_purchases_for_suppliers.php');
        $supplierInventoryMigration->up();

        $inventoryAccountId = $this->createAccount('1301', 'Inventory', 'أصول');
        $supplierAccounting = app(SupplierAccountingService::class);
        $supplier = $supplierAccounting->createSupplier(['name' => 'Inventory supplier']);
        $inventory = app(InventoryAccountingService::class);
        $inventory->createItem('Fuel', 'liter');
        $itemId = (int) DB::table('inventory_items')->where('name', 'Fuel')->value('id');
        $requestKey = (string) Str::uuid();

        $movement = $inventory->purchase([
            'payment_method' => 'credit',
            'supplier_id' => $supplier->id,
            'inventory_item_id' => $itemId,
            'quantity' => '2',
            'unit_cost' => '27.50',
            'transaction_date' => '2026-12-01',
            'region' => 'Operations',
            'reference_number' => 'STOCK-55',
            'notes' => null,
            'request_key' => $requestKey,
        ]);

        $supplierTransaction = DB::table('supplier_transactions')
            ->where('request_key', $requestKey)
            ->first();
        $this->assertNotNull($supplierTransaction);
        $lines = DB::table('journal_lines')
            ->where('entry_id', $supplierTransaction->journal_entry_id)
            ->get()
            ->keyBy('account_id');

        $this->assertSame('liability', $supplierTransaction->transaction_type);
        $this->assertSame($inventoryAccountId, (int) $supplierTransaction->counterpart_account_id);
        $this->assertSame((int) $supplier->account_id, (int) $movement->counter_account_id);
        $this->assertSame((int) $supplier->id, (int) $movement->supplier_id);
        $this->assertSame('credit', $movement->payment_method);
        $this->assertSame('55.00', number_format((float) $lines[$inventoryAccountId]->debit, 2, '.', ''));
        $this->assertSame('55.00', number_format((float) $lines[$supplier->account_id]->credit, 2, '.', ''));
        $this->assertSame(1, DB::table('supplier_transactions')->count());

        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Inventory statement admin',
            'username' => 'inventory-statement-admin',
            'email' => 'inventory-statement-admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $this->tenantId,
        ]);
        $this->grantAllSystemPermissions($admin);
        $this->actingAs($admin, 'admin')
            ->withSession(['locale' => 'ar'])
            ->get(route('accounting.suppliers.statement', $supplier))
            ->assertOk();
        TenantContext::initialize($this->tenantId);

        DB::table('suppliers')->where('id', $supplier->id)->update(['status' => false]);
        $inactiveSupplierData = [
            'payment_method' => 'credit',
            'supplier_id' => $supplier->id,
            'inventory_item_id' => $itemId,
            'quantity' => '1',
            'unit_cost' => '20.00',
            'transaction_date' => '2026-12-01',
            'region' => 'Operations',
            'reference_number' => 'STOCK-INACTIVE',
            'notes' => null,
            'request_key' => (string) Str::uuid(),
        ];
        try {
            $inventory->purchase($inactiveSupplierData);
            $this->fail('Credit inventory purchases must reject inactive suppliers.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('supplier_id', $exception->errors());
        }

        $this->assertSame(1, DB::table('supplier_transactions')->count());
        $this->assertSame(1, DB::table('inventory_movements')->count());
    }

    public function test_supplier_reversal_posts_an_inverse_entry_without_changing_original_journal(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Reversal provider']);
        $expenseId = $this->createAccount('5102', 'Service expense', 'مصروفات');
        $original = $accounting->postTransaction($supplier, 'liability', $this->transactionData(
            $expenseId,
            '750.25',
            (string) Str::uuid(),
        ));
        $originalLines = DB::table('journal_lines')->where('entry_id', $original->journal_entry_id)->orderBy('id')->get()->toArray();
        $reversalData = [
            'transaction_date' => '2026-12-01',
            'notes' => 'Service cancelled',
            'request_key' => (string) Str::uuid(),
        ];
        $reversal = $accounting->reverse($supplier, $original->id, $reversalData);
        $replayedReversal = $accounting->reverse($supplier, $original->id, $reversalData);

        $this->assertSame(0, $accounting->postedPayableCents((int) $supplier->account_id));
        $this->assertSame($reversal->id, $replayedReversal->id);
        $this->assertTrue($replayedReversal->replayed);
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $original->journal_entry_id)->value('status'));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $reversal->journal_entry_id)->value('status'));
        $reversalLines = DB::table('journal_lines')->where('entry_id', $reversal->journal_entry_id)->get();
        foreach ($originalLines as $line) {
            $this->assertTrue($reversalLines->contains(fn ($reverseLine): bool => (int) $reverseLine->account_id === (int) $line->account_id
                && (float) $reverseLine->debit === (float) $line->credit
                && (float) $reverseLine->credit === (float) $line->debit
            ));
        }
    }

    public function test_opening_balance_and_adjustments_are_journaled_and_change_the_payable_balance(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Adjustment provider']);
        $equityId = $this->createAccount('3101', 'Opening equity', 'حقوق ملكية');
        $expenseId = $this->createAccount('5105', 'Service expense', 'مصروفات');

        $accounting->postTransaction($supplier, 'opening', $this->transactionData(
            $equityId,
            '1000.00',
            (string) Str::uuid(),
        ));
        $decrease = $this->transactionData($expenseId, '100.00', (string) Str::uuid());
        $decrease['direction'] = 'decrease';
        $accounting->postTransaction($supplier, 'adjustment', $decrease);
        $increase = $this->transactionData($expenseId, '50.00', (string) Str::uuid());
        $increase['direction'] = 'increase';
        $accounting->postTransaction($supplier, 'adjustment', $increase);

        $this->assertSame(95000, $accounting->postedPayableCents((int) $supplier->account_id));
    }

    public function test_cross_tenant_and_non_egp_are_rejected_while_payment_overpayable_creates_supplier_advance(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Tenant boundary provider']);
        $expenseId = $this->createAccount('5103', 'Service expense', 'مصروفات');
        $cashId = $this->createAccount('1102', 'Cash', 'أصول', true);
        $accounting->postTransaction($supplier, 'liability', $this->transactionData(
            $expenseId,
            '100.00',
            (string) Str::uuid(),
        ));

        $otherTenant = DB::table('tenants')->insertGetId(['name' => 'Other tenant']);
        $foreignAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $otherTenant,
            'acc_no' => '5103',
            'name' => 'Foreign expense',
            'type' => 'مصروفات',
            'opening_balance' => 0,
            'budget' => 0,
            'is_active' => true,
            'is_cashbox' => false,
            'is_supplier_account' => false,
            'is_supplier_payables_parent' => false,
            'is_supplier_payables_parent_generated' => false,
        ]);

        try {
            $accounting->postTransaction($supplier, 'liability', $this->transactionData(
                $foreignAccountId,
                '10.00',
                (string) Str::uuid(),
            ));
            $this->fail('A foreign-tenant account was accepted.');
        } catch (ValidationException) {
            $this->assertSame(10000, $accounting->postedPayableCents((int) $supplier->account_id));
        }

        $nonEgp = $this->transactionData($expenseId, '10.00', (string) Str::uuid());
        $nonEgp['currency_code'] = 'USD';
        try {
            $accounting->postTransaction($supplier, 'liability', $nonEgp);
            $this->fail('A non-EGP transaction was accepted.');
        } catch (ValidationException) {
            $this->assertSame(10000, $accounting->postedPayableCents((int) $supplier->account_id));
        }

        $payment = $accounting->postTransaction($supplier, 'payment', $this->transactionData(
            $cashId,
            '100.01',
            (string) Str::uuid(),
        ));
        $this->assertSame(-1, $accounting->postedPayableCents((int) $supplier->account_id));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $payment->journal_entry_id)->value('status'));
        $lines = DB::table('journal_lines')->where('entry_id', $payment->journal_entry_id)->get();
        $this->assertCount(2, $lines);
        $this->assertSame(100.01, (float) $lines->sum('debit'));
        $this->assertSame(100.01, (float) $lines->sum('credit'));
        $this->assertSame(100.01, (float) $lines->firstWhere('account_id', $supplier->account_id)->debit);
        $this->assertSame(0.0, (float) $lines->firstWhere('account_id', $supplier->account_id)->credit);
        $this->assertSame(0.0, (float) $lines->firstWhere('account_id', $cashId)->debit);
        $this->assertSame(100.01, (float) $lines->firstWhere('account_id', $cashId)->credit);
    }

    public function test_store_transaction_allows_only_fixed_payment_return_target_and_keeps_default_redirect(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Redirect provider']);
        $cashId = $this->createAccount('1108', 'Redirect cashbox', 'أصول', true);
        $controller = app(SupplierAccountingController::class);

        $inlineData = $this->transactionData($cashId, '5.00', (string) Str::uuid());
        $inlineData['return_to'] = 'booking_statement';
        $inlineResponse = $controller->storeTransaction(
            Request::create('/transactions/payment', 'POST', $inlineData),
            $supplier,
            'payment',
        );
        $this->assertSame(
            route('accounting.suppliers.booking-statements', ['supplier_id' => $supplier->id]),
            $inlineResponse->getTargetUrl(),
        );

        $defaultResponse = $controller->storeTransaction(
            Request::create('/transactions/payment', 'POST', $this->transactionData(
                $cashId,
                '2.00',
                (string) Str::uuid(),
            )),
            $supplier,
            'payment',
        );
        $this->assertSame(
            route('accounting.suppliers.statement', [$supplier, 'from' => '2026-12-01']),
            $defaultResponse->getTargetUrl(),
        );

        $invalidTarget = $this->transactionData($cashId, '1.00', (string) Str::uuid());
        $invalidTarget['return_to'] = 'https://example.invalid';
        try {
            $controller->storeTransaction(
                Request::create('/transactions/payment', 'POST', $invalidTarget),
                $supplier,
                'payment',
            );
            $this->fail('An arbitrary payment return URL was accepted.');
        } catch (ValidationException) {
            $this->assertSame(2, DB::table('supplier_transactions')->where('supplier_id', $supplier->id)->count());
        }
    }

    public function test_exact_existing_parent_is_required_and_invalid_link_is_never_repaired(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Exact parent provider']);
        $linkedAccountId = (int) $supplier->account_id;
        $parentId = (int) DB::table('accounts')->where('acc_no', '2101')->value('id');

        DB::table('accounts')->where('id', $parentId)->update(['name' => 'Substitute payable parent']);
        try {
            $accounting->ensureAccountForSupplier($supplier);
            $this->fail('A substitute 2101 parent was accepted.');
        } catch (ValidationException) {
            $this->assertSame('Substitute payable parent', DB::table('accounts')->where('id', $parentId)->value('name'));
        }

        DB::table('accounts')->where('id', $parentId)->update(['name' => 'الموردون (الدائنون)']);
        $otherParent = $this->createAccount('2102', 'Other liability', 'خصوم');
        $invalidChild = $this->createAccount('210201', 'Invalid supplier account', 'خصوم');
        DB::table('accounts')->where('id', $invalidChild)->update([
            'parent_account_id' => $otherParent,
            'is_supplier_account' => true,
        ]);
        DB::table('suppliers')->where('id', $supplier->id)->update(['account_id' => $invalidChild]);

        try {
            $accounting->ensureAccountForSupplier($supplier->fresh());
            $this->fail('A supplier account under a different parent was accepted.');
        } catch (ValidationException) {
            $this->assertSame($invalidChild, (int) DB::table('suppliers')->where('id', $supplier->id)->value('account_id'));
            $this->assertSame($otherParent, (int) DB::table('accounts')->where('id', $invalidChild)->value('parent_account_id'));
            $this->assertSame(1, DB::table('accounts')->where('id', $linkedAccountId)->count());
        }
    }

    public function test_inactive_counterparts_are_rejected_for_all_manual_transaction_types(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Inactive account provider']);
        $expenseId = $this->createAccount('5106', 'Inactive expense', 'مصروفات');
        $equityId = $this->createAccount('3102', 'Inactive equity', 'حقوق ملكية');
        $cashId = $this->createAccount('1103', 'Inactive cashbox', 'أصول', true);
        DB::table('accounts')->whereIn('id', [$expenseId, $equityId, $cashId])->update(['is_active' => false]);

        foreach ([
            ['liability', $expenseId, null],
            ['opening', $equityId, null],
            ['adjustment', $expenseId, 'increase'],
            ['adjustment', $expenseId, 'decrease'],
            ['payment', $cashId, null],
        ] as [$type, $counterpartId, $direction]) {
            $data = $this->transactionData($counterpartId, '1.00', (string) Str::uuid());
            if ($direction !== null) {
                $data['direction'] = $direction;
            }

            try {
                $accounting->postTransaction($supplier, $type, $data);
                $this->fail("An inactive counterpart was accepted for {$type}.");
            } catch (ValidationException) {
                $this->assertSame(0, DB::table('supplier_transactions')->count());
                $this->assertSame(0, DB::table('journal_entries')->count());
            }
        }
    }

    public function test_backup_validation_accepts_exact_2101_without_marker_and_rejects_inactive_counterpart(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Backup provider']);
        $expenseId = $this->createAccount('5199', 'Backup expense', 'مصروفات');
        $accounting->postTransaction($supplier, 'liability', $this->transactionData(
            $expenseId,
            '125.00',
            (string) Str::uuid(),
        ));

        $tables = $this->supplierBackupTables();
        $controller = new AccountingController;
        $validator = \Closure::bind(
            fn (array $backupTables, string $format): mixed => $this->assertSupplierBackupCompatible($backupTables, $format),
            $controller,
            AccountingController::class,
        );
        $validator($tables, 'smartaccounting-mysql-v1');

        $inactiveCounterpartSnapshot = $tables;
        foreach ($inactiveCounterpartSnapshot['accounts'] as &$account) {
            if ((int) $account['id'] === $expenseId) {
                $account['is_active'] = false;
            }
        }
        unset($account);

        try {
            $validator($inactiveCounterpartSnapshot, 'smartaccounting-mysql-v1');
            $this->fail('Backup restore must reject an inactive liability counterpart.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }

        $this->assertSame(1, DB::table('supplier_transactions')->count());
        $this->assertTrue((bool) DB::table('accounts')->where('id', $expenseId)->value('is_active'));
    }

    public function test_backup_validation_rejects_changed_supplier_journal_lines(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Tamper-check provider']);
        $expenseId = $this->createAccount('5198', 'Tamper-check expense', 'مصروفات');
        $transaction = $accounting->postTransaction($supplier, 'liability', $this->transactionData(
            $expenseId,
            '50.00',
            (string) Str::uuid(),
        ));
        $tables = $this->supplierBackupTables();
        foreach ($tables['journal_lines'] as &$line) {
            if ((int) $line['entry_id'] === (int) $transaction->journal_entry_id) {
                $line['debit'] = (float) $line['debit'] + 1;
            }
        }
        unset($line);

        $validator = \Closure::bind(
            fn (array $backupTables, string $format): mixed => $this->assertSupplierBackupCompatible($backupTables, $format),
            new AccountingController,
            AccountingController::class,
        );
        try {
            $validator($tables, 'smartaccounting-mysql-v1');
            $this->fail('Backup restore must reject changed posted supplier journal lines.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }

        $this->assertSame(50.0, (float) DB::table('journal_lines')
            ->where('entry_id', $transaction->journal_entry_id)
            ->sum('debit'));
    }

    public function test_backup_validation_rejects_changes_to_historical_supplier_metadata(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Metadata provider']);
        $expenseId = $this->createAccount('5197', 'Metadata expense', 'مصروفات');
        $transaction = $accounting->postTransaction($supplier, 'liability', $this->transactionData(
            $expenseId,
            '75.00',
            (string) Str::uuid(),
        ));
        $tables = $this->supplierBackupTables();
        $validator = \Closure::bind(
            fn (array $backupTables, string $format): mixed => $this->assertSupplierBackupCompatible($backupTables, $format),
            new AccountingController,
            AccountingController::class,
        );

        $changedTransactionMetadata = $tables;
        foreach ($changedTransactionMetadata['supplier_transactions'] as &$row) {
            if ((int) $row['id'] === (int) $transaction->id) {
                $row['created_at'] = '2000-01-01 00:00:00';
            }
        }
        unset($row);
        try {
            $validator($changedTransactionMetadata, 'smartaccounting-mysql-v1');
            $this->fail('Restore must not change immutable supplier transaction metadata.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }

        $changedJournalMetadata = $tables;
        foreach ($changedJournalMetadata['journal_entries'] as &$entry) {
            if ((int) $entry['id'] === (int) $transaction->journal_entry_id) {
                $entry['created_by'] = 999;
            }
        }
        unset($entry);
        try {
            $validator($changedJournalMetadata, 'smartaccounting-mysql-v1');
            $this->fail('Restore must not change immutable supplier journal metadata.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }

        $this->assertSame('posted', DB::table('journal_entries')
            ->where('id', $transaction->journal_entry_id)
            ->value('status'));
    }

    public function test_operation_liability_posts_balanced_snapshot_from_locked_supplier(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Operation snapshot supplier']);
        $expenseId = $this->createAccount('5107', 'Operation costs', 'مصروفات');
        $operationEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $this->tenantId,
            'movement_no' => 'OP-POSTED-1',
            'entry_date' => '2026-12-01',
            'description' => 'Operation posting',
            'region' => 'Operations',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $snapshot = [
            'expense_account_id' => $expenseId,
            'transaction_date' => '2026-12-01',
            'region' => 'Operations',
            'amount' => '150.00',
            'operation_id' => 44,
            'operation_journal_entry_id' => $operationEntryId,
            'operation_reference' => 'OP-44',
            'source_assignment_id' => 89,
            'resource_type' => 'boat',
            'resource_id' => 12,
            'resource_name_snapshot' => 'External boat snapshot',
            'resource_code_snapshot' => 'BOAT-12',
            'resource_ownership_snapshot' => 'external',
            'cost_mode' => 'per_participant',
            'participant_count' => 3,
            'unit_cost' => '50.00',
        ];

        $result = DB::transaction(fn () => $accounting->postOperationLiability($supplier, $snapshot));

        $this->assertSame($result->id, $result->supplier_transaction_id);
        $this->assertSame(2, DB::table('journal_lines')->where('entry_id', $result->journal_entry_id)->count());
        $this->assertSame(150.0, (float) DB::table('journal_lines')->where('entry_id', $result->journal_entry_id)->sum('debit'));
        $this->assertSame(150.0, (float) DB::table('journal_lines')->where('entry_id', $result->journal_entry_id)->sum('credit'));
        $this->assertDatabaseHas('supplier_transactions', [
            'id' => $result->id,
            'supplier_id' => $supplier->id,
            'counterpart_account_id' => $expenseId,
            'source_operation_id' => 44,
            'source_assignment_id' => 89,
            'operation_journal_entry_id' => $operationEntryId,
            'supplier_name_snapshot' => 'Operation snapshot supplier',
            'total_cost' => '150.00',
            'unit_cost' => '50.00',
        ]);
        $this->assertDatabaseHas('audit_log', [
            'tenant_id' => $this->tenantId,
            'action' => 'ترحيل تكلفة تشغيل للمورد',
        ]);

        try {
            DB::transaction(fn () => $accounting->postOperationLiability($supplier, $snapshot));
            $this->fail('A repeated source assignment was accepted.');
        } catch (ValidationException) {
            $this->assertSame(1, DB::table('supplier_transactions')->where('source_assignment_id', 89)->count());
        }
    }

    public function test_operation_expense_helper_requires_active_tenant_owned_expense_account(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $expenseId = $this->createAccount('5108', 'Eligible operation expense', 'مصروفات');
        $this->assertSame(
            $expenseId,
            (int) $accounting->assertEligibleOperationExpenseAccount($expenseId)->id,
        );

        $inactiveId = $this->createAccount('5109', 'Inactive operation expense', 'مصروفات');
        DB::table('accounts')->where('id', $inactiveId)->update(['is_active' => false]);
        $otherTenant = DB::table('tenants')->insertGetId([
            'name' => 'Expense tenant boundary',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreignExpenseId = DB::table('accounts')->insertGetId([
            'tenant_id' => $otherTenant,
            'acc_no' => '5108',
            'name' => 'Foreign expense',
            'type' => 'مصروفات',
            'opening_balance' => 0,
            'budget' => 0,
            'is_supplier_payables_parent' => false,
            'is_supplier_payables_parent_generated' => false,
            'is_supplier_account' => false,
            'is_cashbox' => false,
            'is_active' => true,
        ]);

        foreach ([$inactiveId, $foreignExpenseId] as $invalidId) {
            try {
                $accounting->assertEligibleOperationExpenseAccount($invalidId);
                $this->fail('An ineligible operation expense account was accepted.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }

        TenantContext::clear();
        try {
            $accounting->assertEligibleOperationExpenseAccount($expenseId);
            $this->fail('An uninitialized tenant context was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        } finally {
            TenantContext::initialize($this->tenantId);
        }
    }

    public function test_linking_command_previews_then_applies_and_skips_already_linked_suppliers(): void
    {
        DB::table('suppliers')->insert([
            'tenant_id' => $this->tenantId,
            'account_id' => null,
            'name' => 'Backfill candidate',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $parentId = (int) DB::table('accounts')->where('acc_no', '2101')->value('id');

        $this->artisan('suppliers:link-accounts', ['--tenant' => $this->tenantId])
            ->expectsOutputToContain('pending 1')
            ->assertExitCode(0);
        $this->assertSame($parentId, (int) DB::table('accounts')->where('acc_no', '2101')->value('id'));
        $this->assertSame(1, DB::table('suppliers')->whereNull('account_id')->count());

        $this->artisan('suppliers:link-accounts', ['--tenant' => $this->tenantId, '--apply' => true])
            ->expectsOutputToContain('linked 1')
            ->assertExitCode(0);
        $this->artisan('suppliers:link-accounts', ['--tenant' => $this->tenantId, '--apply' => true])
            ->expectsOutputToContain('skipped 1')
            ->assertExitCode(0);
        $this->assertSame($parentId, (int) DB::table('accounts')->where('acc_no', '2101')->value('id'));
        $this->assertSame(0, DB::table('suppliers')->whereNull('account_id')->count());
    }

    public function test_supplier_statement_filters_and_excel_export_reuse_the_posted_ledger(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Statement provider']);
        $expenseId = $this->createAccount('5104', 'Boat expense', 'مصروفات');
        $openingPeriod = $this->transactionData(
            $expenseId,
            '5000.00',
            (string) Str::uuid(),
        );
        $openingPeriod['transaction_date'] = '2026-11-30';
        $accounting->postTransaction($supplier, 'liability', $openingPeriod);
        $periodMovement = $this->transactionData($expenseId, '200.00', (string) Str::uuid());
        $periodTransaction = $accounting->postTransaction($supplier, 'liability', $periodMovement);
        DB::table('trips')->insert([
            'id' => 21,
            'tenant_id' => $this->tenantId,
            'name' => 'رحلة دهب',
        ]);
        DB::table('operations')->insert([
            'id' => 31,
            'tenant_id' => $this->tenantId,
            'id_trip' => 21,
            'booking_id' => 'BOOKING-31',
            'trip_date' => '2026-12-01',
        ]);
        DB::table('supplier_transactions')->where('id', $periodTransaction->id)->update([
            'source_operation_id' => 31,
            'source_assignment_id' => 41,
            'operation_reference' => 'OPS-31',
            'resource_type' => 'boat',
        ]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Supplier admin',
            'username' => 'supplier-accounting-admin',
            'email' => 'supplier-accounting-admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $this->tenantId,
        ]);
        $this->grantAllSystemPermissions($admin);

        $this->actingAs($admin, 'admin')
            ->withSession(['locale' => 'ar'])
            ->get(route('accounting.suppliers.transactions.create', [$supplier, 'liability']))
            ->assertOk()
            ->assertSee('إثبات مبلغ مستحق')
            ->assertSee('EGP');

        $this->actingAs($admin, 'admin')
            ->withSession(['locale' => 'ar'])
            ->get(route('accounting.suppliers.transactions.create', [$supplier, 'adjustment']))
            ->assertOk()
            ->assertSee('supplier-direction')
            ->assertSee('إيرادات');

        $this->actingAs($admin, 'admin')
            ->withSession(['locale' => 'ar'])
            ->get(route('accounting.suppliers.statement', [$supplier, 'from' => '2026-12-01', 'to' => '2026-12-01']))
            ->assertOk()
            ->assertSee('كشف حساب المورد')
            ->assertSee('5,000.00')
            ->assertSee('5,200.00')
            ->assertSee('BOOKING-31')
            ->assertSee('رحلة دهب')
            ->assertSee('إثبات مستحق للمورد: Statement provider — Supplier test transaction (مركب)');

        $supplierAccountId = (int) $supplier->account_id;
        $this->postJson('/api/journal', [
            'movement_no' => 'GENERIC-SUPPLIER-1',
            'entry_date' => '2026-12-01',
            'region' => 'Operations',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'lines' => [
                ['account_id' => $expenseId, 'debit' => 100, 'credit' => 0],
                ['account_id' => $supplierAccountId, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertUnprocessable();
        $this->postJson('/api/journal/'.$periodTransaction->journal_entry_id.'/unpost')
            ->assertUnprocessable();
        $this->assertDatabaseHas('journal_entries', [
            'id' => $periodTransaction->journal_entry_id,
            'status' => 'posted',
        ]);

        $this->get(route('accounting.suppliers.statement.export', [$supplier, 'from' => '2026-12-01', 'to' => '2026-12-01']))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Other statement tenant',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createTenantPayablesParent($otherTenantId);
        TenantContext::initialize($otherTenantId);
        $foreignSupplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Foreign statement provider']);
        TenantContext::initialize($this->tenantId);
        $this->get(route('accounting.suppliers.statement', $foreignSupplier))
            ->assertNotFound();
    }

    public function test_admin_with_settings_update_permission_can_save_general_settings(): void
    {
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Settings admin',
            'username' => 'supplier-settings-admin',
            'email' => 'supplier-settings-admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $this->tenantId,
        ]);
        $admin->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('settings', 'update'),
            'web',
        ));

        $this->actingAs($admin, 'admin')
            ->postJson('/api/settings', [
                'company_name' => 'Supplier accounting test',
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('settings', [
            'tenant_id' => $this->tenantId,
            'key' => 'company_name',
            'value' => 'Supplier accounting test',
        ]);
    }

    public function test_supplier_balance_dashboard_uses_posted_period_totals_and_explicit_accountant_permissions(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $supplier = $accounting->createSupplier(['name' => 'Dashboard provider']);
        $expenseId = $this->createAccount('5110', 'Dashboard expense', 'مصروفات');
        $cashId = $this->createAccount('1110', 'Dashboard cashbox', 'أصول', true);
        $liability = $this->transactionData($expenseId, '500.00', (string) Str::uuid());
        $liability['transaction_date'] = '2026-11-30';
        $accounting->postTransaction($supplier, 'liability', $liability);
        $payment = $this->transactionData($cashId, '200.00', (string) Str::uuid());
        $payment['transaction_date'] = '2026-12-03';
        $accounting->postTransaction($supplier, 'payment', $payment);

        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Foreign dashboard tenant',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createTenantPayablesParent($otherTenantId);
        TenantContext::initialize($otherTenantId);
        $foreignSupplier = $accounting->createSupplier(['name' => 'Foreign dashboard supplier']);
        TenantContext::initialize($this->tenantId);

        $accountant = User::withoutGlobalScopes()->create([
            'name' => 'Supplier report accountant',
            'username' => 'supplier-report-accountant',
            'email' => 'supplier-report-accountant@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'accountant',
            'status' => true,
            'tenant_id' => $this->tenantId,
            'system_permissions_managed' => false,
        ]);
        $this->actingAs($accountant, 'admin')
            ->withSession(['locale' => 'ar'])
            ->get(route('accounting.suppliers.balances', [
                'search' => 'Dashboard',
                'from' => '2026-12-01',
                'to' => '2026-12-31',
            ]))
            ->assertForbidden();

        $accountant->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('supplier_balances', 'view'),
            'web',
        ));
        $this->actingAs($accountant->refresh(), 'admin')
            ->withSession(['locale' => 'ar'])
            ->get(route('accounting.suppliers.balances', [
                'search' => 'Dashboard',
                'from' => '2026-12-01',
                'to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool => $summary['supplier_count'] === 1
                && $summary['total_liabilities'] === 0.0
                && $summary['total_payments'] === 200.0
                && $summary['total_payable'] === 300.0
            )
            ->assertSee('Dashboard provider')
            ->assertSee('500.00')
            ->assertSee('200.00')
            ->assertSee('300.00')
            ->assertSee('2026-12-03')
            ->assertDontSee('Foreign dashboard supplier');

        $this->actingAs($accountant->refresh(), 'admin')
            ->get(route('accounting.suppliers.statement', $supplier))
            ->assertForbidden();
        $accountant->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('supplier_statements', 'view'),
            'web',
        ));
        $accountant->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('supplier_reports', 'export'),
            'web',
        ));

        $this->actingAs($accountant->refresh(), 'admin')
            ->get(route('accounting.suppliers.statement', [
                'supplier' => $supplier->id,
                'from' => '2026-12-01',
                'to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertSee('كشف حساب المورد');

        $this->actingAs($accountant->refresh(), 'admin')
            ->get(route('accounting.suppliers.balances.export', [
                'from' => '2026-12-01',
                'to' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->actingAs($accountant->refresh(), 'admin')
            ->get(route('accounting.suppliers.statement', $foreignSupplier))
            ->assertNotFound();
    }

    public function test_supplier_balances_dashboard_explains_an_invalid_payables_parent(): void
    {
        DB::table('accounts')->where('acc_no', '2101')->update(['is_active' => false]);

        $view = app(SupplierBalanceController::class)->index(
            Request::create('/operation-resources/suppliers/balances', 'GET'),
            app(SupplierAccountingService::class),
        );

        $this->assertStringContainsString('2101', $view->getData()['readinessMessage']);
        $this->assertSame([], $view->getData()['rows']->all());
    }

    private function createAccount(string $number, string $name, string $type, bool $cashbox = false): int
    {
        return (int) DB::table('accounts')->insertGetId([
            'tenant_id' => $this->tenantId,
            'acc_no' => $number,
            'name' => $name,
            'type' => $type,
            'opening_balance' => 0,
            'budget' => 0,
            'is_supplier_payables_parent' => false,
            'is_supplier_payables_parent_generated' => false,
            'is_supplier_account' => false,
            'is_cashbox' => $cashbox,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTenantPayablesParent(int $tenantId): int
    {
        return (int) DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '2101',
            'name' => 'الموردون (الدائنون)',
            'type' => 'خصوم',
            'opening_balance' => 0,
            'budget' => 0,
            'parent_account_id' => null,
            'is_supplier_payables_parent' => false,
            'is_supplier_payables_parent_generated' => false,
            'is_supplier_account' => false,
            'is_cashbox' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function transactionData(int $counterpartId, string $amount, string $requestKey, ?string $reference = null): array
    {
        return [
            'counterpart_account_id' => $counterpartId,
            'amount' => $amount,
            'currency_code' => 'EGP',
            'transaction_date' => '2026-12-01',
            'region' => 'Operations',
            'reference_number' => $reference,
            'notes' => 'Supplier test transaction',
            'request_key' => $requestKey,
        ];
    }

    private function supplierBackupTables(): array
    {
        $tables = [];
        foreach ([
            'accounts',
            'suppliers',
            'supplier_transactions',
            'journal_entries',
            'journal_lines',
            'regions',
        ] as $table) {
            $tables[$table] = DB::table($table)
                ->where('tenant_id', $this->tenantId)
                ->get()
                ->map(fn ($row): array => (array) $row)
                ->all();
        }

        return $tables;
    }
}
