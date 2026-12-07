<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PaymentReportController;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PaymentReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('symbol')->nullable();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->unsignedBigInteger('currency_id')->nullable();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('status');
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->string('payment_method')->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('currency_code')->nullable();
            $table->decimal('amount', 10, 2);
            $table->decimal('base_amount', 10, 2)->nullable();
            $table->decimal('booking_amount', 10, 2)->nullable();
            $table->decimal('booking_amount_rounding_residual', 10, 2)->nullable();
            $table->decimal('applied_base_amount', 10, 2)->nullable();
            $table->decimal('unapplied_base_amount', 10, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->string('status');
            $table->timestamp('succeeded_at')->nullable();
        });
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->decimal('amount', 10, 2);
            $table->decimal('base_amount', 10, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->string('status');
            $table->timestamp('processed_at')->nullable();
        });
        Schema::create('payment_method_accounts', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('payment_account_settings', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('tenant_currency_rates', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('currency_amount', 10, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
        });
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        \Illuminate\Support\Carbon::setTestNow();

        foreach ([
            'payment_refunds',
            'journal_lines',
            'tenant_currency_rates',
            'payment_account_settings',
            'payment_method_accounts',
            'payments',
            'journal_entries',
            'accounts',
            'currencies',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_report_groups_posted_successful_receipts_and_refunds_using_snapshots(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-06 09:00:00');
        [$tenantId, , $egpId, $usdId] = $this->seedTenantAndCurrencies();
        $bankAccountId = $this->account($tenantId, '1201', 'Visa bank');
        $egpAccountId = $this->account($tenantId, '1101', 'Cash drawer');
        $visaEntryId = $this->journal($tenantId, 'posted');
        $cashEntryId = $this->journal($tenantId, 'posted');

        $visaPaymentId = $this->payment($tenantId, $visaEntryId, [
            'payment_method' => 'visa',
            'account_id' => $bankAccountId,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '10.00',
            'base_amount' => '500.00',
            'status' => 'partially_refunded',
        ]);
        $this->payment($tenantId, $cashEntryId, [
            'payment_method' => 'cash',
            'account_id' => $egpAccountId,
            'currency_id' => $egpId,
            'currency_code' => 'EGP',
            'amount' => '200.00',
            'base_amount' => '200.00',
        ]);
        DB::table('payment_refunds')->insert([
            'tenant_id' => $tenantId,
            'payment_id' => $visaPaymentId,
            'journal_entry_id' => $this->journal($tenantId, 'posted'),
            'amount' => '2.00',
            'base_amount' => '100.00',
            'status' => 'succeeded',
            'processed_at' => '2026-12-05 12:00:00',
        ]);
        $refundedPaymentId = $this->payment($tenantId, $this->journal($tenantId, 'posted'), [
            'payment_method' => 'ewallet',
            'account_id' => $bankAccountId,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '4.00',
            'base_amount' => '200.00',
            'status' => 'refunded',
        ]);
        DB::table('payment_refunds')->insert([
            'tenant_id' => $tenantId,
            'payment_id' => $refundedPaymentId,
            'journal_entry_id' => $this->journal($tenantId, 'posted'),
            'amount' => '4.00',
            'base_amount' => '200.00',
            'status' => 'succeeded',
            'processed_at' => '2026-12-05 13:00:00',
        ]);

        // Exclude incomplete legacy snapshots from guessed method/account rows.
        $this->payment($tenantId, $this->journal($tenantId, 'posted'), [
            'payment_method' => null,
            'account_id' => null,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '3.00',
            'base_amount' => null,
        ]);
        // A succeeded receipt without a posted linked journal is unreconciled, not matched.
        $this->payment($tenantId, $this->journal($tenantId, 'draft'), [
            'payment_method' => 'visa',
            'account_id' => $bankAccountId,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '99.00',
            'base_amount' => '5000.00',
        ]);

        $otherTenant = DB::table('tenants')->insertGetId(['name' => 'Other tenant', 'status' => true]);
        $otherAccount = $this->account($otherTenant, '1201', 'Other bank');
        $this->payment($otherTenant, $this->journal($otherTenant, 'posted'), [
            'payment_method' => 'visa',
            'account_id' => $otherAccount,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '100.00',
            'base_amount' => '5000.00',
        ]);

        TenantContext::initialize($tenantId);
        $view = $this->report();
        $data = $view->getData();

        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-06', 'method' => null, 'account_id' => null], $data['filters']);
        $this->assertCount(3, $data['rows']);
        $visa = $data['rows']->firstWhere('payment_method', 'visa');
        $this->assertSame('USD', $visa['currency_code']);
        $this->assertSame('1201 — Visa bank', $visa['account_label']);
        $this->assertSame(10.0, $visa['gross_amount']);
        $this->assertSame(500.0, $visa['gross_egp']);
        $this->assertSame(2.0, $visa['refund_amount']);
        $this->assertSame(100.0, $visa['refund_egp']);
        $this->assertSame(8.0, $visa['net_amount']);
        $this->assertSame(400.0, $visa['net_egp']);
        $this->assertTrue($visa['reconciled']);
        $refunded = $data['rows']->firstWhere('payment_method', 'ewallet');
        $this->assertSame(4.0, $refunded['gross_amount']);
        $this->assertSame(4.0, $refunded['refund_amount']);
        $this->assertSame(0.0, $refunded['net_amount']);
        $this->assertSame(900.0, $data['summary']['gross_egp']);
        $this->assertSame(300.0, $data['summary']['refund_egp']);
        $this->assertSame(600.0, $data['summary']['net_egp']);
        $this->assertSame(2, $data['summary']['unreconciled_count']);
        $this->assertNull($data['summary']['unreconciled_gross_egp']);
        $this->assertSame(2, $data['rows']->where('currency_code', 'USD')->count());
    }

    public function test_successful_legacy_receipt_without_journal_is_unreconciled_not_guessed(): void
    {
        [$tenantId, , , $usdId] = $this->seedTenantAndCurrencies();
        $this->account($tenantId, '1201', 'Bank account');
        $this->payment($tenantId, null, [
            'payment_method' => null,
            'account_id' => null,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '25.00',
            'base_amount' => null,
        ]);
        TenantContext::initialize($tenantId);

        $data = $this->report()->getData();

        $this->assertCount(0, $data['rows']);
        $this->assertSame(0.0, $data['summary']['gross_egp']);
        $this->assertSame(1, $data['summary']['unreconciled_count']);
        $this->assertNull($data['summary']['unreconciled_gross_egp']);
    }

    public function test_successful_processed_refund_without_journal_is_unreconciled(): void
    {
        [$tenantId, , , $usdId] = $this->seedTenantAndCurrencies();
        $accountId = $this->account($tenantId, '1201', 'Visa bank');
        $paymentId = $this->payment($tenantId, $this->journal($tenantId, 'posted'), [
            'payment_method' => 'visa',
            'account_id' => $accountId,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '10.00',
            'base_amount' => '500.00',
            'status' => 'partially_refunded',
        ]);
        DB::table('payment_refunds')->insert([
            'tenant_id' => $tenantId,
            'payment_id' => $paymentId,
            'journal_entry_id' => null,
            'amount' => '2.00',
            'base_amount' => '100.00',
            'status' => 'succeeded',
            'processed_at' => '2026-12-05 12:00:00',
        ]);
        DB::table('payment_refunds')->insert([
            'tenant_id' => $tenantId,
            'payment_id' => $paymentId,
            'journal_entry_id' => null,
            'amount' => '1.00',
            'base_amount' => null,
            'status' => 'succeeded',
            'processed_at' => '2026-12-05 12:30:00',
        ]);
        TenantContext::initialize($tenantId);

        $data = $this->report()->getData();
        $visa = $data['rows']->firstWhere('payment_method', 'visa');

        $this->assertNotNull($visa);
        $this->assertSame(0.0, $visa['refund_amount']);
        $this->assertSame(0.0, $data['summary']['refund_egp']);
        $this->assertSame(2, $data['summary']['unreconciled_count']);
        $this->assertNull($data['summary']['unreconciled_refund_egp']);
    }

    public function test_report_applies_inclusive_dates_and_optional_filters_and_rejects_foreign_accounts(): void
    {
        [$tenantId, , , $usdId] = $this->seedTenantAndCurrencies();
        $accountId = $this->account($tenantId, '1201', 'Visa bank');
        $entryId = $this->journal($tenantId, 'posted');
        $this->payment($tenantId, $entryId, [
            'payment_method' => 'visa',
            'account_id' => $accountId,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '5.00',
            'base_amount' => '250.00',
            'succeeded_at' => '2026-11-30 23:59:59',
        ]);
        $this->payment($tenantId, $entryId, [
            'payment_method' => 'visa',
            'account_id' => $accountId,
            'currency_id' => $usdId,
            'currency_code' => 'USD',
            'amount' => '7.00',
            'base_amount' => '350.00',
            'succeeded_at' => '2026-12-01 00:00:00',
        ]);
        $otherTenant = DB::table('tenants')->insertGetId(['name' => 'Other tenant', 'status' => true]);
        $foreignAccountId = $this->account($otherTenant, '1201', 'Foreign bank');

        TenantContext::initialize($tenantId);
        $view = $this->report([
            'from' => '2026-12-01',
            'to' => '2026-12-01',
            'method' => 'visa',
            'account_id' => $accountId,
        ]);
        $data = $view->getData();

        $this->assertCount(1, $data['rows']);
        $this->assertSame(7.0, $data['rows']->first()['gross_amount']);
        $this->assertSame(350.0, $data['summary']['gross_egp']);
        $this->assertSame($accountId, $data['filters']['account_id']);

        try {
            $this->report([
                'account_id' => $foreignAccountId,
            ]);
            $this->fail('A foreign tenant account filter must fail validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('account_id', $exception->errors());
        }
    }

    public function test_report_validates_date_order_and_route_keeps_admin_and_permission_middleware(): void
    {
        [$tenantId] = $this->seedTenantAndCurrencies();
        TenantContext::initialize($tenantId);

        try {
            $this->report([
                'from' => '2026-12-10',
                'to' => '2026-12-09',
            ]);
            $this->fail('An inverted date range must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('to', $exception->errors());
        }

        $route = Route::getRoutes()->getByName('accounting.payment-report');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('system-permission', $middleware);
        $this->assertContains('accounting-role:admin', $middleware);
    }

    public function test_report_returns_service_unavailable_when_payment_accounting_schema_is_missing(): void
    {
        [$tenantId] = $this->seedTenantAndCurrencies();
        TenantContext::initialize($tenantId);
        Schema::drop('payment_method_accounts');

        try {
            $this->report();
            $this->fail('Missing payment accounting schema must fail with HTTP 503.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertStringContainsString('Split-currency payment accounting is not installed', $exception->getMessage());
        }
    }

    private function seedTenantAndCurrencies(): array
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Payment tenant', 'status' => true]);
        $egpId = DB::table('currencies')->insertGetId(['code' => 'EGP', 'symbol' => 'ج.م']);
        $usdId = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);

        return [$tenantId, null, $egpId, $usdId];
    }

    private function account(int $tenantId, string $number, string $name): int
    {
        return DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => $number,
            'name' => $name,
        ]);
    }

    private function journal(int $tenantId, string $status): int
    {
        return DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'status' => $status,
        ]);
    }

    private function payment(int $tenantId, ?int $journalEntryId, array $attributes): int
    {
        return DB::table('payments')->insertGetId(array_merge([
            'tenant_id' => $tenantId,
            'journal_entry_id' => $journalEntryId,
            'payment_method' => 'visa',
            'account_id' => null,
            'currency_id' => null,
            'currency_code' => null,
            'amount' => '0.00',
            'base_amount' => null,
            'status' => 'succeeded',
            'succeeded_at' => '2026-12-05 12:00:00',
        ], $attributes));
    }

    private function report(array $query = [])
    {
        return app(PaymentReportController::class)->index(
            Request::create('/report', 'GET', $query),
            app(SplitCurrencyPaymentAccountingService::class),
        );
    }
}
