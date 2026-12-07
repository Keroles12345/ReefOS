<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingController;
use App\Models\User;
use App\Services\AccountChartService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccountsTreeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystemPermissionTables();

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->foreignId('tenant_id')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->timestamps();
        });
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
        });
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable();
            $table->string('acc_no');
            $table->string('name');
            $table->string('type')->nullable();
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->boolean('is_system')->default(false);
            $table->foreignId('parent_account_id')->nullable();
            $table->foreignId('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_supplier_payables_parent')->default(false);
            $table->boolean('is_supplier_account')->default(false);
            $table->timestamps();
        });
        Schema::create('account_templates', function (Blueprint $table) {
            $table->id();
            $table->string('acc_no')->unique();
            $table->string('name');
            $table->string('type')->default('');
            $table->foreignId('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->timestamps();
        });
        Schema::create('payment_method_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('payment_method', 40);
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('account_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'payment_method', 'currency_id']);
        });
        Schema::create('payment_account_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_advances_account_id');
            $table->unsignedBigInteger('sales_returns_account_id');
            $table->unsignedBigInteger('fx_gain_account_id');
            $table->unsignedBigInteger('fx_loss_account_id');
            $table->timestamps();
            $table->unique('tenant_id');
        });
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable();
            $table->string('status');
        });
        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable();
            $table->foreignId('entry_id');
            $table->foreignId('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
        });
        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->nullable();
            $table->string('user')->nullable();
            $table->string('action')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach (['audit_log', 'journal_lines', 'journal_entries', 'payment_account_settings', 'payment_method_accounts', 'account_templates', 'accounts', 'currencies', 'users', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_tree_includes_other_and_untyped_accounts(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Company',
            'status' => true,
        ]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Company Admin',
            'username' => 'company-admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenantId,
        ]);
        $this->grantAllSystemPermissions($admin);
        DB::table('accounts')->insert([
            ['tenant_id' => $tenantId, 'acc_no' => '6101', 'name' => 'Other type account', 'type' => 'أخرى', 'opening_balance' => 0, 'budget' => 0, 'is_system' => false],
            ['tenant_id' => $tenantId, 'acc_no' => '6201', 'name' => 'Untyped account', 'type' => '', 'opening_balance' => 0, 'budget' => 0, 'is_system' => false],
            ['tenant_id' => $tenantId + 1, 'acc_no' => '1101', 'name' => 'Other company account', 'type' => 'أصول', 'opening_balance' => 0, 'budget' => 0, 'is_system' => false],
        ]);

        $this->actingAs($admin, 'admin')
            ->getJson('/api/accounts/tree')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Other type account'])
            ->assertJsonFragment(['name' => 'Untyped account'])
            ->assertJsonMissing(['name' => 'Other company account']);
    }

    public function test_supplier_root_rolls_up_only_marked_direct_children_even_with_parent_marker(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Supplier account company',
            'status' => true,
        ]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Company Admin',
            'username' => 'supplier-parent-admin',
            'email' => 'supplier-parent-admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenantId,
        ]);
        $this->grantAllSystemPermissions($admin);

        $parentId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '2101',
            'name' => 'ذمم الموردين',
            'type' => 'خصوم',
            'parent_account_id' => null,
            'is_supplier_payables_parent' => true,
        ]);
        $supplierAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '210101',
            'name' => 'Supplier account',
            'type' => 'خصوم',
            'parent_account_id' => $parentId,
            'is_supplier_account' => true,
        ]);
        $otherChildId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '210102',
            'name' => 'Other child account',
            'type' => 'خصوم',
            'parent_account_id' => $parentId,
        ]);
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'status' => 'posted',
        ]);
        DB::table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $supplierAccountId,
                'debit' => 0,
                'credit' => 100,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $otherChildId,
                'debit' => 0,
                'credit' => 50,
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')->getJson('/api/accounts')->assertOk();
        $parent = collect($response->json('accounts'))->firstWhere('id', $parentId);

        self::assertNotNull($parent);
        self::assertSame('ذمم الموردين', $parent['name']);
        self::assertSame('الموردون', $parent['display_name']);
        self::assertEquals(-100.0, (float) $parent['current_balance']);
        self::assertTrue($parent['current_balance_includes_children']);

        $this->actingAs($admin, 'admin')
            ->getJson('/api/accounts?q=الموردون')
            ->assertOk()
            ->assertJsonFragment(['id' => $parentId, 'display_name' => 'الموردون']);
    }

    public function test_new_company_gets_shared_account_definitions_with_independent_details(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'New Company', 'status' => true]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        DB::table('account_templates')->insert([
            'acc_no' => '1101',
            'name' => 'Cash',
            'type' => 'أصول',
            'currency_id' => $currencyId,
            'is_cashbox' => true,
        ]);
        $this->seedStandardPaymentTemplates();

        $service = new AccountChartService();
        $service->provisionTenant($tenantId);

        $account = DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1101')->first();
        self::assertSame('Cash', $account->name);
        self::assertSame(1, (int) $account->is_system);
        self::assertSame($currencyId, (int) $account->currency_id);
        self::assertSame(1, (int) $account->is_cashbox);
        self::assertSame(0.0, (float) $account->opening_balance);
        self::assertSame(0.0, (float) $account->budget);

        DB::table('accounts')->where('id', $account->id)->update(['opening_balance' => 250, 'budget' => 800]);
        DB::table('accounts')->where('id', $account->id)->update(['name' => 'Company cash']);
        $service->provisionTenant($tenantId);

        $account = DB::table('accounts')->where('id', $account->id)->first();
        self::assertSame('Company cash', $account->name);
        self::assertSame(250.0, (float) $account->opening_balance);
        self::assertSame(800.0, (float) $account->budget);
        self::assertSame($currencyId, (int) $account->currency_id);
        self::assertSame(1, (int) $account->is_cashbox);
    }

    public function test_new_company_gets_each_currency_and_cashbox_from_shared_templates(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Multi Currency Company', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $usdId = DB::table('currencies')->insertGetId(['name' => 'US Dollar', 'code' => 'USD']);
        $this->seedStandardPaymentTemplates();
        DB::table('account_templates')->insert([
            'acc_no' => '1201',
            'name' => 'Customer Advances',
            'type' => 'التزامات',
            'currency_id' => null,
            'is_cashbox' => false,
        ]);

        (new AccountChartService())->provisionTenant($tenantId);

        $this->assertDatabaseHas('accounts', [
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'currency_id' => $egpId,
            'is_cashbox' => true,
        ]);
        $this->assertDatabaseHas('accounts', [
            'tenant_id' => $tenantId,
            'acc_no' => '1106',
            'currency_id' => $usdId,
            'is_cashbox' => true,
        ]);
        $this->assertDatabaseHas('accounts', [
            'tenant_id' => $tenantId,
            'acc_no' => '1201',
            'currency_id' => null,
            'is_cashbox' => false,
        ]);
    }

    public function test_new_tenant_gets_four_standard_egp_base_accounts_and_settings(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Standard Base Accounts', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $this->seedStandardPaymentTemplates();

        (new AccountChartService())->provisionTenant($tenantId);

        $expected = [
            '2103' => 'دفعات العملاء المقدمة',
            '4105' => 'مردودات المبيعات',
            '4106' => 'أرباح فروق العملة',
            '5115' => 'خسائر فروق العملة',
        ];
        $ids = [];
        foreach ($expected as $number => $name) {
            $account = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('acc_no', $number)
                ->first();
            self::assertNotNull($account);
            self::assertSame($name, $account->name);
            self::assertSame((int) $egpId, (int) $account->currency_id);
            self::assertSame(0, (int) $account->is_cashbox);
            self::assertSame(1, (int) $account->is_active);
            $ids[$number] = (int) $account->id;
        }

        $settings = DB::table('payment_account_settings')
            ->where('tenant_id', $tenantId)
            ->first();
        self::assertNotNull($settings);
        self::assertSame($ids['2103'], (int) $settings->customer_advances_account_id);
        self::assertSame($ids['4105'], (int) $settings->sales_returns_account_id);
        self::assertSame($ids['4106'], (int) $settings->fx_gain_account_id);
        self::assertSame($ids['5115'], (int) $settings->fx_loss_account_id);
    }

    public function test_reprovisioning_preserves_customized_payment_account_settings(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Customized Base Settings', 'status' => true]);
        DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $this->seedStandardPaymentTemplates();
        $service = new AccountChartService();
        $service->provisionTenant($tenantId);

        $settings = DB::table('payment_account_settings')
            ->where('tenant_id', $tenantId)
            ->first();
        $accountIds = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->whereIn('acc_no', ['2103', '4105', '4106', '5115'])
            ->pluck('id', 'acc_no');

        DB::table('payment_account_settings')
            ->where('tenant_id', $tenantId)
            ->update([
                'customer_advances_account_id' => $accountIds['5115'],
                'sales_returns_account_id' => $accountIds['4106'],
                'fx_gain_account_id' => $accountIds['4105'],
                'fx_loss_account_id' => $accountIds['2103'],
                'updated_at' => '2024-01-02 03:04:05',
            ]);
        $before = DB::table('payment_account_settings')->where('tenant_id', $tenantId)->first();

        $service->provisionTenant($tenantId);

        self::assertEquals($before, DB::table('payment_account_settings')->where('tenant_id', $tenantId)->first());
    }

    public function test_reprovisioning_reactivates_standard_base_accounts(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Inactive Base Account', 'status' => true]);
        DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $this->seedStandardPaymentTemplates();
        $service = new AccountChartService();
        $service->provisionTenant($tenantId);

        DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '2103')
            ->update(['is_active' => false]);

        $service->provisionTenant($tenantId);

        self::assertSame(1, (int) DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '2103')
            ->value('is_active'));
    }

    public function test_compatible_custom_base_account_details_are_preserved(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Custom Base Accounts', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $this->seedStandardPaymentTemplates();
        $accountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '2103',
            'name' => 'Custom customer advances',
            'type' => 'خصوم',
            'opening_balance' => 425,
            'budget' => 900,
            'is_system' => false,
            'currency_id' => null,
            'is_cashbox' => false,
            'is_active' => true,
        ]);

        (new AccountChartService())->provisionTenant($tenantId);

        $account = DB::table('accounts')->where('id', $accountId)->first();
        self::assertSame('Custom customer advances', $account->name);
        self::assertSame(425.0, (float) $account->opening_balance);
        self::assertSame(900.0, (float) $account->budget);
        self::assertSame((int) $egpId, (int) $account->currency_id);
        self::assertSame(1, (int) $account->is_system);
    }

    public function test_base_account_conflicts_fail_closed_without_partial_changes(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Conflict Base Accounts', 'status' => true]);
        DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $usdId = DB::table('currencies')->insertGetId(['name' => 'US Dollar', 'code' => 'USD']);
        $this->seedStandardPaymentTemplates();
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '4105',
            'name' => 'Foreign sales returns',
            'type' => 'إيرادات',
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => false,
            'currency_id' => $usdId,
            'is_cashbox' => false,
            'is_active' => true,
        ]);

        try {
            (new AccountChartService())->provisionTenant($tenantId);
            self::fail('Expected foreign-currency base account conflict to stop provisioning.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('foreign-currency conflict', $exception->getMessage());
        }

        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('payment_account_settings')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('payment_method_accounts')->where('tenant_id', $tenantId)->count());
    }

    public function test_reprovisioning_fills_missing_currency_without_overwriting_tenant_details(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Existing Company', 'status' => true]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        DB::table('account_templates')->insert([
            'acc_no' => '1101',
            'name' => 'EGP Cash',
            'type' => 'أصول',
            'currency_id' => $currencyId,
            'is_cashbox' => true,
        ]);
        $this->seedStandardPaymentTemplates();
        $accountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'Tenant cash account',
            'type' => 'Old type',
            'is_system' => false,
            'opening_balance' => 425,
            'budget' => 900,
            'currency_id' => null,
            'is_cashbox' => false,
        ]);

        $service = new AccountChartService();
        $service->provisionTenant($tenantId);
        $service->provisionTenant($tenantId);

        $account = DB::table('accounts')->where('id', $accountId)->first();
        self::assertSame('Tenant cash account', $account->name);
        self::assertSame(425.0, (float) $account->opening_balance);
        self::assertSame(900.0, (float) $account->budget);
        self::assertSame($currencyId, (int) $account->currency_id);
        self::assertSame(1, (int) $account->is_cashbox);
        self::assertSame('أصول', $account->type);
        self::assertSame(1, (int) $account->is_system);
        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1101')->count());
    }

    public function test_new_tenant_gets_egp_visa_and_ewallet_default_mappings(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'New Payments Company', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        DB::table('account_templates')->insert([
            [
                'acc_no' => '1113',
                'name' => 'بطاقات بنكية — EGP',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
            [
                'acc_no' => '1114',
                'name' => 'محفظة إلكترونية — EGP',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
        ]);
        $this->seedStandardPaymentTemplates();

        (new AccountChartService())->provisionTenant($tenantId);

        $visaAccountId = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1113')
            ->value('id');
        $ewalletAccountId = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1114')
            ->value('id');

        $this->assertDatabaseHas('payment_method_accounts', [
            'tenant_id' => $tenantId,
            'payment_method' => 'visa',
            'currency_id' => $egpId,
            'account_id' => $visaAccountId,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('payment_method_accounts', [
            'tenant_id' => $tenantId,
            'payment_method' => 'ewallet',
            'currency_id' => $egpId,
            'account_id' => $ewalletAccountId,
            'is_active' => true,
        ]);
        self::assertSame(12, DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->count());
    }

    public function test_reprovisioning_preserves_customized_egp_payment_mapping(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Customized Payments Company', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        DB::table('account_templates')->insert([
            [
                'acc_no' => '1113',
                'name' => 'بطاقات بنكية — EGP',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
            [
                'acc_no' => '1114',
                'name' => 'محفظة إلكترونية — EGP',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
        ]);
        $this->seedStandardPaymentTemplates();
        $customAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1199',
            'name' => 'Customized Visa account',
            'type' => 'أصول',
            'currency_id' => $egpId,
        ]);
        DB::table('payment_method_accounts')->insert([
            'tenant_id' => $tenantId,
            'payment_method' => 'visa',
            'currency_id' => $egpId,
            'account_id' => $customAccountId,
            'is_active' => false,
        ]);

        $service = new AccountChartService();
        $service->provisionTenant($tenantId);
        $service->provisionTenant($tenantId);

        $visaMapping = DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->where('payment_method', 'visa')
            ->where('currency_id', $egpId)
            ->first();
        self::assertNotNull($visaMapping);
        self::assertSame($customAccountId, (int) $visaMapping->account_id);
        self::assertSame(0, (int) $visaMapping->is_active);
        self::assertSame(1, DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->where('payment_method', 'visa')
            ->where('currency_id', $egpId)
            ->count());

        $ewalletAccountId = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1114')
            ->value('id');
        $this->assertDatabaseHas('payment_method_accounts', [
            'tenant_id' => $tenantId,
            'payment_method' => 'ewallet',
            'currency_id' => $egpId,
            'account_id' => $ewalletAccountId,
            'is_active' => true,
        ]);
    }

    public function test_reprovisioning_refuses_to_repurpose_a_custom_egp_payment_account(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Conflicting Payment Account Company', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        DB::table('account_templates')->insert([
            [
                'acc_no' => '1113',
                'name' => 'بطاقات بنكية — EGP',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
            [
                'acc_no' => '1114',
                'name' => 'محفظة إلكترونية — EGP',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
        ]);
        $this->seedStandardPaymentTemplates();
        $accountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1113',
            'name' => 'Manual EGP bank',
            'type' => 'أصول',
            'opening_balance' => 500,
            'budget' => 900,
            'is_system' => false,
            'currency_id' => $egpId,
            'is_cashbox' => false,
        ]);
        $accountBefore = DB::table('accounts')->where('id', $accountId)->first();

        try {
            (new AccountChartService())->provisionTenant($tenantId);
            self::fail('Expected custom payment account conflict to stop provisioning.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('conflicts with the standard EGP payment account', $exception->getMessage());
        }

        self::assertEquals($accountBefore, DB::table('accounts')->where('id', $accountId)->first());
        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('payment_method_accounts')->count());
    }

    public function test_reprovisioning_does_not_assign_a_foreign_currency_to_a_legacy_account(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Legacy Foreign Company', 'status' => true]);
        DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $eurId = DB::table('currencies')->insertGetId(['name' => 'Euro', 'code' => 'EUR']);
        DB::table('account_templates')->insert([
            'acc_no' => '1104',
            'name' => 'EUR Cash',
            'type' => 'أصول',
            'currency_id' => $eurId,
            'is_cashbox' => true,
        ]);
        $this->seedStandardPaymentTemplates();
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1104',
            'name' => 'Legacy cash account',
            'type' => 'أصول',
            'currency_id' => null,
        ]);

        try {
            (new AccountChartService())->provisionTenant($tenantId);
            self::fail('Expected missing legacy denomination to stop provisioning.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('treated as EGP', $exception->getMessage());
        }

        $this->assertDatabaseHas('accounts', [
            'tenant_id' => $tenantId,
            'acc_no' => '1104',
            'currency_id' => null,
        ]);
    }

    public function test_untyped_template_currency_does_not_conflict_with_existing_account_currency(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Legacy Company', 'status' => true]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Euro', 'code' => 'EUR']);
        DB::table('account_templates')->insert([
            'acc_no' => '1201',
            'name' => 'Receivables',
            'type' => 'أصول',
            'currency_id' => null,
            'is_cashbox' => false,
        ]);
        $this->seedStandardPaymentTemplates();
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1201',
            'name' => 'Company receivables',
            'type' => 'أصول',
            'currency_id' => $currencyId,
            'is_cashbox' => false,
        ]);

        (new AccountChartService())->provisionTenant($tenantId);

        $this->assertDatabaseHas('accounts', [
            'tenant_id' => $tenantId,
            'acc_no' => '1201',
            'currency_id' => $currencyId,
        ]);
    }

    public function test_reprovisioning_fails_closed_for_an_existing_currency_conflict(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Conflict Company', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['name' => 'Egyptian Pound', 'code' => 'EGP']);
        $usdId = DB::table('currencies')->insertGetId(['name' => 'US Dollar', 'code' => 'USD']);
        DB::table('account_templates')->insert([
            [
                'acc_no' => '1101',
                'name' => 'EGP Cash',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
            [
                'acc_no' => '1102',
                'name' => 'EGP Bank',
                'type' => 'أصول',
                'currency_id' => $egpId,
                'is_cashbox' => true,
            ],
        ]);
        $this->seedStandardPaymentTemplates();
        DB::table('accounts')->insert([
            [
                'tenant_id' => $tenantId,
                'acc_no' => '1101',
                'name' => 'Existing cash',
                'type' => 'Old type',
                'currency_id' => null,
            ],
            [
                'tenant_id' => $tenantId,
                'acc_no' => '1102',
                'name' => 'Existing bank',
                'type' => 'أصول',
                'currency_id' => $usdId,
            ],
        ]);

        try {
            (new AccountChartService())->provisionTenant($tenantId);
            self::fail('Expected currency conflict to stop provisioning.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('1102', $exception->getMessage());
        }

        // The earlier compatible account is not partially updated when a later row conflicts.
        self::assertNull(DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1101')->value('currency_id'));
    }

    public function test_shared_account_identity_is_locked_but_company_details_can_change(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Company', 'status' => true]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Company Admin',
            'username' => 'shared-account-admin',
            'email' => 'shared-account-admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenantId,
        ]);
        $this->grantAllSystemPermissions($admin);
        $accountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'Cash',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => true,
        ]);

        $this->actingAs($admin, 'admin')
            ->putJson('/api/accounts/'.$accountId, [
                'acc_no' => '1101',
                'name' => 'Cash',
                'type' => 'أصول',
                'opening_balance' => 250,
                'budget' => 800,
            ])
            ->assertOk();

        $this->assertDatabaseHas('accounts', [
            'id' => $accountId,
            'tenant_id' => $tenantId,
            'name' => 'Cash',
            'opening_balance' => 250,
            'budget' => 800,
            'is_system' => true,
        ]);

        $this->putJson('/api/accounts/'.$accountId, [
            'acc_no' => '1101',
            'name' => 'Company cash',
            'type' => 'أصول',
            'opening_balance' => 250,
            'budget' => 800,
        ])->assertOk();

        $this->assertDatabaseHas('accounts', [
            'id' => $accountId,
            'tenant_id' => $tenantId,
            'name' => 'Company cash',
            'is_system' => true,
        ]);

        $this->putJson('/api/accounts/'.$accountId, [
            'acc_no' => '1102',
            'name' => 'Company cash',
            'type' => 'أصول',
            'opening_balance' => 250,
            'budget' => 800,
        ])->assertUnprocessable();

        $this->deleteJson('/api/accounts/'.$accountId)->assertStatus(400);
    }

    public function test_admin_can_create_and_view_a_subaccount_under_its_parent(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Company', 'status' => true]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Company Admin',
            'username' => 'subaccount-admin',
            'email' => 'subaccount-admin@example.test',
            'password' => Hash::make('StrongPass123'),
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenantId,
        ]);
        $this->grantAllSystemPermissions($admin);
        $parentId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'Cash',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => true,
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->postJson('/api/accounts', [
                'acc_no' => '110101',
                'name' => 'Main safe',
                'parent_account_id' => $parentId,
            ])
            ->assertOk();
        $childId = (int) $response->json('id');

        $this->assertDatabaseHas('accounts', [
            'tenant_id' => $tenantId,
            'acc_no' => '110101',
            'name' => 'Main safe',
            'type' => 'أصول',
            'parent_account_id' => $parentId,
        ]);

        $this->putJson('/api/accounts/'.$childId, [
            'acc_no' => '110101',
            'name' => 'Main safe renamed',
            'type' => 'أصول',
        ])->assertOk();
        $this->assertDatabaseHas('accounts', [
            'id' => $childId,
            'parent_account_id' => $parentId,
            'name' => 'Main safe renamed',
        ]);

        $this->getJson('/api/accounts/tree')
            ->assertOk()
            ->assertJsonPath('tree.0.children.0.children.0.tree_children.0.name', 'Main safe renamed');

        $this->postJson('/api/accounts', [
            'acc_no' => '110102',
            'name' => 'Invalid child',
            'parent_account_id' => $parentId,
            'type' => 'مصروفات',
        ])->assertUnprocessable();

        $this->putJson('/api/accounts/'.$parentId, [
            'acc_no' => '1101',
            'name' => 'Cash',
            'type' => 'أصول',
            'parent_account_id' => $childId,
        ])->assertUnprocessable();
    }

    public function test_tree_rejects_requests_without_a_company_context(): void
    {
        TenantContext::clear();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        (new AccountingController())->accountsTree();
    }

    private function seedStandardPaymentTemplates(): array
    {
        $currencyNames = [
            'EGP' => 'Egyptian Pound',
            'EUR' => 'Euro',
            'GBP' => 'British Pound',
            'USD' => 'US Dollar',
        ];
        $currencyIds = [];
        foreach ($currencyNames as $code => $name) {
            $currencyIds[$code] = DB::table('currencies')->where('code', $code)->value('id')
                ?? DB::table('currencies')->insertGetId(['name' => $name, 'code' => $code]);
        }

        $templates = [
            '1101' => ['الصندوق', 'EGP'],
            '1104' => ['الصندوق — EUR', 'EUR'],
            '1105' => ['الصندوق — GBP', 'GBP'],
            '1106' => ['الصندوق — USD', 'USD'],
            '1113' => ['بطاقات بنكية — EGP', 'EGP'],
            '1107' => ['بطاقات بنكية — EUR', 'EUR'],
            '1108' => ['بطاقات بنكية — GBP', 'GBP'],
            '1109' => ['بطاقات بنكية — USD', 'USD'],
            '1114' => ['محفظة إلكترونية — EGP', 'EGP'],
            '1110' => ['محفظة إلكترونية — EUR', 'EUR'],
            '1111' => ['محفظة إلكترونية — GBP', 'GBP'],
            '1112' => ['محفظة إلكترونية — USD', 'USD'],
        ];
        foreach ($templates as $accountNumber => [$name, $currencyCode]) {
            if (DB::table('account_templates')->where('acc_no', $accountNumber)->exists()) {
                continue;
            }

            DB::table('account_templates')->insert([
                'acc_no' => $accountNumber,
                'name' => $name,
                'type' => 'أصول',
                'currency_id' => $currencyIds[$currencyCode],
                'is_cashbox' => true,
            ]);
        }

        $baseTemplates = [
            '2103' => ['دفعات العملاء المقدمة', 'خصوم'],
            '4105' => ['مردودات المبيعات', 'إيرادات'],
            '4106' => ['أرباح فروق العملة', 'إيرادات'],
            '5115' => ['خسائر فروق العملة', 'مصروفات'],
        ];
        foreach ($baseTemplates as $accountNumber => [$name, $type]) {
            if (DB::table('account_templates')->where('acc_no', $accountNumber)->exists()) {
                continue;
            }

            DB::table('account_templates')->insert([
                'acc_no' => $accountNumber,
                'name' => $name,
                'type' => $type,
                'currency_id' => $currencyIds['EGP'],
                'is_cashbox' => false,
            ]);
        }

        return $currencyIds;
    }
}
