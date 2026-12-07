<?php

namespace App\Services;

use App\Models\Currencies;
use App\Models\operations;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Tenant-scoped accounting primitives for one-tender-per-payment processing.
 * The additive payment-accounting migration must be installed before use.
 */
class SplitCurrencyPaymentAccountingService
{
    private const METHODS = ['cash', 'visa', 'ewallet'];

    public function assertReady(): void
    {
        if (! $this->isReady()) {
            abort(503, 'Split-currency payment accounting is not installed. Apply the approved additive schema migration first.');
        }
    }

    public function isAccountingSchemaReady(): bool
    {
        return $this->isReady();
    }

    public function accountSettings(): object
    {
        $this->assertReady();
        $settings = DB::table('payment_account_settings')
            ->where('tenant_id', TenantContext::id())
            ->first();
        abort_unless($settings, 503, 'Payment accounting accounts are not configured for this tenant.');

        return $settings;
    }

    public function activeRate(int $currencyId): float
    {
        $currency = Currencies::query()->where('is_active', true)->findOrFail($currencyId);
        $tenantRate = DB::table('tenant_currency_rates')
            ->where('tenant_id', TenantContext::id())
            ->where('currency_id', $currencyId)
            ->value('exchange_rate');
        $rate = $tenantRate === null ? (float) $currency->exchange_rate : (float) $tenantRate;
        if (! is_finite($rate) || $rate <= 0) {
            throw ValidationException::withMessages(['currency_id' => 'The configured EGP exchange rate is invalid.']);
        }

        return $rate;
    }

