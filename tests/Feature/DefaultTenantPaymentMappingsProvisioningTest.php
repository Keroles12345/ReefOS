<?php

namespace Tests\Feature;

use App\Services\AccountChartService;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DefaultTenantPaymentMappingsProvisioningTest extends TestCase
{
    private const DEFAULTS = [
        'EGP' => ['cash' => '1101', 'visa' => '1113', 'ewallet' => '1114'],
        'EUR' => ['cash' => '1104', 'visa' => '1107', 'ewallet' => '1110'],
        'GBP' => ['cash' => '1105', 'visa' => '1108', 'ewallet' => '1111'],
        'USD' => ['cash' => '1106', 'visa' => '1109', 'ewallet' => '1112'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type')->nullable();
            $table->boolean('is_system')->default(false);
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'acc_no']);
        });
        Schema::create('account_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('acc_no')->unique();
            $table->string('name');
            $table->string('type');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->timestamps();
        });
        Schema::create('payment_method_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('payment_method', 40);
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('account_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'payment_method', 'currency_id']);
        });

        foreach (array_keys(self::DEFAULTS) as $currencyCode) {
            DB::table('currencies')->insert(['code' => $currencyCode]);
        }
    }

    protected function tearDown(): void
    {
        foreach (['payment_method_accounts', 'account_templates', 'accounts', 'currencies'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_provisions_tenant_local_mapping_defaults_for_all_currencies(): void
    {
        $this->createTemplates();
        $tenantIds = [101, 202];
        $service = new AccountChartService;

        foreach ($tenantIds as $tenantId) {
            $service->provisionTenant($tenantId);
        }

        self::assertSame(24, DB::table('payment_method_accounts')->count());
        foreach ($tenantIds as $tenantId) {
            foreach (self::DEFAULTS as $currencyCode => $paymentAccounts) {
                $currencyId = DB::table('currencies')->where('code', $currencyCode)->value('id');
                foreach ($paymentAccounts as $paymentMethod => $accountNumber) {
                    $mapping = DB::table('payment_method_accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('payment_method', $paymentMethod)
                        ->where('currency_id', $currencyId)
                        ->first();
                    $localAccountId = DB::table('accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('acc_no', $accountNumber)
                        ->value('id');

                    self::assertNotNull($mapping);
                    self::assertSame((int) $localAccountId, (int) $mapping->account_id);
                    self::assertTrue((bool) $mapping->is_active);
                }
            }
        }

        self::assertNotSame(
            (int) DB::table('payment_method_accounts')->where('tenant_id', $tenantIds[0])->value('account_id'),
            (int) DB::table('payment_method_accounts')->where('tenant_id', $tenantIds[1])->value('account_id'),
        );
    }

    public function test_existing_custom_inactive_mapping_is_never_overwritten(): void
    {
        $this->createTemplates();
        $tenantId = 303;
        $service = new AccountChartService;
        $service->provisionTenant($tenantId);

        $eurId = DB::table('currencies')->where('code', 'EUR')->value('id');
        $customAccountId = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1101')
            ->value('id');
        $mappingId = DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->where('payment_method', 'visa')
            ->where('currency_id', $eurId)
            ->value('id');

        DB::table('payment_method_accounts')->where('id', $mappingId)->update([
            'account_id' => $customAccountId,
            'is_active' => false,
            'updated_at' => '2024-01-02 03:04:05',
        ]);
        $before = DB::table('payment_method_accounts')->where('id', $mappingId)->first();

        $service->provisionTenant($tenantId);

        $after = DB::table('payment_method_accounts')->where('id', $mappingId)->first();
        self::assertEquals($before, $after);
        self::assertSame(12, DB::table('payment_method_accounts')->where('tenant_id', $tenantId)->count());
    }

    public function test_missing_or_invalid_standard_template_fails_visibly_without_partial_provisioning(): void
    {
        $this->createTemplates();
        DB::table('account_templates')->where('acc_no', '1112')->delete();

        try {
            (new AccountChartService)->provisionTenant(404);
            self::fail('Expected missing standard template to fail.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('1112', $exception->getMessage());
        }

        self::assertSame(0, DB::table('accounts')->where('tenant_id', 404)->count());
        self::assertSame(0, DB::table('payment_method_accounts')->where('tenant_id', 404)->count());
    }

    public function test_inactive_target_account_fails_without_creating_mappings(): void
    {
        $this->createTemplates();
        $tenantId = 505;
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'Inactive EGP cash',
            'type' => 'أصول',
            'is_system' => true,
            'currency_id' => DB::table('currencies')->where('code', 'EGP')->value('id'),
            'is_cashbox' => true,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            (new AccountChartService)->provisionTenant($tenantId);
            self::fail('Expected inactive mapped account to fail.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('active asset cashbox', $exception->getMessage());
        }

        self::assertSame(0, DB::table('payment_method_accounts')->where('tenant_id', $tenantId)->count());
    }

    public function test_legacy_null_currency_is_accepted_for_egp_and_rejected_for_foreign_currency(): void
    {
        $this->createTemplates();
        $egpId = DB::table('currencies')->where('code', 'EGP')->value('id');
        DB::table('accounts')->insert([
            'tenant_id' => 606,
            'acc_no' => '1101',
            'name' => 'Legacy EGP cash',
            'type' => 'أصول',
            'is_system' => true,
            'currency_id' => null,
            'is_cashbox' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new AccountChartService)->provisionTenant(606);

        self::assertSame($egpId, (int) DB::table('accounts')
            ->where('tenant_id', 606)
            ->where('acc_no', '1101')
            ->value('currency_id'));

        DB::table('accounts')->insert([
            'tenant_id' => 707,
            'acc_no' => '1104',
            'name' => 'Legacy EUR cash',
            'type' => 'أصول',
            'is_system' => true,
            'currency_id' => null,
            'is_cashbox' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            (new AccountChartService)->provisionTenant(707);
            self::fail('Expected an undesignated foreign-currency account to fail.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('legacy accounts are treated as EGP', $exception->getMessage());
        }

        self::assertSame(0, DB::table('payment_method_accounts')->where('tenant_id', 707)->count());
    }

    private function createTemplates(): void
    {
        $currencyIds = DB::table('currencies')->pluck('id', 'code');
        $standardNames = [
            '1113' => 'بطاقات بنكية — EGP',
            '1114' => 'محفظة إلكترونية — EGP',
        ];
        foreach (self::DEFAULTS as $currencyCode => $paymentAccounts) {
            foreach (array_unique(array_values($paymentAccounts)) as $accountNumber) {
                DB::table('account_templates')->insert([
                    'acc_no' => $accountNumber,
                    'name' => $standardNames[$accountNumber] ?? "Standard {$accountNumber}",
                    'type' => 'أصول',
                    'currency_id' => $currencyIds[$currencyCode],
                    'is_cashbox' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
