<?php

namespace Tests\Feature;

use App\Models\operations;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OpsLinkedPaymentReceiptTest extends TestCase
{
    private int $tenantId = 41;
    private int $egpId;
    private int $eurId;
    private int $cashAccountId;
    private int $otherCashAccountId;
    private int $advanceAccountId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->decimal('exchange_rate', 15, 6)->default(1);
        });
        Schema::create('tenant_currency_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 15, 6);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->string('type');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_cashbox')->default(false);
        });
        Schema::create('payment_method_accounts', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('payment_account_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_advances_account_id');
        });
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->decimal('base_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('payment_method');
            $table->unsignedBigInteger('currency_id');
            $table->decimal('booking_amount', 15, 2)->nullable();
            $table->decimal('booking_amount_rounding_residual', 15, 8)->nullable();
            $table->decimal('base_amount', 15, 2)->nullable();
            $table->decimal('applied_base_amount', 15, 2)->nullable();
            $table->decimal('unapplied_base_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no');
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
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('currency_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id');
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('id_trip')->nullable();
            $table->unsignedBigInteger('accounting_entry_id')->nullable();
            $table->string('booking_id');
            $table->decimal('totalamount', 15, 2);
            $table->decimal('amount_total', 15, 2);
            $table->decimal('amount_remaining', 15, 2);
        });

        $this->egpId = DB::table('currencies')->insertGetId([
            'code' => 'EGP', 'is_active' => true, 'exchange_rate' => 1,
        ]);
        $this->eurId = DB::table('currencies')->insertGetId([
            'code' => 'EUR', 'is_active' => true, 'exchange_rate' => 50,
        ]);
        DB::table('tenant_currency_rates')->insert([
            'tenant_id' => $this->tenantId,
            'currency_id' => $this->eurId,
            'exchange_rate' => 40.25,
        ]);
        $this->cashAccountId = $this->account($this->eurId, 'أصول', true);
        $this->otherCashAccountId = $this->account($this->eurId, 'أصول', true);
        $this->advanceAccountId = $this->account($this->egpId, 'خصوم', false);
        DB::table('payment_account_settings')->insert([
            'tenant_id' => $this->tenantId,
            'customer_advances_account_id' => $this->advanceAccountId,
        ]);
        DB::table('regions')->insert(['tenant_id' => $this->tenantId, 'name' => 'Cairo', 'is_active' => true]);
        DB::table('trips')->insert(['id' => 1, 'tenant_id' => $this->tenantId, 'region_id' => 1]);
        TenantContext::initialize($this->tenantId);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach ([
            'operations', 'trips', 'regions', 'journal_lines', 'journal_entries',
            'payments', 'payment_refunds', 'payment_account_settings',
            'payment_method_accounts', 'accounts', 'tenant_currency_rates', 'currencies',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_exact_posted_ops_debit_receives_payment_snapshot_without_a_second_pay_entry(): void
    {
        [$operation, $payment, $opsEntryId] = $this->paymentWithOpsDebit($this->cashAccountId, 2.50, 100.63, 2.50);

        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($payment, $operation);

        $stored = DB::table('payments')->where('id', $payment->id)->first();
        $this->assertSame($opsEntryId, (int) $stored->journal_entry_id);
        $this->assertSame(100.63, (float) $stored->base_amount);
        $this->assertSame(100.0, (float) $stored->booking_amount);
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'OPS-'.$operation->id)->count());
        $this->assertSame(0, DB::table('journal_entries')->where('movement_no', 'PAY-'.$payment->id)->count());
    }

    public function test_same_amount_on_wrong_account_or_currency_amount_keeps_independent_pay_receipt(): void
    {
        [$wrongAccountOperation, $wrongAccountPayment] = $this->paymentWithOpsDebit(
            $this->otherCashAccountId,
            2.50,
            100.63,
            2.50,
            $this->cashAccountId,
        );
        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($wrongAccountPayment, $wrongAccountOperation);
        $wrongAccountStored = DB::table('payments')->where('id', $wrongAccountPayment->id)->first();
        $this->assertNotSame(
            (int) $wrongAccountOperation->accounting_entry_id,
            (int) $wrongAccountStored->journal_entry_id,
        );
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'PAY-'.$wrongAccountPayment->id)->count());

        [$wrongCurrencyOperation, $wrongCurrencyPayment] = $this->paymentWithOpsDebit(
            $this->cashAccountId,
            2.50,
            100.63,
            2.49,
        );
        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($wrongCurrencyPayment, $wrongCurrencyOperation);
        $wrongCurrencyStored = DB::table('payments')->where('id', $wrongCurrencyPayment->id)->first();
        $this->assertNotSame(
            (int) $wrongCurrencyOperation->accounting_entry_id,
            (int) $wrongCurrencyStored->journal_entry_id,
        );
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'PAY-'.$wrongCurrencyPayment->id)->count());

        [$wrongRateOperation, $wrongRatePayment] = $this->paymentWithOpsDebit(
            $this->cashAccountId,
            2.50,
            100.63,
            2.50,
            null,
            null,
            null,
            41.0,
        );
        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($wrongRatePayment, $wrongRateOperation);
        $wrongRateStored = DB::table('payments')->where('id', $wrongRatePayment->id)->first();
        $this->assertNotSame(
            (int) $wrongRateOperation->accounting_entry_id,
            (int) $wrongRateStored->journal_entry_id,
        );
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'PAY-'.$wrongRatePayment->id)->count());
    }

    public function test_egp_ops_metadata_must_be_empty_or_fully_match_the_receipt(): void
    {
        $egpCashAccountId = $this->account($this->egpId, 'أصول', true);

        [$exactOperation, $exactPayment, $exactEntryId] = $this->paymentWithOpsDebit(
            $egpCashAccountId,
            5.00,
            5.00,
            5.00,
            null,
            $this->egpId,
        );
        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($exactPayment, $exactOperation);
        $this->assertSame(
            $exactEntryId,
            (int) DB::table('payments')->where('id', $exactPayment->id)->value('journal_entry_id'),
        );

        [$emptyOperation, $emptyPayment, $emptyEntryId] = $this->paymentWithOpsDebit(
            $egpCashAccountId,
            5.00,
            5.00,
            null,
            null,
            $this->egpId,
            null,
            null,
            true,
        );
        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($emptyPayment, $emptyOperation);
        $this->assertSame(
            $emptyEntryId,
            (int) DB::table('payments')->where('id', $emptyPayment->id)->value('journal_entry_id'),
        );

        [$partialOperation, $partialPayment] = $this->paymentWithOpsDebit(
            $egpCashAccountId,
            5.00,
            5.00,
            null,
            null,
            $this->egpId,
            $this->egpId,
            1.0,
        );
        app(SplitCurrencyPaymentAccountingService::class)->postReceipt($partialPayment, $partialOperation);
        $linkedEntryId = (int) DB::table('payments')->where('id', $partialPayment->id)->value('journal_entry_id');
        $this->assertNotSame((int) $partialOperation->accounting_entry_id, $linkedEntryId);
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'PAY-'.$partialPayment->id)->count());
    }

    private function account(int $currencyId, string $type, bool $cashbox): int
    {
        return (int) DB::table('accounts')->insertGetId([
            'tenant_id' => $this->tenantId,
            'currency_id' => $currencyId,
            'type' => $type,
            'is_active' => true,
            'is_cashbox' => $cashbox,
        ]);
    }

    private function paymentWithOpsDebit(
        int $paymentAccountId,
        float $paymentAmount,
        float $baseAmount,
        ?float $opsCurrencyAmount,
        ?int $opsDebitAccountId = null,
        ?int $paymentCurrencyId = null,
        ?int $opsCurrencyId = null,
        ?float $opsRate = null,
        bool $opsMetadataEmpty = false,
    ): array {
        $paymentCurrencyId = $paymentCurrencyId ?? $this->eurId;
        $opsRate = $opsRate ?? ($paymentCurrencyId === $this->egpId ? 1.0 : 40.25);
        $lineCurrencyId = $opsMetadataEmpty ? null : ($opsCurrencyId ?? $paymentCurrencyId);
        $lineCurrencyAmount = $opsMetadataEmpty ? null : $opsCurrencyAmount;
        $lineRate = $opsMetadataEmpty ? null : $opsRate;
        $operationId = DB::table('operations')->insertGetId([
            'tenant_id' => $this->tenantId,
            'id_trip' => 1,
            'booking_id' => 'B-'.$this->freshSuffix(),
            'totalamount' => 100,
            'amount_total' => 100,
            'amount_remaining' => 100,
        ]);
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $this->tenantId,
            'movement_no' => 'OPS-'.$operationId,
            'entry_date' => '2026-12-07',
            'region' => 'Cairo',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('operations')->where('id', $operationId)->update(['accounting_entry_id' => $entryId]);
        DB::table('journal_lines')->insert([
            [
                'tenant_id' => $this->tenantId,
                'entry_id' => $entryId,
                'account_id' => $opsDebitAccountId ?? $paymentAccountId,
                'debit' => $baseAmount,
                'credit' => 0,
                'currency_id' => $lineCurrencyId,
                'currency_amount' => $lineCurrencyAmount,
                'exchange_rate' => $lineRate,
            ],
            [
                'tenant_id' => $this->tenantId,
                'entry_id' => $entryId,
                'account_id' => $this->advanceAccountId,
                'debit' => 0,
                'credit' => $baseAmount,
                'currency_id' => $this->egpId,
                'currency_amount' => $baseAmount,
                'exchange_rate' => 1,
            ],
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $this->tenantId,
            'account_id' => $paymentAccountId,
            'amount' => $paymentAmount,
            'payment_method' => 'cash',
            'currency_id' => $paymentCurrencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $operation = new operations;
        $operation->id = $operationId;
        $operation->id_trip = 1;
        $operation->booking_id = 'B-'.$operationId;
        $operation->accounting_entry_id = $entryId;
        $operation->totalamount = 100;
        $operation->amount_total = 100;
        $operation->amount_remaining = 100;
        $payment = DB::table('payments')->where('id', $paymentId)->first();

        return [$operation, $payment, $entryId];
    }

    private function freshSuffix(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }
}