    public function bookingAmountFor(
        float $tenderAmount,
        float $tenderRate,
        float $bookingTotalEgp,
        float $bookingTotalNative,
    ): float {
        if (! is_finite($tenderAmount) || ! is_finite($tenderRate)
            || ! is_finite($bookingTotalEgp) || ! is_finite($bookingTotalNative)
            || $tenderAmount <= 0 || $tenderRate <= 0
            || $bookingTotalEgp <= 0 || $bookingTotalNative <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Booking currency conversion data is invalid.',
            ]);
        }

        return round(($tenderAmount * $tenderRate) / ($bookingTotalEgp / $bookingTotalNative), 2);
    }

    public function receiptAllocation(
        float $tenderAmount,
        float $rate,
        float $bookingTotalEgp,
        float $bookingTotalNative,
        float $remainingBookingAmount,
    ): array {
        $baseAmount = round($tenderAmount * $rate, 2);
        $convertedBookingAmount = $this->bookingAmountFor(
            $tenderAmount,
            $rate,
            $bookingTotalEgp,
            $bookingTotalNative,
        );
        $bookingRatio = $bookingTotalEgp / $bookingTotalNative;
        $bookingAmount = min($convertedBookingAmount, max(0, round($remainingBookingAmount, 2)));
        $appliedBaseAmount = $convertedBookingAmount <= $remainingBookingAmount + 0.001
            ? $baseAmount
            : min($baseAmount, round($bookingAmount * $bookingRatio, 2));
        $exactBookingAmount = ($tenderAmount * $rate) / $bookingRatio;

        return [
            'base_amount' => $baseAmount,
            'booking_amount' => $bookingAmount,
            'booking_amount_rounding_residual' => round($exactBookingAmount - $convertedBookingAmount, 8),
            'applied_base_amount' => $appliedBaseAmount,
            'unapplied_base_amount' => round($baseAmount - $appliedBaseAmount, 2),
        ];
    }

    public function mapping(string $method, int $currencyId): object
    {
        if (! in_array($method, self::METHODS, true)) {
            throw ValidationException::withMessages(['payment_method' => 'Unsupported payment method.']);
        }
        $mapping = DB::table('payment_method_accounts')
            ->where('tenant_id', TenantContext::id())
            ->where('payment_method', $method)
            ->where('currency_id', $currencyId)
            ->first();
        if (! $mapping) {
            if (Schema::hasTable('account_payment_methods')) {
                $legacyMapping = DB::table('account_payment_methods')
                    ->where('tenant_id', TenantContext::id())
                    ->where('method_key', $method)
                    ->first();
                if ($legacyMapping) {
                    if (! (bool) ($legacyMapping->is_active ?? false)) {
                        throw ValidationException::withMessages(['payment_method' => 'The configured payment method is inactive.']);
                    }
                    $legacyAccount = DB::table('accounts')
                        ->where('tenant_id', TenantContext::id())
                        ->where('id', $legacyMapping->financial_account_id)
                        ->first();
                    if (! $legacyAccount
                        || ! (bool) ($legacyAccount->is_active ?? false)
                        || (string) $legacyAccount->type !== 'أصول'
                        || ! (bool) ($legacyAccount->is_cashbox ?? false)) {
                        throw ValidationException::withMessages(['payment_method' => 'The configured receiving account is not an active financial asset account.']);
                    }
                    $account = $this->eligiblePaymentMethodAccount((int) $legacyAccount->id, $currencyId);
                    $legacyMapping->account_id = $account->id;
                    $legacyMapping->account = $account;
                    $legacyMapping->payment_method_id = $legacyMapping->id;

                    return $legacyMapping;
                }
            }
            throw ValidationException::withMessages(['payment_method' => 'No active account is configured for this method and currency.']);
        }
        if (! (bool) ($mapping->is_active ?? true)) {
            throw ValidationException::withMessages(['payment_method' => 'The configured payment method is inactive.']);
        }
        $account = $this->eligiblePaymentMethodAccount((int) $mapping->account_id, $currencyId);
        $mapping->account = $account;

        return $mapping;
    }

    public function assertReceiptConfiguration(operations $operation, string $method, int $currencyId): object
    {
        $this->assertReady();
        $mapping = $this->mapping($method, $currencyId);
        $settings = $this->accountSettings();
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $this->eligibleAccount((int) $settings->customer_advances_account_id, $egpId, 'خصوم');
        $regionExists = DB::table('trips')
            ->join('regions', function ($join): void {
                $join->on('regions.id', '=', 'trips.region_id')
                    ->where('regions.tenant_id', '=', TenantContext::id())
                    ->where('regions.is_active', '=', true);
            })
            ->where('trips.tenant_id', TenantContext::id())
            ->where('trips.id', $operation->id_trip)
            ->exists();
        if (! $regionExists) {
            throw ValidationException::withMessages([
                'operation' => 'An active operation region is required before accepting a payment.',
            ]);
        }

        return $mapping;
    }

    public function eligibleAccount(int $accountId, int $currencyId, string $type, bool $requireActive = true): object
    {
        $account = DB::table('accounts')
            ->where('tenant_id', TenantContext::id())
            ->where('id', $accountId)
            ->first();
        if (! $account || ($requireActive && ! (bool) ($account->is_active ?? false)) || (string) $account->type !== $type) {
            throw ValidationException::withMessages(['account_id' => 'Select an active tenant-owned account of the required account type.']);
        }
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $accountCurrency = Schema::hasColumn('accounts', 'currency_id')
            ? $account->currency_id
            : null;
        $currencyMatches = $currencyId === $egpId
            ? ($accountCurrency === null || (int) $accountCurrency === $egpId)
            : (int) $accountCurrency === $currencyId;
        if (! $currencyMatches) {
            throw ValidationException::withMessages(['account_id' => 'Account currency does not match the required currency.']);
        }

        return $account;
    }

    private function eligiblePaymentMethodAccount(int $accountId, int $currencyId): object
    {
        $account = $this->eligibleAccount($accountId, $currencyId, 'أصول');
        if (! (bool) ($account->is_cashbox ?? false)) {
            throw ValidationException::withMessages([
                'account_id' => 'Payment accounts must be active tenant-owned cashbox assets in the tender currency.',
            ]);
        }

        return $account;
    }

    /**
     * Post a successful receipt exactly once, in the same transaction that
     * changes the payment state. Currency amounts are metadata; debit/credit
     * remain EGP base values.
     */
    public function postReceipt(object $payment, operations $operation): void
    {
        $this->assertReady();
        if ($payment->journal_entry_id) {
            return;
        }
        if (! in_array((string) $payment->payment_method, self::METHODS, true)
            || ! $payment->account_id || ! $payment->currency_id) {
            throw ValidationException::withMessages([
                'payment' => 'The payment has no valid immutable tender method and account.',
            ]);
        }
        $asset = $this->eligibleAccount(
            (int) $payment->account_id,
            (int) $payment->currency_id,
            'أصول',
            false,
        );
        $settings = $this->accountSettings();
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $advance = $this->eligibleAccount((int) $settings->customer_advances_account_id, $egpId, 'خصوم');
        $rate = $this->activeRate((int) $payment->currency_id);
        $allocation = $this->receiptAllocation(
            (float) $payment->amount,
            $rate,
            (float) $operation->totalamount,
            (float) $operation->amount_total,
            (float) $operation->amount_remaining,
        );
        if ($allocation['base_amount'] <= 0) {
            throw ValidationException::withMessages(['amount' => 'Booking currency conversion data is invalid.']);
        }
        $entryId = $this->matchingPostedOperationEntry(
            $operation,
            $asset,
            (int) $payment->currency_id,
            (float) $payment->amount,
            $allocation['base_amount'],
            $rate,
            $egpId,
        );
        if ($entryId === null) {
            $entryId = $this->entry("PAY-{$payment->id}", 'Customer advance receipt '.$operation->booking_id, $operation);
            $this->line($entryId, (int) $asset->id, $allocation['base_amount'], 0, (int) $payment->currency_id, (float) $payment->amount, $rate);
            $this->line($entryId, (int) $advance->id, 0, $allocation['base_amount'], $egpId, $allocation['base_amount'], 1);
        }
        DB::table('payments')->where('tenant_id', TenantContext::id())->where('id', $payment->id)->update([
            'account_id' => $asset->id,
            ...$allocation,
            'exchange_rate' => $rate,
            'journal_entry_id' => $entryId,
            'updated_at' => now(),
        ]);
    }

    private function matchingPostedOperationEntry(
        operations $operation,
        object $asset,
        int $currencyId,
        float $currencyAmount,
        float $baseAmount,
        float $exchangeRate,
        int $egpId,
    ): ?int {
        if (! (bool) ($asset->is_cashbox ?? false)) {
            return null;
        }

        $tenantId = (int) TenantContext::id();
        $operationRow = DB::table('operations')
            ->where('tenant_id', $tenantId)
            ->where('id', $operation->id)
            ->first(['accounting_entry_id']);
        if (! $operationRow || ! $operationRow->accounting_entry_id) {
            return null;
        }

        $entry = DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->where('id', $operationRow->accounting_entry_id)
            ->where('movement_no', 'OPS-'.$operation->id)
            ->where('status', 'posted')
            ->first(['id']);
        if (! $entry) {
            return null;
        }

        $matchingLine = DB::table('journal_lines')
            ->where('tenant_id', $tenantId)
            ->where('entry_id', $entry->id)
            ->where('account_id', $asset->id)
            ->where('debit', number_format($baseAmount, 2, '.', ''))
            ->where('credit', '0.00');
        if ($currencyId !== $egpId) {
            $matchingLine->where('currency_id', $currencyId)
                ->where('currency_amount', number_format($currencyAmount, 2, '.', ''))
                ->where('exchange_rate', number_format($exchangeRate, 6, '.', ''));

            return $matchingLine->value('entry_id') ? (int) $entry->id : null;
        }

        foreach ($matchingLine->get(['currency_id', 'currency_amount', 'exchange_rate']) as $line) {
            $metadataIsEmpty = $line->currency_id === null
                && $line->currency_amount === null
                && $line->exchange_rate === null;
            $metadataMatchesEgp = $line->currency_id !== null
                && (int) $line->currency_id === $egpId
                && $line->currency_amount !== null
                && number_format((float) $line->currency_amount, 2, '.', '')
                    === number_format($currencyAmount, 2, '.', '')
                && $line->exchange_rate !== null
                && number_format((float) $line->exchange_rate, 6, '.', '') === '1.000000';
            if ($metadataIsEmpty || $metadataMatchesEgp) {
                return (int) $entry->id;
            }
        }

        return null;
    }

    public function postRefund(object $payment, object $refund, operations $operation): void
    {
        $this->assertReady();
        if (! Schema::hasColumn('payment_refunds', 'base_amount')
            || ! Schema::hasColumn('payment_refunds', 'exchange_rate')
            || ! Schema::hasColumn('payment_refunds', 'journal_entry_id')) {
            abort(503, 'Payment refund accounting is not installed.');
        }
        if ($refund->journal_entry_id) {
            return;
        }
        if (! in_array((string) $payment->payment_method, self::METHODS, true)
            || ! $payment->account_id || ! $payment->currency_id || ! $payment->exchange_rate
            || $payment->base_amount === null || $payment->applied_base_amount === null
            || $payment->unapplied_base_amount === null) {
            throw ValidationException::withMessages([
                'payment' => 'This legacy payment has no immutable tender-account and rate snapshot; it cannot be refunded automatically.',
            ]);
        }

        $asset = $this->eligibleAccount((int) $payment->account_id, (int) $payment->currency_id, 'أصول', false);
        $settings = $this->accountSettings();
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $hasRevenueEntry = DB::table('operations')->where('tenant_id', TenantContext::id())
            ->where('id', $operation->id)->whereNotNull('accounting_entry_id')->exists();
        $advance = $this->eligibleAccount((int) $settings->customer_advances_account_id, $egpId, 'خصوم');
        $rate = $this->activeRate((int) $payment->currency_id);
        $originalBase = round((float) $refund->amount * (float) $payment->exchange_rate, 2);
        $refundBase = round((float) $refund->amount * $rate, 2);
        $difference = round(abs($refundBase - $originalBase), 2);
        $appliedShare = (float) $payment->base_amount > 0
            ? min(1, max(0, (float) $payment->applied_base_amount / (float) $payment->base_amount))
            : 0;
        $previousRefundAmount = (float) DB::table('payment_refunds')
            ->where('tenant_id', TenantContext::id())
            ->where('payment_id', $payment->id)
            ->where('status', 'succeeded')
            ->where('id', '!=', $refund->id)
            ->sum('amount');
        $previousRefundBase = round($previousRefundAmount * (float) $payment->exchange_rate, 2);
        $refundAppliedBase = min(
            $originalBase,
            max(
                0,
                round(($previousRefundBase + $originalBase) * $appliedShare, 2)
                    - round($previousRefundBase * $appliedShare, 2),
            ),
        );
        $refundUnappliedBase = round($originalBase - $refundAppliedBase, 2);
        $entryId = $this->entry("REF-{$refund->id}", 'Customer payment refund '.$operation->booking_id, $operation);
        if ($hasRevenueEntry) {
            if ($refundAppliedBase > 0) {
                $salesReturns = $this->eligibleBaseAccount((int) $settings->sales_returns_account_id, ['إيرادات']);
                $this->line($entryId, (int) $salesReturns->id, $refundAppliedBase, 0, $egpId, $refundAppliedBase, 1);
            }
            if ($refundUnappliedBase > 0) {
                $this->line($entryId, (int) $advance->id, $refundUnappliedBase, 0, $egpId, $refundUnappliedBase, 1);
            }
        } else {
            $this->line($entryId, (int) $advance->id, $originalBase, 0, $egpId, $originalBase, 1);
        }
        $this->line($entryId, (int) $asset->id, 0, $refundBase, (int) $payment->currency_id, (float) $refund->amount, $rate);
        if ($difference > 0) {
            $fxId = (int) ($refundBase > $originalBase ? $settings->fx_loss_account_id : $settings->fx_gain_account_id);
            $fxType = $refundBase > $originalBase ? 'مصروفات' : 'إيرادات';
            $fxAccount = $this->eligibleAccount($fxId, $egpId, $fxType);
            $this->line(
                $entryId,
                (int) $fxAccount->id,
                $refundBase > $originalBase ? $difference : 0,
                $refundBase < $originalBase ? $difference : 0,
                $egpId,
                $difference,
                1,
            );
        }
        DB::table('payment_refunds')->where('tenant_id', TenantContext::id())->where('id', $refund->id)->update([
            'base_amount' => $refundBase,
            'exchange_rate' => $rate,
            'journal_entry_id' => $entryId,
            'updated_at' => now(),
        ]);
    }

    /**
     * Return the balanced debit side for recognizing the stored EGP revenue
     * amount. Only posted, immutable payment receipts can reduce receivables.
     */
    public function revenueRecognitionDebits(
        operations $operation,
        int $receivablesAccountId,
        ?int $legacyPaidAccountId = null,
    ): array
    {
        if (! $this->isReady()) {
            $hasPaymentHistory = Schema::hasTable('payments')
                && DB::table('payments')
                    ->where('tenant_id', TenantContext::id())
                    ->where('operation_id', $operation->id)
                    ->exists();
            if ($hasPaymentHistory) {
                abort(503, 'Payment accounting must be installed and legacy payment activity reconciled before revenue recognition.');
            }
            $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
            $receivables = $this->eligibleAccount($receivablesAccountId, $egpId, 'أصول');
            $paidRatio = (float) $operation->amount_total > 0
                ? min(1, max(0, (float) $operation->amount_paid / (float) $operation->amount_total))
                : 0;
            $legacyPaidAmount = round((float) $operation->totalamount * $paidRatio, 2);
            $legacyPaidAccount = null;
            if ($legacyPaidAmount > 0) {
                if (! $legacyPaidAccountId) {
                    abort(503, 'A legacy payment account is required to recognize previously recorded collections.');
                }
                $legacyPaidAccount = $this->eligibleAccount($legacyPaidAccountId, $egpId, 'أصول');
            }

            return [
                'advance_account_id' => $legacyPaidAccount ? (int) $legacyPaidAccount->id : null,
                'advance_amount' => $legacyPaidAmount,
                'receivables_account_id' => (int) $receivables->id,
                'receivables_amount' => round((float) $operation->totalamount - $legacyPaidAmount, 2),
                'fx_account_id' => null,
                'fx_debit' => 0,
                'fx_credit' => 0,
                'applied_booking_amount' => 0,
            ];
        }
        $this->assertReady();
        $payments = DB::table('payments')
            ->where('tenant_id', TenantContext::id())
            ->where('operation_id', $operation->id)
            ->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])
            ->orderBy('id')
            ->get();
        $appliedBooking = 0.0;
        $advanceCarrying = 0.0;
        foreach ($payments as $payment) {
            if (! $payment->journal_entry_id || $payment->booking_amount === null
                || $payment->base_amount === null || $payment->applied_base_amount === null) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'A successful legacy payment has no immutable receipt journal; reconcile it before recognizing revenue.',
                ]);
            }
            $refundRatio = (float) $payment->amount > 0
                ? min(1, (float) $payment->amount_refunded / (float) $payment->amount)
                : 0;
            $appliedBooking += (float) $payment->booking_amount * (1 - $refundRatio);
            $advanceCarrying += (float) $payment->applied_base_amount * (1 - $refundRatio);
        }
        if (abs((float) $operation->amount_paid - $appliedBooking) > 0.01) {
            throw ValidationException::withMessages([
                'operation_ids' => 'Booking payment totals do not reconcile to immutable payment receipts.',
            ]);
        }

        $appliedBooking = min((float) $operation->amount_total, $appliedBooking);
        $bookingRatio = (float) $operation->amount_total > 0
            ? (float) $operation->totalamount / (float) $operation->amount_total
            : 0;
        if ($bookingRatio <= 0) {
            throw ValidationException::withMessages(['operation_ids' => 'Stored booking currency conversion data is invalid.']);
        }
        $expectedAppliedBase = round($appliedBooking * $bookingRatio, 2);
        $receivable = round(max(0, (float) $operation->totalamount - $expectedAppliedBase), 2);
        $advanceCarrying = round($advanceCarrying, 2);
        $difference = round($advanceCarrying + $receivable - (float) $operation->totalamount, 2);

        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $settings = $this->accountSettings();
        $advance = $this->eligibleAccount((int) $settings->customer_advances_account_id, $egpId, 'خصوم');
        $receivables = $this->eligibleAccount($receivablesAccountId, $egpId, 'أصول');
        $fxAccount = null;
        if (abs($difference) > 0.001) {
            $fxAccount = $difference > 0
                ? $this->eligibleAccount((int) $settings->fx_gain_account_id, $egpId, 'إيرادات')
                : $this->eligibleAccount((int) $settings->fx_loss_account_id, $egpId, 'مصروفات');
        }

        return [
            'advance_account_id' => (int) $advance->id,
            'advance_amount' => $advanceCarrying,
            'receivables_account_id' => (int) $receivables->id,
            'receivables_amount' => $receivable,
            'fx_account_id' => $fxAccount ? (int) $fxAccount->id : null,
            'fx_debit' => $difference < 0 ? abs($difference) : 0,
            'fx_credit' => $difference > 0 ? $difference : 0,
            'applied_booking_amount' => round($appliedBooking, 2),
        ];
    }

    public function settingsForSave(array $ids): array
    {
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $settings = [];
        foreach ([
            'customer_advances_account_id' => 'خصوم',
            'fx_gain_account_id' => 'إيرادات',
            'fx_loss_account_id' => 'مصروفات',
        ] as $field => $type) {
            $settings[$field] = (int) $this->eligibleAccount((int) $ids[$field], $egpId, $type)->id;
        }
        $settings['sales_returns_account_id'] = (int) $this->eligibleBaseAccount(
            (int) $ids['sales_returns_account_id'],
            ['إيرادات'],
        )->id;

        return $settings;
    }

    public function saveMappings(array $mappings, array $settings): void
    {
        $this->assertReady();
        DB::transaction(function () use ($mappings, $settings): void {
            $seen = [];
            $validated = [];
            foreach ($mappings as $row) {
                $method = (string) $row['payment_method'];
                $currencyId = (int) $row['currency_id'];
                $key = $method.':'.$currencyId;
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(['mappings' => 'Each payment method and currency pair may appear only once.']);
                }
                $seen[$key] = true;
                Currencies::query()->where('is_active', true)->findOrFail($currencyId);
                $account = $this->eligiblePaymentMethodAccount((int) $row['account_id'], $currencyId);
                $validated[] = compact('method', 'currencyId', 'account');
            }
            $settings = $this->settingsForSave($settings);
            $existingSettings = DB::table('payment_account_settings')
                ->where('tenant_id', TenantContext::id())
                ->first();
            if ($existingSettings
                && (int) $existingSettings->customer_advances_account_id !== $settings['customer_advances_account_id']
                && DB::table('payments')->where('tenant_id', TenantContext::id())
                    ->whereNotNull('journal_entry_id')->exists()) {
                throw ValidationException::withMessages([
                    'customer_advance_account_id' => 'The customer-advances account cannot change after receipt journals have been posted.',
                ]);
            }
            $clearingAccounts = [];
            foreach ($validated as $row) {
                if (! in_array($row['method'], ['visa', 'ewallet'], true)) {
                    continue;
                }
                $accountId = (int) $row['account']->id;
                if (isset($clearingAccounts[$accountId]) && $clearingAccounts[$accountId] !== $row['method']) {
                    throw ValidationException::withMessages([
                        'mappings' => 'Visa and e-wallet receipts must use separate clearing accounts.',
                    ]);
                }
                $clearingAccounts[$accountId] = $row['method'];
            }
            $tenantId = (int) TenantContext::id();
            DB::table('payment_method_accounts')->where('tenant_id', $tenantId)->delete();
            foreach ($validated as $row) {
                DB::table('payment_method_accounts')->insert([
                    'tenant_id' => $tenantId,
                    'payment_method' => $row['method'],
                    'currency_id' => $row['currencyId'],
                    'account_id' => $row['account']->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('payment_account_settings')->updateOrInsert(
                ['tenant_id' => $tenantId],
                $settings + ['tenant_id' => $tenantId, 'updated_at' => now(), 'created_at' => now()],
            );
            DB::table('audit_log')->insert([
                'tenant_id' => $tenantId,
                'user' => auth()->user()?->name,
                'action' => 'Payment method accounting configuration',
                'details' => 'Tenant payment method mappings and required accounting accounts updated.',
                'at' => now(),
            ]);
        });
    }

    /**
     * Record and account a staff collection as an all-or-nothing batch.
     * The caller must pass an operation already scoped to staff region access.
     */
    public function collectStaffBatch(operations $operation, array $tenders, string $idempotencyKey): array
    {
        $this->assertReady();
        if (! Schema::hasTable('payment_batches')) {
            abort(503, 'Atomic payment batches are not installed.');
        }
        $tenantId = (int) TenantContext::id();
        $keyHash = hash_hmac('sha256', $idempotencyKey, (string) config('app.key'));
        $canonical = array_map(fn (array $tender): array => [
            'payment_method' => (string) $tender['payment_method'],
            'currency_id' => (int) $tender['currency_id'],
            'amount' => number_format((float) $tender['amount'], 2, '.', ''),
        ], $tenders);
        $requestHash = hash('sha256', json_encode([
            'operation_id' => (int) $operation->id,
            'tenders' => $canonical,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($operation, $canonical, $tenantId, $keyHash, $requestHash): array {
            $lockedOperation = operations::query()->where('tenant_id', $tenantId)
                ->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $batch = DB::table('payment_batches')->where('tenant_id', $tenantId)
                ->where('idempotency_key_hash', $keyHash)->lockForUpdate()->first();
            if ($batch) {
                if (! hash_equals((string) $batch->request_hash, $requestHash)) {
                    throw ValidationException::withMessages(['Idempotency-Key' => 'This key was already used for a different payment batch.']);
                }

                return [
                    'batch_id' => (int) $batch->id,
                    'payments' => DB::table('payments')->where('tenant_id', $tenantId)
                        ->where('batch_id', $batch->id)->orderBy('id')
                        ->get(['id', 'status', 'payment_method', 'currency_id', 'amount', 'currency_code', 'booking_amount', 'unapplied_base_amount']),
                    'replayed' => true,
                ];
            }
            if (! in_array((string) $lockedOperation->booking_status, ['pending', 'confirmed', 'paid'], true)) {
                throw ValidationException::withMessages(['operation' => 'This booking cannot accept a payment.']);
            }

            $totalBookingAmount = 0.0;
            $rates = [];
            foreach ($canonical as $tender) {
                $this->mapping($tender['payment_method'], $tender['currency_id']);
                $rate = $this->activeRate($tender['currency_id']);
                $rates[] = $rate;
                $totalBookingAmount += $this->bookingAmountFor(
                    (float) $tender['amount'],
                    $rate,
                    (float) $lockedOperation->totalamount,
                    (float) $lockedOperation->amount_total,
                );
            }
            $totalBookingAmount = round($totalBookingAmount, 2);
            if ($totalBookingAmount <= 0) {
                throw ValidationException::withMessages([
                    'tenders' => __('تعذر احتساب إجمالي الدفعات. تحقق من المبالغ وأسعار الصرف ثم أعد المحاولة.'),
                ]);
            }
            $remainingBookingAmount = round(max(0, (float) $lockedOperation->amount_remaining), 2);
            if ($totalBookingAmount > $remainingBookingAmount + 0.001) {
                $bookingCurrencyCode = Currencies::query()
                    ->whereKey($lockedOperation->id_currency)
                    ->value('code') ?: 'EGP';

                throw ValidationException::withMessages([
                    'tenders' => __('إجمالي الدفعات بعد تحويل العملات: :converted :currency. المتبقي على الحجز: :remaining :currency. الزيادة: :excess :currency. قلّل مبالغ دفعة واحدة أو أكثر بمقدار الزيادة على الأقل ثم أعد المحاولة.', [
                        'converted' => number_format($totalBookingAmount, 2),
                        'currency' => $bookingCurrencyCode,
                        'remaining' => number_format($remainingBookingAmount, 2),
                        'excess' => number_format(round($totalBookingAmount - $remainingBookingAmount, 2), 2),
                    ]),
                ]);
            }

            $batchId = DB::table('payment_batches')->insertGetId([
                'tenant_id' => $tenantId,
                'operation_id' => $lockedOperation->id,
                'idempotency_key_hash' => $keyHash,
                'request_hash' => $requestHash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $paymentIds = [];
            foreach ($canonical as $index => $tender) {
                $currency = Currencies::query()->where('is_active', true)->findOrFail($tender['currency_id']);
                $mapping = $this->mapping($tender['payment_method'], $tender['currency_id']);
                $baseAmount = round((float) $tender['amount'] * $rates[$index], 2);
                $bookingAmount = $this->bookingAmountFor(
                    (float) $tender['amount'],
                    $rates[$index],
                    (float) $lockedOperation->totalamount,
                    (float) $lockedOperation->amount_total,
                );
                $bookingResidual = round(
                    ((float) $tender['amount'] * $rates[$index])
                    / ((float) $lockedOperation->totalamount / (float) $lockedOperation->amount_total)
                    - $bookingAmount,
                    8,
                );
                $baseAmount = round((float) $tender['amount'] * $rates[$index], 2);
                $appliedBaseAmount = min(
                    $baseAmount,
                    round($bookingAmount * ((float) $lockedOperation->totalamount / (float) $lockedOperation->amount_total), 2),
                );
                $paymentId = DB::table('payments')->insertGetId([
                    'tenant_id' => $tenantId,
                    'operation_id' => $lockedOperation->id,
                    'provider' => 'manual',
                    'payment_method' => $tender['payment_method'],
                    'currency_id' => $tender['currency_id'],
                    'account_id' => $mapping->account_id,
                    'amount' => $tender['amount'],
                    'amount_refunded' => 0,
                    'currency_code' => $currency->code,
                    'booking_amount' => $bookingAmount,
                    'booking_amount_rounding_residual' => $bookingResidual,
                    'base_amount' => $baseAmount,
                    'applied_base_amount' => $appliedBaseAmount,
                    'unapplied_base_amount' => round($baseAmount - $appliedBaseAmount, 2),
                    'exchange_rate' => $rates[$index],
                    'batch_id' => $batchId,
                    'status' => 'succeeded',
                    'transaction_reference' => 'STAFF-'.$batchId.'-'.($index + 1),
                    'idempotency_key_hash' => hash_hmac('sha256', $keyHash.':'.$index, (string) config('app.key')),
                    'succeeded_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $payment = DB::table('payments')->where('tenant_id', $tenantId)->where('id', $paymentId)->first();
                $this->postReceipt($payment, $lockedOperation);
                $paymentIds[] = $paymentId;
            }

            $paid = round((float) $lockedOperation->amount_paid + $totalBookingAmount, 2);
            $remaining = round(max(0, (float) $lockedOperation->amount_total - $paid), 2);
            $status = $remaining <= 0.001 ? 'paid' : 'partial';
            $lockedOperation->forceFill([
                'amount_paid' => $paid,
                'amount_remaining' => $remaining,
                'status_payment' => $status,
            ])->save();
            DB::table('payment_batches')->where('tenant_id', $tenantId)->where('id', $batchId)->update([
                'status' => 'succeeded',
                'response_status' => 201,
                'response_body' => json_encode(['payment_ids' => $paymentIds], JSON_THROW_ON_ERROR),
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('audit_log')->insert([
                'tenant_id' => $tenantId,
                'user' => auth()->user()?->name,
                'action' => 'Staff payment collection',
                'details' => 'Booking '.$lockedOperation->booking_id.' received a tender batch.',
                'at' => now(),
            ]);

            return [
                'batch_id' => $batchId,
                'payments' => DB::table('payments')->where('tenant_id', $tenantId)->whereIn('id', $paymentIds)->orderBy('id')
                    ->get(['id', 'status', 'payment_method', 'currency_id', 'amount', 'currency_code', 'booking_amount', 'unapplied_base_amount']),
                'replayed' => false,
            ];
            });
        } catch (QueryException $exception) {
            if (! in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }
            $batch = DB::table('payment_batches')->where('tenant_id', $tenantId)
                ->where('idempotency_key_hash', $keyHash)->first();
            if (! $batch) {
                throw $exception;
            }
            if (! hash_equals((string) $batch->request_hash, $requestHash)) {
                throw ValidationException::withMessages([
                    'Idempotency-Key' => 'This key was already used for a different payment batch.',
                ]);
            }

            return [
                'batch_id' => (int) $batch->id,
                'payments' => DB::table('payments')->where('tenant_id', $tenantId)
                    ->where('batch_id', $batch->id)->orderBy('id')
                    ->get(['id', 'status', 'payment_method', 'currency_id', 'amount', 'currency_code', 'booking_amount', 'unapplied_base_amount']),
                'replayed' => true,
            ];
        }
    }

    private function entry(string $movement, string $description, operations $operation): int
    {
        $region = DB::table('trips')
            ->join('regions', function ($join): void {
                $join->on('regions.id', '=', 'trips.region_id')
                    ->where('regions.tenant_id', '=', TenantContext::id())
                    ->where('regions.is_active', '=', true);
            })
            ->where('trips.tenant_id', TenantContext::id())
            ->where('trips.id', $operation->id_trip)
            ->value('regions.name');
        if (! $region) {
            throw ValidationException::withMessages(['region' => 'An active tenant region is required to post payment accounting.']);
        }

        return DB::table('journal_entries')->insertGetId([
            'tenant_id' => TenantContext::id(),
            'movement_no' => $movement,
            'entry_date' => now()->toDateString(),
            'description' => $description,
            'region' => $region,
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function line(int $entryId, int $accountId, float $debit, float $credit, int $currencyId, float $currencyAmount, float $rate): void
    {
        DB::table('journal_lines')->insert([
            'tenant_id' => TenantContext::id(),
            'entry_id' => $entryId,
            'account_id' => $accountId,
            'debit' => $debit,
            'credit' => $credit,
            'currency_id' => $currencyId,
            'currency_amount' => $currencyAmount,
            'exchange_rate' => $rate,
        ]);
    }

    private function eligibleBaseAccount(int $accountId, array $types): object
    {
        $account = DB::table('accounts')->where('tenant_id', TenantContext::id())
            ->where('id', $accountId)->first();
        if (! $account || ! in_array((string) $account->type, $types, true)) {
            throw ValidationException::withMessages([
                'sales_return_account_id' => 'Select an eligible tenant-owned sales-return revenue account.',
            ]);
        }
        $egpId = (int) DB::table('currencies')->where('code', 'EGP')->value('id');

        return $this->eligibleAccount($accountId, $egpId, (string) $account->type);
    }

    private function isReady(): bool
    {
        $requiredTables = [
            'payment_method_accounts',
            'payment_account_settings',
            'payment_refunds',
            'tenant_currency_rates',
            'payments',
            'journal_lines',
            'accounts',
        ];
        $requiredPaymentColumns = [
            'payment_method', 'currency_id', 'account_id', 'booking_amount',
            'booking_amount_rounding_residual', 'base_amount', 'applied_base_amount',
            'unapplied_base_amount', 'exchange_rate', 'journal_entry_id',
        ];
        $requiredJournalColumns = ['currency_id', 'currency_amount', 'exchange_rate'];
        $requiredRefundColumns = ['base_amount', 'exchange_rate', 'journal_entry_id'];

        return ! array_filter($requiredTables, fn (string $table): bool => ! Schema::hasTable($table))
            && ! array_filter($requiredPaymentColumns, fn (string $column): bool => ! Schema::hasColumn('payments', $column))
            && ! array_filter($requiredJournalColumns, fn (string $column): bool => ! Schema::hasColumn('journal_lines', $column))
            && ! array_filter($requiredRefundColumns, fn (string $column): bool => ! Schema::hasColumn('payment_refunds', $column))
            && Schema::hasColumn('accounts', 'currency_id');
    }
}
