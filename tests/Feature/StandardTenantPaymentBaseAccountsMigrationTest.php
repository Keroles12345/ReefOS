<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StandardTenantPaymentBaseAccountsMigrationTest extends TestCase
{
    private const ACCOUNTS = [
        '2103' => ['name' => 'دفعات العملاء المقدمة', 'type' => 'خصوم'],
        '4105' => ['name' => 'مردودات المبيعات', 'type' => 'إيرادات'],
        '4106' => ['name' => 'أرباح فروق العملة', 'type' => 'إيرادات'],
        '5115' => ['name' => 'خسائر فروق العملة', 'type' => 'مصروفات'],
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
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_cashbox')->default(false);
            $table->foreignId('currency_id')->nullable();
            $table->timestamps();
        });
        Schema::create('account_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->foreignId('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->timestamps();
        });
        Schema::create('payment_account_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('customer_advances_account_id');
            $table->foreignId('sales_returns_account_id');
            $table->foreignId('fx_gain_account_id');
            $table->foreignId('fx_loss_account_id');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'payment_account_settings',
            'account_templates',
            'accounts',
            'currencies',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_migration_backfills_independent_tenant_accounts_and_is_idempotent(): void
    {
        $egpCurrencyId = $this->createCurrency('EGP');
        $tenantIds = $this->createTenants(2);
        $existingAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantIds[0],
            'acc_no' => '2103',
            'name' => 'اسم مخصص للشركة',
            'type' => 'خصوم',
            'opening_balance' => 1250,
            'budget' => 9000,
            'is_system' => false,
            'is_active' => false,
            'is_cashbox' => false,
            'currency_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        self::assertSame(4, DB::table('account_templates')->count());
        foreach (self::ACCOUNTS as $accountNumber => $standard) {
            $template = DB::table('account_templates')->where('acc_no', $accountNumber)->first();
            self::assertNotNull($template);
            self::assertSame($standard['name'], $template->name);
            self::assertSame($standard['type'], $template->type);
            self::assertSame($egpCurrencyId, (int) $template->currency_id);
            self::assertSame(0, (int) $template->is_cashbox);
        }

        $idsByTenant = [];
        foreach ($tenantIds as $tenantId) {
            self::assertSame(4, DB::table('accounts')->where('tenant_id', $tenantId)->count());
            $idsByTenant[$tenantId] = [];
            foreach (self::ACCOUNTS as $accountNumber => $standard) {
                $account = DB::table('accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('acc_no', $accountNumber)
                    ->first();
                self::assertNotNull($account);
                self::assertSame($standard['type'], $account->type);
                self::assertSame($egpCurrencyId, (int) $account->currency_id);
                self::assertSame(1, (int) $account->is_system);
                self::assertSame(1, (int) $account->is_active);
                self::assertSame(0, (int) $account->is_cashbox);
                $idsByTenant[$tenantId][$accountNumber] = (int) $account->id;
            }
        }

        foreach (self::ACCOUNTS as $accountNumber => $_standard) {
            self::assertNotSame(
                $idsByTenant[$tenantIds[0]][$accountNumber],
                $idsByTenant[$tenantIds[1]][$accountNumber],
                'Each tenant must own independent account rows.'
            );
        }

        $legacyAccount = DB::table('accounts')->where('id', $existingAccountId)->first();
        self::assertSame('اسم مخصص للشركة', $legacyAccount->name);
        self::assertSame(1250.0, (float) $legacyAccount->opening_balance);
        self::assertSame(9000.0, (float) $legacyAccount->budget);

        self::assertSame(2, DB::table('payment_account_settings')->count());
        foreach ($tenantIds as $tenantId) {
            $settings = DB::table('payment_account_settings')
                ->where('tenant_id', $tenantId)
                ->first();
            self::assertNotNull($settings);
            self::assertSame($idsByTenant[$tenantId]['2103'], (int) $settings->customer_advances_account_id);
            self::assertSame($idsByTenant[$tenantId]['4105'], (int) $settings->sales_returns_account_id);
            self::assertSame($idsByTenant[$tenantId]['4106'], (int) $settings->fx_gain_account_id);
            self::assertSame($idsByTenant[$tenantId]['5115'], (int) $settings->fx_loss_account_id);
        }

        $this->migration()->up();

        self::assertSame(4, DB::table('account_templates')->count());
        self::assertSame(8, DB::table('accounts')->count());
        self::assertSame(2, DB::table('payment_account_settings')->count());
        self::assertSame('اسم مخصص للشركة', DB::table('accounts')->where('id', $existingAccountId)->value('name'));
    }

    public function test_existing_settings_and_compatible_account_financial_data_are_preserved(): void
    {
        $egpCurrencyId = $this->createCurrency('EGP');
        $tenantIds = $this->createTenants(2);
        $existingAccountIds = [];
        foreach (self::ACCOUNTS as $accountNumber => $standard) {
            $existingAccountIds[$accountNumber] = DB::table('accounts')->insertGetId([
                'tenant_id' => $tenantIds[0],
                'acc_no' => $accountNumber,
                'name' => "مخصص {$accountNumber}",
                'type' => $standard['type'],
                'opening_balance' => 200 + (int) $accountNumber,
                'budget' => 500 + (int) $accountNumber,
                'is_system' => true,
                'is_active' => true,
                'is_cashbox' => false,
                'currency_id' => $egpCurrencyId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $customSettings = [
            'tenant_id' => $tenantIds[0],
            'customer_advances_account_id' => $existingAccountIds['2103'],
            'sales_returns_account_id' => $existingAccountIds['4105'],
            'fx_gain_account_id' => $existingAccountIds['4106'],
            'fx_loss_account_id' => $existingAccountIds['5115'],
            'created_at' => now()->subDay(),
            'updated_at' => now()->subHour(),
        ];
        $settingsId = DB::table('payment_account_settings')->insertGetId($customSettings);

        $this->migration()->up();

        $preservedSettings = DB::table('payment_account_settings')->where('id', $settingsId)->first();
        foreach ($customSettings as $column => $value) {
            self::assertSame((string) $value, (string) $preservedSettings->{$column});
        }
        self::assertSame(2, DB::table('payment_account_settings')->count());

        foreach ($existingAccountIds as $accountNumber => $accountId) {
            $account = DB::table('accounts')->where('id', $accountId)->first();
            self::assertSame("مخصص {$accountNumber}", $account->name);
            self::assertSame((float) (200 + (int) $accountNumber), (float) $account->opening_balance);
            self::assertSame((float) (500 + (int) $accountNumber), (float) $account->budget);
        }

        $newTenantSettings = DB::table('payment_account_settings')
            ->where('tenant_id', $tenantIds[1])
            ->first();
        foreach (self::ACCOUNTS as $accountNumber => $_standard) {
            $accountId = DB::table('accounts')
                ->where('tenant_id', $tenantIds[1])
                ->where('acc_no', $accountNumber)
                ->value('id');
            $settingsColumn = [
                '2103' => 'customer_advances_account_id',
                '4105' => 'sales_returns_account_id',
                '4106' => 'fx_gain_account_id',
                '5115' => 'fx_loss_account_id',
            ][$accountNumber];
            self::assertSame((int) $accountId, (int) $newTenantSettings->{$settingsColumn});
        }
    }

    #[DataProvider('conflictingDataProvider')]
    public function test_conflicts_fail_before_any_migration_writes(string $scenario): void
    {
        $egpCurrencyId = $this->createCurrency('EGP');
        $usdCurrencyId = $this->createCurrency('USD');
        $tenantIds = $this->createTenants(2);

        switch ($scenario) {
            case 'account_type':
                $this->insertAccount($tenantIds[1], '5115', 'أصول', $egpCurrencyId);
                break;
            case 'account_currency':
                $this->insertAccount($tenantIds[1], '5115', 'مصروفات', $usdCurrencyId);
                break;
            case 'account_cashbox':
                $this->insertAccount($tenantIds[1], '5115', 'مصروفات', $egpCurrencyId, true);
                break;
            case 'duplicate_account':
                $this->insertAccount($tenantIds[1], '5115', 'مصروفات', $egpCurrencyId);
                $this->insertAccount($tenantIds[1], '5115', 'مصروفات', $egpCurrencyId);
                break;
            case 'template_name':
                $this->insertTemplate('2103', 'اسم مخالف', 'خصوم', $egpCurrencyId);
                break;
            case 'template_type':
                $this->insertTemplate('2103', self::ACCOUNTS['2103']['name'], 'أصول', $egpCurrencyId);
                break;
            case 'template_currency':
                $this->insertTemplate('2103', self::ACCOUNTS['2103']['name'], 'خصوم', $usdCurrencyId);
                break;
            case 'template_cashbox':
                $this->insertTemplate('2103', self::ACCOUNTS['2103']['name'], 'خصوم', $egpCurrencyId, true);
                break;
            case 'duplicate_template':
                $this->insertTemplate('2103', self::ACCOUNTS['2103']['name'], 'خصوم', $egpCurrencyId);
                $this->insertTemplate('2103', self::ACCOUNTS['2103']['name'], 'خصوم', $egpCurrencyId);
                break;
            case 'duplicate_settings':
                $settings = [
                    'tenant_id' => $tenantIds[1],
                    'customer_advances_account_id' => 1,
                    'sales_returns_account_id' => 2,
                    'fx_gain_account_id' => 3,
                    'fx_loss_account_id' => 4,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                DB::table('payment_account_settings')->insert([$settings, $settings]);
                break;
            case 'duplicate_egp_currency':
                $this->createCurrency('EGP');
                break;
        }

        $initialAccounts = DB::table('accounts')->count();
        $initialTemplates = DB::table('account_templates')->count();
        $initialSettings = DB::table('payment_account_settings')->count();

        try {
            $this->migration()->up();
            self::fail("Expected {$scenario} to stop the migration.");
        } catch (RuntimeException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        self::assertSame($initialAccounts, DB::table('accounts')->count());
        self::assertSame($initialTemplates, DB::table('account_templates')->count());
        self::assertSame($initialSettings, DB::table('payment_account_settings')->count());
    }

    public static function conflictingDataProvider(): array
    {
        return [
            'account type mismatch' => ['account_type'],
            'explicit account foreign currency' => ['account_currency'],
            'account marked cashbox' => ['account_cashbox'],
            'duplicate tenant account' => ['duplicate_account'],
            'template name mismatch' => ['template_name'],
            'template type mismatch' => ['template_type'],
            'template foreign currency' => ['template_currency'],
            'template marked cashbox' => ['template_cashbox'],
            'duplicate shared template' => ['duplicate_template'],
            'duplicate tenant settings' => ['duplicate_settings'],
            'duplicate EGP currency' => ['duplicate_egp_currency'],
        ];
    }

    public function test_down_refuses_destructive_rollback(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback is disabled');

        $this->migration()->down();
    }

    private function createCurrency(string $code): int
    {
        return (int) DB::table('currencies')->insertGetId(['code' => $code]);
    }

    private function createTenants(int $count): array
    {
        $tenantIds = [];
        foreach (range(1, $count) as $number) {
            $tenantIds[] = (int) DB::table('tenants')->insertGetId(['name' => "Tenant {$number}"]);
        }

        return $tenantIds;
    }

    private function insertAccount(
        int $tenantId,
        string $accountNumber,
        string $type,
        int $currencyId,
        bool $cashbox = false,
    ): void {
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => $accountNumber,
            'name' => 'Existing account',
            'type' => $type,
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => false,
            'is_active' => true,
            'is_cashbox' => $cashbox,
            'currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertTemplate(
        string $accountNumber,
        string $name,
        string $type,
        int $currencyId,
        bool $cashbox = false,
    ): void {
        DB::table('account_templates')->insert([
            'acc_no' => $accountNumber,
            'name' => $name,
            'type' => $type,
            'currency_id' => $currencyId,
            'is_cashbox' => $cashbox,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function migration(): object
    {
        return require base_path(
            'database/migrations/2026_12_07_000003_add_standard_tenant_payment_base_accounts.php'
        );
    }
}
