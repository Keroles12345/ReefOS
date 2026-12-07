<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PaymentMethodsController;
use App\Models\User;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class PaymentMethodsControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_cashbox')->default(false);
        });
        Schema::create('payment_method_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('payment_method');
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('account_id');
        });
        Schema::create('payment_account_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_advances_account_id')->nullable();
            $table->unsignedBigInteger('sales_returns_account_id')->nullable();
            $table->unsignedBigInteger('fx_gain_account_id')->nullable();
            $table->unsignedBigInteger('fx_loss_account_id')->nullable();
        });
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        Auth::guard('web')->logout();
        foreach ([
            'payment_account_settings',
            'payment_method_accounts',
            'accounts',
            'currencies',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_mapping_account_options_are_active_tenant_cashboxes_with_matching_currency(): void
    {
        $egpId = DB::table('currencies')->insertGetId([
            'name' => 'Egyptian Pound',
            'code' => 'EGP',
            'is_active' => true,
        ]);
        $eurId = DB::table('currencies')->insertGetId([
            'name' => 'Euro',
            'code' => 'EUR',
            'is_active' => true,
        ]);
        $gbpId = DB::table('currencies')->insertGetId([
            'name' => 'British Pound',
            'code' => 'GBP',
            'is_active' => true,
        ]);
        $inactiveCurrencyId = DB::table('currencies')->insertGetId([
            'name' => 'Japanese Yen',
            'code' => 'JPY',
            'is_active' => false,
        ]);

        $tenantId = 21;
        $egpCashbox = $this->account($tenantId, '1101', 'أصول', $egpId, true);
        $legacyEgpCashbox = $this->account($tenantId, '1102', 'أصول', null, true);
        $eurCashbox = $this->account($tenantId, '1104', 'أصول', $eurId, true);
        $gbpCashbox = $this->account($tenantId, '1105', 'أصول', $gbpId, true);
        $this->account($tenantId, '1106', 'أصول', $inactiveCurrencyId, true);
        $this->account($tenantId, '1201', 'أصول', $egpId, false);
        $this->account($tenantId, '1105', 'أصول', $egpId, true, false);
        $this->account($tenantId + 1, '1101', 'أصول', $egpId, true);
        $baseLiabilityAccount = $this->account($tenantId, '2101', 'خصوم', $egpId, false);

        TenantContext::initialize($tenantId);
        Auth::guard('web')->setUser(new User([
            'role' => 'admin',
            'is_super_admin' => true,
            'tenant_id' => $tenantId,
        ]));

        $payments = Mockery::mock(SplitCurrencyPaymentAccountingService::class);
        $payments->shouldReceive('assertReady')->once();

        $response = app(PaymentMethodsController::class)->index($payments);
        $accounts = collect($response->getData()['accounts']);
        $paymentAccountsByCurrency = $response->getData()['paymentAccountsByCurrency'];

        self::assertEqualsCanonicalizing(
            [$egpCashbox, $legacyEgpCashbox, $eurCashbox, $gbpCashbox, $baseLiabilityAccount],
            $accounts->pluck('id')->all(),
        );
        self::assertEqualsCanonicalizing(
            [$egpCashbox, $legacyEgpCashbox],
            $paymentAccountsByCurrency->get($egpId)->pluck('id')->all(),
        );
        self::assertEqualsCanonicalizing(
            [$eurCashbox],
            $paymentAccountsByCurrency->get($eurId)->pluck('id')->all(),
        );
        self::assertEqualsCanonicalizing(
            [$gbpCashbox],
            $paymentAccountsByCurrency->get($gbpId)->pluck('id')->all(),
        );
        self::assertNull($paymentAccountsByCurrency->get($inactiveCurrencyId));
    }

    public function test_standard_base_accounts_are_available_only_for_the_active_tenant_in_egp(): void
    {
        $egpId = DB::table('currencies')->insertGetId([
            'name' => 'Egyptian Pound',
            'code' => 'EGP',
            'is_active' => true,
        ]);
        $usdId = DB::table('currencies')->insertGetId([
            'name' => 'US Dollar',
            'code' => 'USD',
            'is_active' => true,
        ]);

        $tenantId = 31;
        $customerAdvances = $this->account($tenantId, '2103', 'خصوم', $egpId, false);
        $salesReturns = $this->account($tenantId, '4105', 'إيرادات', $egpId, false);
        $fxGain = $this->account($tenantId, '4106', 'إيرادات', $egpId, false);
        $fxLoss = $this->account($tenantId, '5115', 'مصروفات', $egpId, false);
        $wrongCurrency = $this->account($tenantId, '2103', 'خصوم', $usdId, false);
        $otherTenant = $this->account($tenantId + 1, '4105', 'إيرادات', $egpId, false);

        TenantContext::initialize($tenantId);
        Auth::guard('web')->setUser(new User([
            'role' => 'admin',
            'is_super_admin' => true,
            'tenant_id' => $tenantId,
        ]));

        $payments = Mockery::mock(SplitCurrencyPaymentAccountingService::class);
        $payments->shouldReceive('assertReady')->once();

        $response = app(PaymentMethodsController::class)->index($payments);
        $accounts = collect($response->getData()['accounts']);

        self::assertEqualsCanonicalizing(
            [$customerAdvances, $salesReturns, $fxGain, $fxLoss],
            $accounts->whereIn('acc_no', ['2103', '4105', '4106', '5115'])->pluck('id')->all(),
        );
        self::assertNotContains($wrongCurrency, $accounts->pluck('id')->all());
        self::assertNotContains($otherTenant, $accounts->pluck('id')->all());
    }

    private function account(
        int $tenantId,
        string $number,
        string $type,
        ?int $currencyId,
        bool $cashbox,
        bool $active = true,
    ): int {
        return DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => $number,
            'name' => 'Test account '.$number,
            'type' => $type,
            'currency_id' => $currencyId,
            'is_active' => $active,
            'is_cashbox' => $cashbox,
        ]);
    }
}
