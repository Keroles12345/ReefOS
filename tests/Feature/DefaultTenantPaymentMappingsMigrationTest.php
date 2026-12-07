<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DefaultTenantPaymentMappingsMigrationTest extends TestCase
{
    private const DEFAULTS = [
        'cash' => ['EGP' => '1101', 'EUR' => '1104', 'GBP' => '1105', 'USD' => '1106'],
        'visa' => ['EGP' => '1113', 'EUR' => '1107', 'GBP' => '1108', 'USD' => '1109'],
        'ewallet' => ['EGP' => '1114', 'EUR' => '1110', 'GBP' => '1111', 'USD' => '1112'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('acc_no');
            $table->string('type');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_cashbox')->default(false);
            $table->foreignId('currency_id')->nullable();
        });
        Schema::create('payment_method_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('payment_method', 40);
            $table->foreignId('currency_id');
            $table->foreignId('account_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'payment_method', 'currency_id']);
        });
    }

    protected function tearDown(): void
    {
        foreach (['payment_method_accounts', 'accounts', 'currencies', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_migration_creates_exact_tenant_owned_defaults_and_is_idempotent(): void
    {
        $currencyIds = $this->createCurrencies();
        $tenantIds = $this->createTenantsWithTargetAccounts(2, $currencyIds);
        $this->makeLegacyEgpAccount($tenantIds[0], $currencyIds);

        $this->migration()->up();

        self::assertSame(24, DB::table('payment_method_accounts')->count());
        foreach ($tenantIds as $tenantId) {
            foreach (self::DEFAULTS as $method => $currencies) {
                foreach ($currencies as $currencyCode => $accountNumber) {
                    $mapping = DB::table('payment_method_accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('payment_method', $method)
                        ->where('currency_id', $currencyIds[$currencyCode])
                        ->first();
                    $expectedAccountId = DB::table('accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('acc_no', $accountNumber)
                        ->value('id');

                    self::assertNotNull($mapping);
                    self::assertSame((int) $expectedAccountId, (int) $mapping->account_id);
                    self::assertSame(1, (int) $mapping->is_active);
                }
            }

            $mappedAccountIds = DB::table('payment_method_accounts')
                ->where('tenant_id', $tenantId)
                ->pluck('account_id');
            foreach ($mappedAccountIds as $accountId) {
                self::assertSame(
                    (int) $tenantId,
                    (int) DB::table('accounts')->where('id', $accountId)->value('tenant_id'),
                    'Every default mapping must point to an account owned by its tenant.'
                );
            }
        }

        $this->migration()->up();

        self::assertSame(24, DB::table('payment_method_accounts')->count());
    }

    public function test_migration_preserves_customized_and_inactive_existing_mappings(): void
    {
        $currencyIds = $this->createCurrencies();
        [$tenantId] = $this->createTenantsWithTargetAccounts(1, $currencyIds);
        $customAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => 'custom-visa',
            'type' => 'أصول',
            'is_active' => true,
            'is_cashbox' => true,
            'currency_id' => $currencyIds['EUR'],
        ]);
        DB::table('payment_method_accounts')->insert([
            'tenant_id' => $tenantId,
            'payment_method' => 'visa',
            'currency_id' => $currencyIds['EUR'],
            'account_id' => $customAccountId,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        $mapping = DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->where('payment_method', 'visa')
            ->where('currency_id', $currencyIds['EUR'])
            ->first();
        self::assertSame($customAccountId, (int) $mapping->account_id);
        self::assertSame(0, (int) $mapping->is_active);
        self::assertSame(12, DB::table('payment_method_accounts')->where('tenant_id', $tenantId)->count());

        $this->migration()->down();

        self::assertSame(12, DB::table('payment_method_accounts')->where('tenant_id', $tenantId)->count());
        $mappingAfterDown = DB::table('payment_method_accounts')->find($mapping->id);
        self::assertSame($customAccountId, (int) $mappingAfterDown->account_id);
        self::assertSame(0, (int) $mappingAfterDown->is_active);
    }

    public function test_account_conflict_fails_before_any_mapping_is_inserted(): void
    {
        $currencyIds = $this->createCurrencies();
        $tenantIds = $this->createTenantsWithTargetAccounts(2, $currencyIds);
        DB::table('accounts')
            ->where('tenant_id', $tenantIds[1])
            ->where('acc_no', '1110')
            ->update(['currency_id' => $currencyIds['USD']]);

        try {
            $this->migration()->up();
            self::fail('Expected the invalid EUR account to block the migration.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('target account [1110]', $exception->getMessage());
        }

        self::assertSame(0, DB::table('payment_method_accounts')->count());
    }

    private function createCurrencies(): array
    {
        $ids = [];
        foreach (['EGP', 'EUR', 'GBP', 'USD'] as $code) {
            $ids[$code] = DB::table('currencies')->insertGetId(['code' => $code]);
        }

        return $ids;
    }

    private function createTenantsWithTargetAccounts(int $count, array $currencyIds): array
    {
        $tenantIds = [];
        foreach (range(1, $count) as $number) {
            $tenantId = DB::table('tenants')->insertGetId(['name' => "Tenant {$number}"]);
            $tenantIds[] = $tenantId;

            foreach (self::DEFAULTS as $currencies) {
                foreach ($currencies as $currencyCode => $accountNumber) {
                    if (DB::table('accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('acc_no', $accountNumber)
                        ->exists()) {
                        continue;
                    }

                    DB::table('accounts')->insert([
                        'tenant_id' => $tenantId,
                        'acc_no' => $accountNumber,
                        'type' => 'أصول',
                        'is_active' => true,
                        'is_cashbox' => true,
                        'currency_id' => $currencyIds[$currencyCode],
                    ]);
                }
            }
        }

        return $tenantIds;
    }

    private function makeLegacyEgpAccount(int $tenantId, array $currencyIds): void
    {
        DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1101')
            ->update(['currency_id' => null]);

        self::assertSame($currencyIds['EGP'], DB::table('currencies')->where('code', 'EGP')->value('id'));
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_07_000001_add_default_tenant_payment_mappings.php');
    }
}
