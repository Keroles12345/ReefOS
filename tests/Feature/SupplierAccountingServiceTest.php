<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\User;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
        DB::table('currencies')->insert(['code' => 'EGP', 'is_active' => true]);
        DB::table('regions')->insert(['tenant_id' => $this->tenantId, 'name' => 'Operations', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach ([
            'audit_log',
            'supplier_transactions',
            'journal_lines',
            'journal_entries',
            'employee_custody_deposits',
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
            $this->assertTrue($reversalLines->contains(fn ($reverseLine): bool =>
                (int) $reverseLine->account_id === (int) $line->account_id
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

    public function test_cross_tenant_counterpart_non_egp_and_overpayment_are_rejected(): void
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

        try {
            $accounting->postTransaction($supplier, 'payment', $this->transactionData(
                $cashId,
                '100.01',
                (string) Str::uuid(),
            ));
            $this->fail('An overpayment was accepted.');
        } catch (ValidationException) {
            $this->assertSame(10000, $accounting->postedPayableCents((int) $supplier->account_id));
        }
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
            ->assertSee('5,200.00');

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
        TenantContext::initialize($otherTenantId);
        $foreignSupplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Foreign statement provider']);
        TenantContext::initialize($this->tenantId);
        $this->get(route('accounting.suppliers.statement', $foreignSupplier))
            ->assertNotFound();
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
}
