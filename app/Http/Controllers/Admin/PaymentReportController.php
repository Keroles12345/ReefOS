<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SplitCurrencyPaymentAccountingService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentReportController extends Controller
{
    private const SUCCESSFUL_PAYMENT_STATES = ['succeeded', 'partially_refunded', 'refunded'];

    private const PAYMENT_METHODS = [
        'cash' => 'نقدًا',
        'visa' => 'بطاقة بنكية',
        'ewallet' => 'محفظة إلكترونية',
    ];

    public function index(Request $request, SplitCurrencyPaymentAccountingService $payments)
    {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 403);

        $payments->assertReady();
        $this->assertReportSchemaReady();

        $today = now();
        $data = $request->validate([
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'method' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(self::PAYMENT_METHODS))],
            'account_id' => [
                'sometimes',
                'nullable',
                'integer',
                'min:1',
                Rule::exists('accounts', 'id')->where('tenant_id', $tenantId),
            ],
        ]);

        $from = $data['from'] ?? $today->copy()->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        if ($from > $to) {
            throw ValidationException::withMessages([
                'to' => 'The end date must be on or after the start date.',
            ]);
        }

        $methodFilter = $data['method'] ?? null;
        $accountFilter = isset($data['account_id']) ? (int) $data['account_id'] : null;
        $accountRows = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name']);

        $groups = [];
        $unreconciled = [
            'gross_cents' => 0,
            'gross_unknown' => false,
            'refund_cents' => 0,
            'refund_unknown' => false,
            'count' => 0,
        ];

        $receiptQuery = DB::table('payments as p')
            ->leftJoin('journal_entries as je', function ($join): void {
                $join->on('je.id', '=', 'p.journal_entry_id')
                    ->on('je.tenant_id', '=', 'p.tenant_id')
                    ->where('je.status', '=', 'posted');
            })
            ->leftJoin('accounts as a', function ($join) use ($tenantId): void {
                $join->on('a.id', '=', 'p.account_id')
                    ->where('a.tenant_id', '=', $tenantId);
            })
            ->leftJoin('currencies as c', 'c.id', '=', 'p.currency_id')
            ->where('p.tenant_id', $tenantId)
            ->whereIn('p.status', self::SUCCESSFUL_PAYMENT_STATES)
            ->whereBetween('p.succeeded_at', [$from.' 00:00:00', $to.' 23:59:59.999999']);
        if ($methodFilter !== null) {
            $receiptQuery->where('p.payment_method', $methodFilter);
        }
        if ($accountFilter !== null) {
            $receiptQuery->where('p.account_id', $accountFilter);
        }
        $receiptQuery->select([
            'p.id',
            'p.payment_method',
            'p.account_id',
            'p.currency_id',
            'p.currency_code',
            'p.amount',
            'p.base_amount',
            'je.id as posted_journal_id',
            'a.id as owned_account_id',
            'a.acc_no as account_number',
            'a.name as account_name',
            'c.code as currency_record_code',
            'c.symbol as currency_symbol',
        ])->chunkById(500, function ($receipts) use (&$groups, &$unreconciled): void {
            foreach ($receipts as $receipt) {
                $valid = $receipt->posted_journal_id !== null
                    && $this->hasCompleteSnapshot($receipt);
                if (! $valid) {
                    $unreconciled['count']++;
                    if ($receipt->base_amount === null) {
                        $unreconciled['gross_unknown'] = true;
                    } else {
                        $unreconciled['gross_cents'] += $this->cents($receipt->base_amount);
                    }

                    continue;
                }

                $this->addToGroup(
                    $groups,
                    $receipt,
                    $this->cents($receipt->amount),
                    $this->cents($receipt->base_amount),
                    'gross',
                );
            }
        }, 'p.id', 'id');

        $refundQuery = DB::table('payment_refunds as r')
            ->join('payments as p', function ($join) use ($tenantId): void {
                $join->on('p.id', '=', 'r.payment_id')
                    ->on('p.tenant_id', '=', 'r.tenant_id')
                    ->where('p.tenant_id', '=', $tenantId)
                    ->whereIn('p.status', self::SUCCESSFUL_PAYMENT_STATES);
            })
            ->leftJoin('journal_entries as je', function ($join): void {
                $join->on('je.id', '=', 'r.journal_entry_id')
                    ->on('je.tenant_id', '=', 'r.tenant_id')
                    ->where('je.status', '=', 'posted');
            })
            ->leftJoin('accounts as a', function ($join) use ($tenantId): void {
                $join->on('a.id', '=', 'p.account_id')
                    ->where('a.tenant_id', '=', $tenantId);
            })
            ->leftJoin('currencies as c', 'c.id', '=', 'p.currency_id')
            ->where('r.tenant_id', $tenantId)
            ->where('r.status', 'succeeded')
            ->whereNotNull('r.processed_at')
            ->whereBetween('r.processed_at', [$from.' 00:00:00', $to.' 23:59:59.999999']);
        if ($methodFilter !== null) {
            $refundQuery->where('p.payment_method', $methodFilter);
        }
        if ($accountFilter !== null) {
            $refundQuery->where('p.account_id', $accountFilter);
        }
        $refundQuery->select([
            'r.id',
            'r.amount as refund_amount',
            'r.base_amount as refund_base_amount',
            'je.id as posted_refund_journal_id',
            'p.payment_method',
            'p.account_id',
            'p.currency_id',
            'p.currency_code',
            'p.base_amount as payment_base_amount',
            'a.id as owned_account_id',
            'a.acc_no as account_number',
            'a.name as account_name',
            'c.code as currency_record_code',
            'c.symbol as currency_symbol',
        ])->chunkById(500, function ($refunds) use (&$groups, &$unreconciled): void {
            foreach ($refunds as $refund) {
                $valid = $refund->posted_refund_journal_id !== null
                    && $this->hasCompleteSnapshot($refund, 'payment_base_amount')
                    && $refund->refund_base_amount !== null;
                if (! $valid) {
                    $unreconciled['count']++;
                    if ($refund->refund_base_amount === null) {
                        $unreconciled['refund_unknown'] = true;
                    } else {
                        $unreconciled['refund_cents'] += $this->cents($refund->refund_base_amount);
                    }

                    continue;
                }

                $this->addToGroup(
                    $groups,
                    $refund,
                    $this->cents($refund->refund_amount),
                    $this->cents($refund->refund_base_amount),
                    'refund',
                );
            }
        }, 'r.id', 'id');

        ksort($groups);
        $rows = collect(array_values(array_map(function (array $group): array {
            $gross = $group['gross_cents'];
            $refund = $group['refund_cents'];
            $grossEgp = $group['gross_egp_cents'];
            $refundEgp = $group['refund_egp_cents'];

            return [
                'payment_method' => $group['payment_method'],
                'payment_method_label' => __(self::PAYMENT_METHODS[$group['payment_method']]),
                'account_id' => $group['account_id'],
                'account_label' => $group['account_label'],
                'currency_code' => $group['currency_code'],
                'currency_symbol' => $group['currency_symbol'],
                'gross_amount' => $this->money($gross),
                'gross_egp' => $this->money($grossEgp),
                'refund_amount' => $this->money($refund),
                'refund_egp' => $this->money($refundEgp),
                'net_amount' => $this->money($gross - $refund),
                'net_egp' => $this->money($grossEgp - $refundEgp),
                'reconciled' => true,
            ];
        }, $groups)));

        $grossEgpCents = array_sum(array_column($groups, 'gross_egp_cents'));
        $refundEgpCents = array_sum(array_column($groups, 'refund_egp_cents'));
        $unreconciledNetCents = $unreconciled['gross_cents'] - $unreconciled['refund_cents'];
        $unreconciledGrossEgp = $unreconciled['gross_unknown']
            ? null
            : $this->money($unreconciled['gross_cents']);
        $unreconciledRefundEgp = $unreconciled['refund_unknown']
            ? null
            : $this->money($unreconciled['refund_cents']);
        $unreconciledNetEgp = $unreconciled['gross_unknown'] || $unreconciled['refund_unknown']
            ? null
            : $this->money($unreconciledNetCents);

        return view('admin.pages.payment-report', [
            'filters' => [
                'from' => $from,
                'to' => $to,
                'method' => $methodFilter,
                'account_id' => $accountFilter,
            ],
            'paymentMethods' => collect(self::PAYMENT_METHODS)->map(
                fn (string $label, string $value): array => ['value' => $value, 'label' => __($label)],
            )->values(),
            'accounts' => $accountRows->map(fn ($account): array => [
                'id' => (int) $account->id,
                'label' => trim((string) $account->acc_no.' — '.(string) $account->name),
            ]),
            'rows' => $rows,
            'summary' => [
                'gross_egp' => $this->money($grossEgpCents),
                'refund_egp' => $this->money($refundEgpCents),
                'net_egp' => $this->money($grossEgpCents - $refundEgpCents),
                'unreconciled_gross_egp' => $unreconciledGrossEgp,
                'unreconciled_refund_egp' => $unreconciledRefundEgp,
                'unreconciled_net_egp' => $unreconciledNetEgp,
                'unreconciled_count' => $unreconciled['count'],
            ],
        ]);
    }

    private function assertReportSchemaReady(): void
    {
        $requiredColumns = [
            'payments' => [
                'tenant_id', 'journal_entry_id', 'status', 'succeeded_at', 'payment_method',
                'account_id', 'currency_id', 'currency_code', 'amount', 'base_amount',
            ],
            'payment_refunds' => [
                'tenant_id', 'payment_id', 'journal_entry_id', 'status', 'processed_at',
                'amount', 'base_amount',
            ],
            'journal_entries' => ['id', 'tenant_id', 'status'],
            'accounts' => ['id', 'tenant_id', 'acc_no', 'name'],
            'currencies' => ['id', 'code', 'symbol'],
        ];

        foreach ($requiredColumns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                abort(503, 'Payment report schema is not installed. Apply the approved payment-accounting schema migration first.');
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    abort(503, 'Payment report schema is incomplete. Apply the approved payment-accounting schema migration first.');
                }
            }
        }
    }

    private function hasCompleteSnapshot(object $record, string $baseAmountColumn = 'base_amount'): bool
    {
        return in_array($record->payment_method, array_keys(self::PAYMENT_METHODS), true)
            && $record->account_id !== null
            && $record->owned_account_id !== null
            && $record->currency_id !== null
            && is_string($record->currency_code)
            && trim($record->currency_code) !== ''
            && $record->currency_record_code !== null
            && strtoupper(trim($record->currency_code)) === strtoupper(trim((string) $record->currency_record_code))
            && $record->{$baseAmountColumn} !== null;
    }

    private function addToGroup(
        array &$groups,
        object $record,
        int $amountCents,
        int $baseCents,
        string $type,
    ): void {
        $accountId = (int) $record->account_id;
        $currencyCode = strtoupper(trim((string) $record->currency_code));
        $key = implode('|', [$record->payment_method, $accountId, $currencyCode]);

        if (! isset($groups[$key])) {
            $groups[$key] = [
                'payment_method' => (string) $record->payment_method,
                'account_id' => $accountId,
                'account_label' => trim((string) $record->account_number.' — '.(string) $record->account_name),
                'currency_code' => $currencyCode,
                'currency_symbol' => $record->currency_symbol ?: $currencyCode,
                'gross_cents' => 0,
                'gross_egp_cents' => 0,
                'refund_cents' => 0,
                'refund_egp_cents' => 0,
            ];
        }

        $amountKey = $type === 'gross' ? 'gross_cents' : 'refund_cents';
        $baseKey = $type === 'gross' ? 'gross_egp_cents' : 'refund_egp_cents';
        $groups[$key][$amountKey] += $amountCents;
        $groups[$key][$baseKey] += $baseCents;
    }

    private function cents(mixed $value): int
    {
        return $value === null ? 0 : (int) round((float) $value * 100);
    }

    private function money(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
