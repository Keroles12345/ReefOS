<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SystemPermissions;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CashPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystemPermissionTables();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('symbol')->nullable();
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('tenant_currency_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 15, 6);
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type')->default('أصول');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no')->nullable()->unique();
            $table->date('entry_date')->nullable();
            $table->text('description')->nullable();
            $table->string('region')->nullable();
            $table->string('status')->nullable();
            $table->string('entry_type')->nullable();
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
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('currency_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('key');
            $table->text('value')->nullable();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('user')->nullable();
            $table->string('action');
            $table->text('details');
            $table->timestamp('at');
        });
    }

    protected function tearDown(): void
    {
        TenantContext::clear();

        foreach ([
            'regions',
            'settings',
            'journal_lines',
            'journal_entries',
            'accounts',
            'audit_log',
            'tenant_currency_rates',
            'currencies',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_cash_page_sums_cashbox_accounts_and_uses_tenant_exchange_rates(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Cash tenant', 'status' => true]);
        $admin = $this->createAdmin($tenantId, true);

        $egpId = DB::table('currencies')->insertGetId([
            'name' => 'جنيه مصري',
            'code' => 'EGP',
            'symbol' => 'ج.م',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        $usdId = DB::table('currencies')->insertGetId([
            'name' => 'دولار أمريكي',
            'code' => 'USD',
            'symbol' => '$',
            'exchange_rate' => 50,
            'is_active' => true,
        ]);
        $eurId = DB::table('currencies')->insertGetId([
            'name' => 'يورو',
            'code' => 'EUR',
            'symbol' => '€',
            'exchange_rate' => 55,
            'is_active' => true,
        ]);
        DB::table('tenant_currency_rates')->insert([
            ['tenant_id' => $tenantId, 'currency_id' => $usdId, 'exchange_rate' => 52],
            ['tenant_id' => $tenantId, 'currency_id' => $eurId, 'exchange_rate' => 60],
        ]);

        $egpAccountId = $this->createCashAccount($tenantId, '1101', 'جنيه مصري', 499975, $egpId);
        $usdAccountId = $this->createCashAccount($tenantId, '1102', 'دولار', 1900, $usdId);
        $eurAccountId = $this->createCashAccount($tenantId, '1103', 'يورو', 6600, $eurId);
        $this->createCashAccount($tenantId, '1104', 'صندوق غير نشط', 999, $egpId, false, false);
        $nonCashAccountId = $this->createCashAccount($tenantId, '1105', 'حساب غير نقدي', 999, $egpId, false, true);
        $legacyEgpAccountId = $this->createCashAccount($tenantId, '1106', 'حساب حركة قديمة', 0, null);

        $postedEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'status' => 'posted',
        ]);
        DB::table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'entry_id' => $postedEntryId,
                'account_id' => $usdAccountId,
                'debit' => 7800,
                'credit' => 0,
                'currency_id' => $usdId,
                'currency_amount' => 150,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $postedEntryId,
                'account_id' => $usdAccountId,
                'debit' => 0,
                'credit' => 2600,
                'currency_id' => $usdId,
                'currency_amount' => 50,
            ],
        ]);
        $draftEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'status' => 'draft',
        ]);
        DB::table('journal_lines')->insert([
            'tenant_id' => $tenantId,
            'entry_id' => $draftEntryId,
            'account_id' => $egpAccountId,
            'debit' => 1000,
            'credit' => 0,
        ]);
        $legacyEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'status' => 'posted',
        ]);
        DB::table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'entry_id' => $legacyEntryId,
                'account_id' => $legacyEgpAccountId,
                'debit' => 25,
                'credit' => 0,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $legacyEntryId,
                'account_id' => $nonCashAccountId,
                'debit' => 0,
                'credit' => 25,
            ],
        ]);

        $otherTenantId = DB::table('tenants')->insertGetId(['name' => 'Other tenant', 'status' => true]);
        $otherAccountId = $this->createCashAccount($otherTenantId, '1101', 'حساب شركة أخرى', 500000, $egpId);
        $otherEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $otherTenantId,
            'status' => 'posted',
        ]);
        DB::table('journal_lines')->insert([
            'tenant_id' => $otherTenantId,
            'entry_id' => $otherEntryId,
            'account_id' => $otherAccountId,
            'debit' => 100000,
            'credit' => 0,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.cash'))
            ->assertOk()
            ->assertViewIs('admin.pages.cash')
            ->assertViewHas('cashTotalEgp', 1000000.0)
            ->assertViewHas('cashBalances', function ($balances): bool {
                $legacyAccount = $balances->firstWhere('currency_code', 'EGP')['accounts']
                    ->firstWhere('name', 'حساب حركة قديمة');

                return $legacyAccount?->current_balance === 25.0
                    && $balances->map(fn (array $row): array => [
                    $row['currency_code'],
                    $row['amount'],
                    $row['exchange_rate'],
                    $row['egp_amount'],
                ])->all() === [
                    ['EGP', 500000.0, 1.0, 500000.0],
                    ['EUR', 6600.0, 60.0, 396000.0],
                    ['USD', 2000.0, 52.0, 104000.0],
                ];
            })
            ->assertViewHas('cashTransferAccounts', function ($accounts) use ($egpAccountId, $eurAccountId, $usdAccountId): bool {
                $egp = $accounts->firstWhere('id', $egpAccountId);
                $eur = $accounts->firstWhere('id', $eurAccountId);
                $usd = $accounts->firstWhere('id', $usdAccountId);

                return $egp['currency_code'] === 'EGP'
                    && $egp['currency_name'] === 'جنيه مصري'
                    && $eur['currency_code'] === 'EUR'
                    && $eur['currency_name'] === 'يورو'
                    && $usd['currency_code'] === 'USD'
                    && $usd['currency_name'] === 'دولار أمريكي';
            })
            ->assertSee('1,000,000.00 EGP')
            ->assertDontSee('<div class="alert warn" role="alert">', false)
            ->assertSee('Egyptian Pound (EGP)')
            ->assertSee('Euro (EUR)')
            ->assertSee('US Dollar (USD)');
    }

    public function test_cash_page_labels_follow_the_selected_dashboard_locale(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Cash tenant', 'status' => true]);
        $admin = $this->createAdmin($tenantId, true);
        $admin->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('payment_methods', 'view'),
            'web',
        ));
        DB::table('currencies')->insert([
            'name' => 'جنيه مصري',
            'code' => 'EGP',
            'symbol' => 'ج.م',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->withSession(['locale' => 'en'])
            ->actingAs($admin, 'admin')
            ->get(route('accounting.cash'))
            ->assertOk()
            ->assertSee('Cash')
            ->assertSee('Total cash and bank balance in EGP')
            ->assertSee('Balance in currency')
            ->assertSee('No active cash or bank accounts are configured.')
            ->assertSee(route('accounting.cash'))
            ->assertDontSee('تقرير التحصيلات')
            ->assertDontSee('النقدية');

        $this->withSession(['locale' => 'ar'])
            ->actingAs($admin, 'admin')
            ->get(route('accounting.cash'))
            ->assertOk()
            ->assertSee('النقدية')
            ->assertSee('إجمالي الصندوق بالجنيه المصري')
            ->assertSee('لا توجد حسابات نشطة معتمدة كصندوق أو بنك.');
    }

    public function test_cash_page_requires_accounts_view_permission(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Cash tenant', 'status' => true]);
        $admin = $this->createAdmin($tenantId, false);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.cash'))
            ->assertForbidden();
    }

    public function test_financial_accounts_alias_redirects_to_the_protected_accounts_page(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Financial accounts alias', 'status' => true]);
        $permittedAdmin = $this->createAdmin($tenantId, true);
        $unpermittedAdmin = $this->createAdmin($tenantId, false);

        $this->actingAs($permittedAdmin, 'admin')
            ->get('/financial-accounts')
            ->assertRedirect(route('accounts'));

        $this->actingAs($unpermittedAdmin, 'admin')
            ->get('/financial-accounts')
            ->assertForbidden();
    }

    public function test_cash_page_returns_service_unavailable_before_querying_missing_currency_columns(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Cash tenant', 'status' => true]);
        $admin = $this->createAdmin($tenantId, true);
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('currency_id');
        });

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.cash'))
            ->assertStatus(503)
            ->assertDontSee('no such column');
    }

    public function test_cash_page_summarizes_mismatched_or_partial_currency_metadata(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Cash tenant', 'status' => true]);
        $admin = $this->createAdmin($tenantId, true);
        $egpId = DB::table('currencies')->insertGetId([
            'name' => 'جنيه مصري',
            'code' => 'EGP',
            'symbol' => 'ج.م',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        $usdId = DB::table('currencies')->insertGetId([
            'name' => 'دولار أمريكي',
            'code' => 'USD',
            'symbol' => '$',
            'exchange_rate' => 50,
            'is_active' => true,
        ]);
        $accountId = $this->createCashAccount($tenantId, '1101', 'صندوق دولار', 0, $usdId);
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'status' => 'posted',
        ]);

        DB::table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => 1000,
                'credit' => 0,
                'currency_id' => $usdId,
                'currency_amount' => 25,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => 500,
                'credit' => 0,
                'currency_id' => $egpId,
                'currency_amount' => 10,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => 600,
                'credit' => 0,
                'currency_id' => $usdId,
                'currency_amount' => null,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => 0,
                'credit' => 200,
                'currency_id' => null,
                'currency_amount' => 10,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => 800,
                'credit' => 0,
                'currency_id' => null,
                'currency_amount' => null,
            ],
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.cash'))
            ->assertOk()
            ->assertViewHas('cashBalances', function ($balances): bool {
                $usd = $balances->firstWhere('currency_code', 'USD');

                return $usd['amount'] === 25.0
                    && $usd['egp_amount'] === 1250.0;
            })
            ->assertViewHas('cashCurrencyExceptions', function ($exceptions): bool {
                return $exceptions->all() === [[
                    'account_name' => 'صندوق دولار',
                    'account_number' => '1101',
                    'count' => 4,
                    'egp_amount' => 1700.0,
                ]];
            })
            ->assertViewHas('cashTotalEgp', 2950.0)
            ->assertSee('2,950.00 EGP')
            ->assertSee('<div class="alert warn" role="alert">', false)
            ->assertSee('Account: صندوق دولار (number 1101)')
            ->assertSee('Movement count: 4')
            ->assertSee('EGP value: +1,700.00 EGP');
    }

    private function createAdmin(int $tenantId, bool $grantPermission): User
    {
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Cash admin',
            'username' => 'cash-admin-'.uniqid(),
            'email' => 'cash-admin-'.uniqid().'@example.test',
            'password' => Hash::make('TestPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenantId,
            'system_permissions_managed' => true,
        ]);

        if ($grantPermission) {
            $admin->givePermissionTo(Permission::findOrCreate(
                SystemPermissions::name('accounts', 'view'),
                'web',
            ));
        }

        return $admin;
    }

    private function createCashAccount(
        int $tenantId,
        string $number,
        string $name,
        float $openingBalance,
        ?int $currencyId,
        bool $cashbox = true,
        bool $active = true,
    ): int {
        return DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => $number,
            'name' => $name,
            'type' => 'أصول',
            'opening_balance' => $openingBalance,
            'currency_id' => $currencyId,
            'is_cashbox' => $cashbox,
            'is_active' => $active,
        ]);
    }
}
