<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class EgpPaymentAccountsMigrationTest extends TestCase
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
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_cashbox')->default(false);
            $table->foreignId('currency_id')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'acc_no']);
        });
        Schema::create('account_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('acc_no')->unique();
            $table->string('name');
            $table->string('type');
            $table->foreignId('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->timestamps();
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
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('account_id');
            $table->string('payment_method');
            $table->foreignId('currency_id');
            $table->decimal('amount', 15, 2);
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('status');
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entry_id');
            $table->foreignId('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'journal_lines',
            'journal_entries',
            'payments',
            'payment_method_accounts',
            'account_templates',
            'accounts',
            'currencies',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_migration_creates_accounts_and_remaps_only_egp_visa_and_ewallet_for_each_tenant(): void
    {
        $currencies = $this->createCurrencies();
        $tenantIds = [
            DB::table('tenants')->insertGetId(['name' => 'Tenant A']),
            DB::table('tenants')->insertGetId(['name' => 'Tenant B']),
        ];
        $bankIds = [];

        foreach ($tenantIds as $index => $tenantId) {
            foreach (['1102' => 'البنك الأهلي', '1103' => 'بنك مصر'] as $number => $name) {
                $bankIds[$tenantId][$number] = DB::table('accounts')->insertGetId([
                    'tenant_id' => $tenantId,
                    'acc_no' => $number,
                    'name' => $name.' '.$index,
                    'type' => 'أصول',
                    'opening_balance' => 1200 + $index,
                    'budget' => 8000 + $index,
                    'is_system' => false,
                    'is_cashbox' => false,
                    'currency_id' => $currencies['EGP'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $existingCard = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantIds[0],
            'acc_no' => '1113',
            'name' => 'Tenant A custom card account',
            'type' => 'أصول',
            'opening_balance' => 425.50,
            'budget' => 9100,
            'is_system' => true,
            'is_active' => true,
            'is_cashbox' => true,
            'currency_id' => $currencies['EGP'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $existingWallet = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantIds[1],
            'acc_no' => '1114',
            'name' => 'Tenant B custom wallet account',
            'type' => 'أصول',
            'opening_balance' => 75,
            'budget' => 3600,
            'is_system' => true,
            'is_active' => true,
            'is_cashbox' => true,
            'currency_id' => $currencies['EGP'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->insertMapping($tenantIds[0], 'visa', $currencies['EGP'], $bankIds[$tenantIds[0]]['1102'], false);
        $this->insertMapping($tenantIds[1], 'ewallet', $currencies['EGP'], $bankIds[$tenantIds[1]]['1103'], false);
        $otherCurrencyMapping = $this->insertMapping(
            $tenantIds[0],
            'visa',
            $currencies['USD'],
            $bankIds[$tenantIds[0]]['1102'],
            false,
        );
        $otherMethodMapping = $this->insertMapping(
            $tenantIds[0],
            'cash',
            $currencies['EGP'],
            $bankIds[$tenantIds[0]]['1102'],
            false,
        );

        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $tenantIds[0],
            'account_id' => $bankIds[$tenantIds[0]]['1102'],
            'payment_method' => 'visa',
            'currency_id' => $currencies['EGP'],
            'amount' => 320,
        ]);
        $journalId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantIds[0],
            'status' => 'posted',
        ]);
        $journalLineId = DB::table('journal_lines')->insertGetId([
            'entry_id' => $journalId,
            'account_id' => $bankIds[$tenantIds[0]]['1102'],
            'debit' => 320,
            'credit' => 0,
        ]);

        $bankSnapshots = DB::table('accounts')
            ->whereIn('id', array_merge(...array_values($bankIds)))
            ->orderBy('id')
            ->get()
            ->toArray();
        $existingAccountSnapshots = DB::table('accounts')
            ->whereIn('id', [$existingCard, $existingWallet])
            ->orderBy('id')
            ->get()
            ->toArray();
        $paymentSnapshot = DB::table('payments')->where('id', $paymentId)->first();
        $journalSnapshot = DB::table('journal_entries')->where('id', $journalId)->first();
        $journalLineSnapshot = DB::table('journal_lines')->where('id', $journalLineId)->first();
        $otherMappings = DB::table('payment_method_accounts')
            ->whereIn('id', [$otherCurrencyMapping, $otherMethodMapping])
            ->orderBy('id')
            ->get()
            ->toArray();

        $this->migration()->up();

        foreach ($tenantIds as $tenantId) {
            $cardAccount = DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1113')->first();
            $walletAccount = DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1114')->first();
            self::assertNotNull($cardAccount);
            self::assertNotNull($walletAccount);
            if ($tenantId === $tenantIds[0]) {
                self::assertSame($currencies['EGP'], (int) $cardAccount->currency_id);
            } else {
                self::assertSame($currencies['EGP'], (int) $cardAccount->currency_id);
            }
            self::assertSame($currencies['EGP'], (int) $walletAccount->currency_id);
            self::assertSame('أصول', $cardAccount->type);
            self::assertSame('أصول', $walletAccount->type);
            self::assertSame(1, (int) $cardAccount->is_active);
            self::assertSame(1, (int) $walletAccount->is_active);
            self::assertSame(1, (int) $cardAccount->is_cashbox);
            self::assertSame(1, (int) $walletAccount->is_cashbox);

            $visa = DB::table('payment_method_accounts')
                ->where('tenant_id', $tenantId)->where('payment_method', 'visa')->where('currency_id', $currencies['EGP'])
                ->first();
            $wallet = DB::table('payment_method_accounts')
                ->where('tenant_id', $tenantId)->where('payment_method', 'ewallet')->where('currency_id', $currencies['EGP'])
                ->first();
            self::assertSame((int) $cardAccount->id, (int) $visa->account_id);
            self::assertSame((int) $walletAccount->id, (int) $wallet->account_id);
            self::assertSame(1, (int) $visa->is_active);
            self::assertSame(1, (int) $wallet->is_active);
        }

        self::assertSame($existingCard, (int) DB::table('accounts')->where('id', $existingCard)->value('id'));
        self::assertSame($existingWallet, (int) DB::table('accounts')->where('id', $existingWallet)->value('id'));
        self::assertEquals($existingAccountSnapshots, DB::table('accounts')
            ->whereIn('id', [$existingCard, $existingWallet])->orderBy('id')->get()->toArray());
        self::assertEquals($bankSnapshots, DB::table('accounts')
            ->whereIn('id', array_merge(...array_values($bankIds)))->orderBy('id')->get()->toArray());
        self::assertEquals($paymentSnapshot, DB::table('payments')->where('id', $paymentId)->first());
        self::assertEquals($journalSnapshot, DB::table('journal_entries')->where('id', $journalId)->first());
        self::assertEquals($journalLineSnapshot, DB::table('journal_lines')->where('id', $journalLineId)->first());
        self::assertEquals($otherMappings, DB::table('payment_method_accounts')
            ->whereIn('id', [$otherCurrencyMapping, $otherMethodMapping])->orderBy('id')->get()->toArray());

        foreach (['1113' => 'بطاقات بنكية — EGP', '1114' => 'محفظة إلكترونية — EGP'] as $number => $name) {
            $template = DB::table('account_templates')->where('acc_no', $number)->first();
            self::assertNotNull($template);
            self::assertSame($name, $template->name);
            self::assertSame($currencies['EGP'], (int) $template->currency_id);
            self::assertSame('أصول', $template->type);
            self::assertSame(1, (int) $template->is_cashbox);
        }
    }

    public function test_migration_is_idempotent(): void
    {
        $currencies = $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Repeat Tenant']);

        $this->migration()->up();
        $accountsBefore = DB::table('accounts')->orderBy('id')->get()->toArray();
        $templatesBefore = DB::table('account_templates')->orderBy('id')->get()->toArray();
        $mappingsBefore = DB::table('payment_method_accounts')->orderBy('id')->get()->toArray();

        $this->migration()->up();

        self::assertEquals($accountsBefore, DB::table('accounts')->orderBy('id')->get()->toArray());
        self::assertEquals($templatesBefore, DB::table('account_templates')->orderBy('id')->get()->toArray());
        self::assertEquals($mappingsBefore, DB::table('payment_method_accounts')->orderBy('id')->get()->toArray());
        self::assertSame(2, DB::table('accounts')->where('tenant_id', $tenantId)->count());
    }

    public function test_migration_rerun_preserves_customized_payment_mapping(): void
    {
        $currencies = $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Customized Mapping Tenant']);
        $customAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1199',
            'name' => 'Customized EGP card account',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => false,
            'is_active' => true,
            'is_cashbox' => false,
            'currency_id' => $currencies['EGP'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->where('payment_method', 'visa')
            ->where('currency_id', $currencies['EGP'])
            ->update([
                'account_id' => $customAccountId,
                'is_active' => false,
                'updated_at' => now(),
            ]);

        $this->migration()->up();

        $mapping = DB::table('payment_method_accounts')
            ->where('tenant_id', $tenantId)
            ->where('payment_method', 'visa')
            ->where('currency_id', $currencies['EGP'])
            ->first();
        self::assertNotNull($mapping);
        self::assertSame($customAccountId, (int) $mapping->account_id);
        self::assertSame(0, (int) $mapping->is_active);
    }

    public function test_migration_refuses_rollback(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback is disabled');

        $this->migration()->down();
    }

    public function test_currency_conflict_refuses_migration_before_any_mutation(): void
    {
        $currencies = $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Conflicting Tenant']);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1113',
            'name' => 'Existing foreign account',
            'type' => 'أصول',
            'opening_balance' => 500,
            'budget' => 900,
            'is_system' => true,
            'is_active' => true,
            'is_cashbox' => false,
            'currency_id' => $currencies['USD'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $existingMapping = $this->insertMapping(
            $tenantId,
            'visa',
            $currencies['EGP'],
            1,
            false,
        );
        $accountBefore = DB::table('accounts')->where('tenant_id', $tenantId)->first();
        $mappingBefore = DB::table('payment_method_accounts')->where('id', $existingMapping)->first();

        try {
            $this->migration()->up();
            self::fail('Expected migration to reject an existing account with a foreign currency.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('conflicting currency', $exception->getMessage());
        }

        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('account_templates')->count());
        self::assertEquals($accountBefore, DB::table('accounts')->where('tenant_id', $tenantId)->first());
        self::assertEquals($mappingBefore, DB::table('payment_method_accounts')->where('id', $existingMapping)->first());
    }

    public function test_migration_refuses_to_repurpose_an_existing_custom_asset_account(): void
    {
        $currencies = $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Custom Account Tenant']);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1113',
            'name' => 'Manual EGP bank',
            'type' => 'أصول',
            'opening_balance' => 500,
            'budget' => 900,
            'is_system' => false,
            'is_active' => true,
            'is_cashbox' => false,
            'currency_id' => $currencies['EGP'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $accountBefore = DB::table('accounts')->where('tenant_id', $tenantId)->first();

        try {
            $this->migration()->up();
            self::fail('Expected migration to refuse repurposing a manually created account.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not a standard system account', $exception->getMessage());
        }

        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('account_templates')->count());
        self::assertEquals($accountBefore, DB::table('accounts')->where('tenant_id', $tenantId)->first());
        self::assertSame(0, DB::table('payment_method_accounts')->count());
    }

    public function test_migration_refuses_to_repurpose_an_existing_account_template_name(): void
    {
        $currencies = $this->createCurrencies();
        DB::table('account_templates')->insert([
            [
                'acc_no' => '1113',
                'name' => 'EGP bank',
                'type' => 'أصول',
                'currency_id' => $currencies['EGP'],
                'is_cashbox' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'acc_no' => '1114',
                'name' => 'محفظة إلكترونية — EGP',
                'type' => 'أصول',
                'currency_id' => $currencies['EGP'],
                'is_cashbox' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        try {
            $this->migration()->up();
            self::fail('Expected migration to reject an account template with a different name.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('conflicting name', $exception->getMessage());
        }

        self::assertSame(2, DB::table('account_templates')->count());
        self::assertSame(0, DB::table('accounts')->count());
        self::assertSame(0, DB::table('payment_method_accounts')->count());
    }

    public function test_account_type_conflict_refuses_migration(): void
    {
        $this->createCurrencies();
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Invalid Type Tenant']);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1114',
            'name' => 'Existing liability account',
            'type' => 'خصوم',
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => true,
            'is_active' => true,
            'is_cashbox' => false,
            'currency_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->migration()->up();
            self::fail('Expected migration to reject a non-asset account.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('is not an asset', $exception->getMessage());
        }

        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('account_templates')->count());
        self::assertSame(0, DB::table('payment_method_accounts')->count());
    }

    private function createCurrencies(): array
    {
        $ids = [];
        foreach (['EGP', 'USD'] as $code) {
            $ids[$code] = DB::table('currencies')->insertGetId(['code' => $code]);
        }

        return $ids;
    }

    private function insertMapping(int $tenantId, string $method, int $currencyId, int $accountId, bool $active): int
    {
        return DB::table('payment_method_accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'payment_method' => $method,
            'currency_id' => $currencyId,
            'account_id' => $accountId,
            'is_active' => $active,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_06_000002_add_egp_payment_accounts_and_mappings.php');
    }
}
