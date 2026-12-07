<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class StandardTenantCurrencyAccountsMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type')->default('');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_cashbox')->default(false);
            $table->foreignId('currency_id')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'acc_no']);
        });
        Schema::create('account_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('acc_no')->unique();
            $table->string('name');
            $table->string('type')->default('');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['account_templates', 'accounts', 'currencies', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_migration_backfills_standard_accounts_without_changing_existing_financial_details(): void
    {
        $currencyIds = $this->createCurrencies();
        $tenantIds = [
            DB::table('tenants')->insertGetId(['name' => 'Company A']),
            DB::table('tenants')->insertGetId(['name' => 'Company B']),
        ];

        foreach (['1101' => 'الصندوق', '1102' => 'البنك الأهلي', '1103' => 'بنك مصر'] as $code => $name) {
            DB::table('account_templates')->insert([
                'acc_no' => $code,
                'name' => $name,
                'type' => 'أصول',
            ]);
        }

        $cashId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantIds[0],
            'acc_no' => '1101',
            'name' => 'صندوق الشركة A',
            'type' => 'أصول',
            'opening_balance' => 2750,
            'budget' => 9000,
            'is_system' => true,
            'currency_id' => null,
            'is_cashbox' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        $cash = DB::table('accounts')->where('id', $cashId)->first();
        self::assertSame('صندوق الشركة A', $cash->name);
        self::assertSame(2750.0, (float) $cash->opening_balance);
        self::assertSame(9000.0, (float) $cash->budget);
        self::assertSame($currencyIds['EGP'], (int) $cash->currency_id);
        self::assertSame(1, (int) $cash->is_cashbox);

        self::assertSame('البنك الأهلي', DB::table('account_templates')->where('acc_no', '1102')->value('name'));
        $currencyByAccount = [
            '1101' => 'EGP',
            '1102' => 'EGP',
            '1103' => 'EGP',
            '1104' => 'EUR',
            '1105' => 'GBP',
            '1106' => 'USD',
            '1107' => 'EUR',
            '1108' => 'GBP',
            '1109' => 'USD',
            '1110' => 'EUR',
            '1111' => 'GBP',
            '1112' => 'USD',
        ];
        foreach ($currencyByAccount as $accountNumber => $currencyCode) {
            $template = DB::table('account_templates')->where('acc_no', $accountNumber)->first();
            self::assertNotNull($template, "Missing standard template {$accountNumber}.");
            self::assertSame($currencyIds[$currencyCode], (int) $template->currency_id);
            self::assertSame(1, (int) $template->is_cashbox);
        }

        foreach ($tenantIds as $tenantId) {
            self::assertSame(12, DB::table('accounts')->where('tenant_id', $tenantId)->count());
            self::assertSame(1, (int) DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('acc_no', '1112')
                ->value('is_cashbox'));
        }

        $this->migration()->up();

        self::assertSame(12, DB::table('accounts')->where('tenant_id', $tenantIds[0])->count());
        self::assertSame(12, DB::table('accounts')->where('tenant_id', $tenantIds[1])->count());
        self::assertSame('صندوق الشركة A', DB::table('accounts')->where('id', $cashId)->value('name'));
    }

    public function test_migration_refuses_to_change_an_existing_account_currency(): void
    {
        $currencyIds = $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Conflicting Company']);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'Conflicting cash account',
            'type' => 'أصول',
            'opening_balance' => 100,
            'budget' => 0,
            'is_system' => true,
            'is_cashbox' => true,
            'currency_id' => $currencyIds['USD'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('refusing to re-denominate');

        $this->migration()->up();
    }

    public function test_migration_refuses_to_assign_a_foreign_currency_to_a_legacy_account(): void
    {
        $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Legacy Foreign Company']);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1104',
            'name' => 'Legacy cash account',
            'type' => 'أصول',
            'opening_balance' => 100,
            'budget' => 0,
            'is_system' => true,
            'is_cashbox' => true,
            'currency_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('legacy accounts are treated as EGP');

        $this->migration()->up();
    }

    public function test_migration_refuses_to_make_a_non_asset_account_a_cashbox(): void
    {
        $currencyIds = $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Invalid Type Company']);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'Non-asset account',
            'type' => 'خصوم',
            'opening_balance' => 100,
            'budget' => 0,
            'is_system' => true,
            'is_cashbox' => false,
            'currency_id' => $currencyIds['EGP'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not an asset');

        $this->migration()->up();
    }

    private function createCurrencies(): array
    {
        $ids = [];
        foreach (['EGP', 'EUR', 'GBP', 'USD'] as $code) {
            $ids[$code] = DB::table('currencies')->insertGetId(['code' => $code]);
        }

        return $ids;
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_06_000001_add_standard_tenant_currency_accounts.php');
    }
}
