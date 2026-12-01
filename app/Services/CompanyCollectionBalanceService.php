<?php

namespace App\Services;

use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CompanyCollectionBalanceService
{
    public function forCompany(int $companyId): array
    {
        $tenantId = TenantContext::id();
        if (! $tenantId) {
            return $this->unavailable('تعذر تحديد مستأجر الحساب.');
        }

        if (! $this->schemaReady()) {
            return $this->unavailable('يلزم تطبيق ترحيلات سجل التحصيل وحسابات الصندوق أولاً.');
        }

        if (! DB::table('companies')->where('tenant_id', $tenantId)->where('id', $companyId)->exists()) {
            return $this->unavailable('الشركة غير موجودة في هذا المستأجر.');
        }

        $egpCurrencies = DB::table('currencies')->where('code', 'EGP')->get(['id']);
        $receivableAccounts = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1201')
            ->where('type', 'أصول')
            ->where('is_active', true)
            ->get(['id']);

        if ($egpCurrencies->count() !== 1 || $receivableAccounts->count() !== 1) {
            return $this->unavailable('تعذر التحقق من عملة EGP أو حساب العملاء 1201 داخل هذا المستأجر.');
        }

        $currencyId = (int) $egpCurrencies->first()->id;
        $receivableId = (int) $receivableAccounts->first()->id;
        $lineTotals = $this->journalLineTotals($receivableId, $tenantId);
        $paymentTotals = $this->paymentTotals($tenantId);
        $refundCounts = $this->refundCounts($tenantId);

        $operations = DB::table('operations as operation')
            ->leftJoin('currencies as currency', 'currency.id', '=', 'operation.id_currency')
            ->leftJoin('journal_entries as entry', 'entry.id', '=', 'operation.accounting_entry_id')
            ->leftJoinSub($lineTotals, 'line_totals', 'line_totals.entry_id', '=', 'entry.id')
            ->leftJoinSub($paymentTotals, 'payment_totals', 'payment_totals.operation_id', '=', 'operation.id')
            ->leftJoinSub($refundCounts, 'refund_counts', 'refund_counts.operation_id', '=', 'operation.id')
            ->where('operation.tenant_id', $tenantId)
            ->where('operation.id_company', $companyId)
            ->get([
                'operation.id',
                'operation.id_currency',
                'operation.status',
                'operation.booking_status',
                'operation.status_payment',
                'operation.accounting_entry_id',
                'currency.code as currency_code',
                'entry.tenant_id as entry_tenant_id',
                'entry.status as entry_status',
                'line_totals.line_count',
                'line_totals.debit_total',
                'line_totals.credit_total',
                'line_totals.receivable_debit',
                'line_totals.receivable_credit',
                'line_totals.invalid_line_count',
                'line_totals.tenant_mismatch_count',
                'payment_totals.refund_indicator_count',
                'refund_counts.refund_count',
            ]);

        $openingCents = 0;
        $exclusions = [
            'unsupported_currency' => 0,
            'cancelled' => 0,
            'refunded_or_refund_pending' => 0,
            'unposted' => 0,
            'unreconciled_journal' => 0,
        ];
        $eligibleBookings = 0;

        foreach ($operations as $operation) {
            if ((int) $operation->id_currency !== $currencyId || $operation->currency_code !== 'EGP') {
                $exclusions['unsupported_currency']++;
                continue;
            }

            if (in_array(strtolower((string) $operation->status), ['cancelled', 'canceled', 'cancel'], true)
                || in_array(strtolower((string) $operation->booking_status), ['cancelled', 'canceled', 'cancel'], true)) {
                $exclusions['cancelled']++;
                continue;
            }

            $paymentStatus = strtolower((string) $operation->status_payment);
            $bookingStatus = strtolower((string) $operation->booking_status);
            if (in_array($paymentStatus, ['refunded', 'partially_refunded', 'partial_refund', 'refund_pending'], true)
                || in_array($bookingStatus, ['refunded', 'partially_refunded', 'partial_refund'], true)
                || (int) ($operation->refund_indicator_count ?? 0) > 0
                || (int) ($operation->refund_count ?? 0) > 0) {
                $exclusions['refunded_or_refund_pending']++;
                continue;
            }

            if (! in_array($bookingStatus, ['confirmed', 'paid'], true)) {
                $exclusions['unposted']++;
                continue;
            }

            if (! $operation->accounting_entry_id
                || (int) $operation->entry_tenant_id !== $tenantId
                || $operation->entry_status !== 'posted') {
                $exclusions['unposted']++;
                continue;
            }

            if ((int) ($operation->line_count ?? 0) < 2
                || (int) ($operation->invalid_line_count ?? 1) > 0
                || (int) ($operation->tenant_mismatch_count ?? 1) > 0
                || $this->cents($operation->debit_total ?? 0) <= 0
                || $this->cents($operation->debit_total ?? 0) !== $this->cents($operation->credit_total ?? 0)
                || $this->cents($operation->receivable_credit ?? 0) !== 0) {
                $exclusions['unreconciled_journal']++;
                continue;
            }

            $receivableDebit = $this->cents($operation->receivable_debit ?? 0);
            if ($receivableDebit > 0) {
                $openingCents += $receivableDebit;
                $eligibleBookings++;
            }
        }

        [$previousCollectionsCents, $invalidCollections] = $this->verifiedCollectionCredits(
            $tenantId,
            $companyId,
            $currencyId,
            $receivableId,
        );
        $unattributedCreditsCents = $this->unattributedReceivableCredits(
            $tenantId,
            $currencyId,
            $receivableId,
        );

        $reconciliationBlocked = $invalidCollections || $unattributedCreditsCents > 0
            || $previousCollectionsCents > $openingCents;
        $currentCents = max(0, $openingCents - $previousCollectionsCents);

        return [
            'ready' => true,
            'can_collect' => ! $reconciliationBlocked && $currentCents > 0,
            'currency_id' => $currencyId,
            'currency_code' => 'EGP',
            'receivable_account_id' => $receivableId,
            'opening_balance' => $this->money($openingCents),
            'previous_collections' => $this->money($previousCollectionsCents),
            'remaining_balance' => $this->money($currentCents),
            'eligible_bookings' => $eligibleBookings,
            'exclusions' => $exclusions,
            'unattributed_1201_credits' => $this->money($unattributedCreditsCents),
            'reconciliation_blocked' => $reconciliationBlocked,
            'block_reason' => $this->blockReason(
                $invalidCollections,
                $unattributedCreditsCents,
                $previousCollectionsCents > $openingCents,
            ),
        ];
    }

    public function schemaReady(): bool
    {
        return Schema::hasTable('company_collection_deposits')
            && Schema::hasColumn('company_collection_deposits', 'tenant_id')
            && Schema::hasColumn('company_collection_deposits', 'company_id')
            && Schema::hasColumn('company_collection_deposits', 'amount')
            && Schema::hasColumn('company_collection_deposits', 'deposit_date')
            && Schema::hasColumn('company_collection_deposits', 'request_key')
            && Schema::hasColumn('company_collection_deposits', 'journal_entry_id')
            && Schema::hasColumn('company_collection_deposits', 'currency_id')
            && Schema::hasColumn('company_collection_deposits', 'source_account_id')
            && Schema::hasColumn('company_collection_deposits', 'destination_account_id')
            && Schema::hasColumn('company_collection_deposits', 'reference_number')
            && Schema::hasColumn('accounts', 'is_cashbox')
            && Schema::hasColumn('accounts', 'is_active');
    }

    private function journalLineTotals(int $receivableId, int $tenantId): \Illuminate\Database\Query\Builder
    {
        return DB::table('journal_lines as line')
            ->leftJoin('accounts as account', 'account.id', '=', 'line.account_id')
            ->groupBy('line.entry_id')
            ->select('line.entry_id')
            ->selectRaw('COUNT(*) as line_count')
            ->selectRaw('COALESCE(SUM(line.debit), 0) as debit_total')
            ->selectRaw('COALESCE(SUM(line.credit), 0) as credit_total')
            ->selectRaw('COALESCE(SUM(CASE WHEN line.account_id = ? THEN line.debit ELSE 0 END), 0) as receivable_debit', [$receivableId])
            ->selectRaw('COALESCE(SUM(CASE WHEN line.account_id = ? THEN line.credit ELSE 0 END), 0) as receivable_credit', [$receivableId])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN line.debit < 0 OR line.credit < 0 OR (line.debit > 0 AND line.credit > 0) OR (line.debit = 0 AND line.credit = 0) THEN 1 ELSE 0 END), 0) as invalid_line_count'
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN account.id IS NULL OR line.tenant_id <> ? OR account.tenant_id <> ? THEN 1 ELSE 0 END), 0) as tenant_mismatch_count',
                [$tenantId, $tenantId],
            );
    }

    private function paymentTotals(int $tenantId): \Illuminate\Database\Query\Builder
    {
        if (! Schema::hasTable('payments')) {
            return DB::table('operations')->whereRaw('1 = 0')->selectRaw('NULL as operation_id, 0 as refund_indicator_count');
        }

        return DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->groupBy('operation_id')
            ->select('operation_id')
            ->selectRaw(
                "SUM(CASE WHEN amount_refunded > 0 OR status IN ('refunded', 'partially_refunded', 'partial_refund') THEN 1 ELSE 0 END) as refund_indicator_count"
            );
    }

    private function refundCounts(int $tenantId): \Illuminate\Database\Query\Builder
    {
        if (! Schema::hasTable('payment_refunds') || ! Schema::hasTable('payments')) {
            return DB::table('operations')->whereRaw('1 = 0')->selectRaw('NULL as operation_id, 0 as refund_count');
        }

        return DB::table('payment_refunds as refund')
            ->join('payments as payment', 'payment.id', '=', 'refund.payment_id')
            ->where('refund.tenant_id', $tenantId)
            ->where('payment.tenant_id', $tenantId)
            ->groupBy('payment.operation_id')
            ->select('payment.operation_id')
            ->selectRaw('COUNT(*) as refund_count');
    }

    private function verifiedCollectionCredits(
        int $tenantId,
        int $companyId,
        int $currencyId,
        int $receivableId,
    ): array {
        $collections = DB::table('company_collection_deposits')
            ->where('tenant_id', $tenantId)
            ->where('currency_id', $currencyId)
            ->where('source_account_id', $receivableId)
            ->get(['company_id', 'amount', 'destination_account_id', 'journal_entry_id']);

        if ($collections->isEmpty()) {
            return [0, false];
        }

        $companyIds = $collections->pluck('company_id')->unique();
        $tenantCompanyIds = DB::table('companies')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $companyIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $entryIds = $collections->pluck('journal_entry_id')->filter()->map(fn ($id): int => (int) $id);
        $entries = $entryIds->isEmpty()
            ? collect()
            : DB::table('journal_entries')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $entryIds)
                ->get(['id', 'tenant_id', 'status'])
                ->keyBy('id');
        $lines = $entryIds->isEmpty()
            ? collect()
            : DB::table('journal_lines as line')
                ->leftJoin('accounts as account', 'account.id', '=', 'line.account_id')
                ->whereIn('line.entry_id', $entryIds)
                ->get([
                    'line.entry_id',
                    'line.tenant_id as line_tenant_id',
                    'line.account_id',
                    'line.debit',
                    'line.credit',
                    'account.tenant_id as account_tenant_id',
                ])
                ->groupBy('entry_id');

        $totalCents = 0;
        $invalid = false;
        foreach ($collections as $collection) {
            $amountCents = $this->cents($collection->amount);
            $entry = $collection->journal_entry_id ? $entries->get($collection->journal_entry_id) : null;
            $entryLines = $collection->journal_entry_id ? $lines->get($collection->journal_entry_id, collect()) : collect();
            $sourceCreditCents = 0;
            $destinationDebitCents = 0;
            $totalDebits = 0;
            $totalCredits = 0;
            $lineMismatch = false;
            foreach ($entryLines as $line) {
                $debit = $this->cents($line->debit);
                $credit = $this->cents($line->credit);
                $totalDebits += $debit;
                $totalCredits += $credit;
                if ((int) $line->line_tenant_id !== $tenantId || (int) $line->account_tenant_id !== $tenantId
                    || $debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0)) {
                    $lineMismatch = true;
                }
                if ((int) $line->account_id === $receivableId) {
                    $sourceCreditCents += $credit;
                }
                if ((int) $line->account_id === (int) $collection->destination_account_id) {
                    $destinationDebitCents += $debit;
                }
            }

            if (! $entry
                || ! in_array((int) $collection->company_id, $tenantCompanyIds, true)
                || $entry->status !== 'posted'
                || $amountCents <= 0
                || $entryLines->count() !== 2
                || $lineMismatch
                || $totalDebits !== $amountCents
                || $totalCredits !== $amountCents
                || $sourceCreditCents !== $amountCents
                || $destinationDebitCents !== $amountCents) {
                $invalid = true;
                continue;
            }

            if ((int) $collection->company_id === $companyId) {
                $totalCents += $amountCents;
            }
        }

        return [$totalCents, $invalid];
    }

    private function unattributedReceivableCredits(int $tenantId, int $currencyId, int $receivableId): int
    {
        $amount = DB::table('journal_lines as line')
            ->join('journal_entries as entry', 'entry.id', '=', 'line.entry_id')
            ->where('entry.tenant_id', $tenantId)
            ->where('entry.status', 'posted')
            ->where('line.account_id', $receivableId)
            ->where('line.credit', '>', 0)
            ->whereNotExists(function ($query) use ($tenantId): void {
                $query->selectRaw('1')
                    ->from('operations as operation')
                    ->where('operation.tenant_id', $tenantId)
                    ->whereColumn('operation.accounting_entry_id', 'entry.id');
            })
            ->whereNotExists(function ($query) use ($tenantId, $currencyId, $receivableId): void {
                $query->selectRaw('1')
                    ->from('company_collection_deposits as deposit')
                    ->where('deposit.tenant_id', $tenantId)
                    ->where('deposit.currency_id', $currencyId)
                    ->where('deposit.source_account_id', $receivableId)
                    ->whereColumn('deposit.journal_entry_id', 'entry.id');
            })
            ->sum('line.credit');

        return $this->cents($amount);
    }

    private function blockReason(bool $invalidCollections, int $unattributedCredits, bool $overCollected): ?string
    {
        $reasons = [];
        if ($invalidCollections) {
            $reasons[] = 'يوجد تحصيل سابق لا يتطابق مع قيده المرحّل.';
        }
        if ($unattributedCredits > 0) {
            $reasons[] = 'توجد قيود دائنة غير منسوبة إلى تحصيل شركة على حساب 1201.';
        }
        if ($overCollected) {
            $reasons[] = 'إجمالي التحصيلات المنسوبة يتجاوز رصيد الحجوزات المؤهل.';
        }

        return $reasons ? implode(' ', $reasons) : null;
    }

    private function unavailable(string $reason): array
    {
        return [
            'ready' => false,
            'can_collect' => false,
            'opening_balance' => '0.00',
            'previous_collections' => '0.00',
            'remaining_balance' => '0.00',
            'eligible_bookings' => 0,
            'exclusions' => [],
            'reconciliation_blocked' => true,
            'block_reason' => $reason,
        ];
    }

    private function cents(mixed $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $value, $matches)) {
            throw new \UnexpectedValueException('Accounting amount is not a two-decimal value.');
        }

        $cents = ((int) $matches[2] * 100) + (int) str_pad($matches[3] ?? '', 2, '0');

        return ($matches[1] ?? '') === '-' ? -$cents : $cents;
    }

    private function money(int $cents): string
    {
        $absolute = abs($cents);

        return ($cents < 0 ? '-' : '')
            .intdiv($absolute, 100)
            .'.'
            .str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
