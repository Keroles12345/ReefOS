<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierPurchase;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierPurchaseController extends Controller
{
    public function __construct(private SupplierAccountingService $accounting)
    {
    }

    public function index(Request $request)
    {
        $this->accounting->assertSchemaReady();
        $filters = $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', 'in:cash,credit'],
            'status' => ['nullable', 'in:unpaid,partial,paid'],
        ]);

        $suppliers = TenantDatabase::table('suppliers')
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name', 'account_id']);
        $purchases = SupplierPurchase::query()
            ->with('supplier')
            ->when(! empty($filters['supplier_id']), fn ($query) => $query->where('supplier_id', $filters['supplier_id']))
            ->when(! empty($filters['payment_method']), fn ($query) => $query->where('payment_method', $filters['payment_method']))
            ->when(! empty($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderByDesc('purchase_date')
            ->orderByDesc('id')
            ->get();
        $expenseAccounts = $this->expenseAccounts();
        $cashAccounts = $this->cashAccounts();
        $regions = TenantDatabase::table('regions')->where('is_active', true)->orderBy('name')->pluck('name');
        $currencies = $this->standardCurrencies();

        return view('admin.pages.supplier-purchases', $this->pageData([
            'suppliers' => $suppliers,
            'purchases' => $purchases,
            'expenseAccounts' => $expenseAccounts,
            'cashAccounts' => $cashAccounts,
            'regions' => $regions,
            'filters' => $filters,
            'requestKey' => (string) Str::uuid(),
            'currencies' => $currencies,
        ]));
    }

    public function statement(Request $request)
    {
        $this->accounting->assertSchemaReady();
        abort_unless(Schema::hasTable('supplier_purchases'), 503, 'جدول مشتريات الموردين غير مطبق.');
        $filters = $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', 'in:cash,credit'],
            'currency_code' => ['nullable', 'in:EGP,EUR,GBP,USD'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (! empty($filters['from']) && ! empty($filters['to']) && $filters['from'] > $filters['to']) {
            throw ValidationException::withMessages([
                'to' => 'تاريخ النهاية يجب أن يكون بعد تاريخ البداية.',
            ]);
        }

        $suppliers = TenantDatabase::table('suppliers')
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name', 'account_id']);

        $purchaseRows = TenantDatabase::table('supplier_purchases as sp')
            ->join('suppliers as s', function ($join): void {
                $join->on('s.id', '=', 'sp.supplier_id')
                    ->on('s.tenant_id', '=', 'sp.tenant_id');
            })
            ->leftJoin('accounts as expense', function ($join): void {
                $join->on('expense.id', '=', 'sp.expense_account_id')
                    ->on('expense.tenant_id', '=', 'sp.tenant_id');
            })
            ->leftJoin('accounts as cash', function ($join): void {
                $join->on('cash.id', '=', 'sp.cash_account_id')
                    ->on('cash.tenant_id', '=', 'sp.tenant_id');
            })
            ->when(! empty($filters['supplier_id']), fn ($query) => $query->where('sp.supplier_id', $filters['supplier_id']))
            ->when(! empty($filters['payment_method']), fn ($query) => $query->where('sp.payment_method', $filters['payment_method']))
            ->when(! empty($filters['currency_code']), fn ($query) => $query->where('sp.currency_code', $filters['currency_code']))
            ->when(! empty($filters['from']), fn ($query) => $query->where('sp.purchase_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($query) => $query->where('sp.purchase_date', '<=', $filters['to']))
            ->orderByDesc('sp.purchase_date')
            ->orderByDesc('sp.id')
            ->get([
                'sp.id',
                'sp.supplier_id',
                'sp.purchase_date',
                'sp.payment_method',
                'sp.amount',
                'sp.paid_amount',
                'sp.status',
                'sp.currency_code',
                'sp.reference_number',
                'sp.notes',
                'sp.liability_transaction_id',
                'sp.payment_transaction_id',
                's.name as supplier_name',
                'expense.acc_no as expense_account_no',
                'expense.name as expense_account_name',
                'cash.acc_no as cash_account_no',
                'cash.name as cash_account_name',
            ]);

        $rows = $purchaseRows->map(function (object $row): array {
            $amount = (float) $row->amount;
            $paid = (float) $row->paid_amount;

            return [
                'id' => 'purchase-'.$row->id,
                'supplier_id' => (int) $row->supplier_id,
                'date' => $row->purchase_date,
                'supplier_name' => $row->supplier_name,
                'source' => 'مشتريات مورد',
                'reference' => $row->reference_number,
                'payment_method' => $row->payment_method,
                'expense_account' => trim(($row->expense_account_no ?? '').' '.($row->expense_account_name ?? '')),
                'cash_account' => trim(($row->cash_account_no ?? '').' '.($row->cash_account_name ?? '')),
                'purchase_amount' => $amount,
                'paid_amount' => $row->payment_method === 'cash' ? $amount : $paid,
                'remaining_amount' => $row->payment_method === 'credit' ? max(0, $amount - $paid) : 0,
                'status' => $row->status,
                'notes' => $row->notes,
                'currency_code' => $row->currency_code ?? 'EGP',
            ];
        });

        if (Schema::hasTable('inventory_movements')
            && Schema::hasColumn('inventory_movements', 'supplier_id')
            && Schema::hasColumn('inventory_movements', 'payment_method')
            && Schema::hasTable('inventory_items')) {
            $inventoryRows = TenantDatabase::table('inventory_movements as im')
                ->join('suppliers as s', function ($join): void {
                    $join->on('s.id', '=', 'im.supplier_id')
                        ->on('s.tenant_id', '=', 'im.tenant_id');
                })
                ->join('inventory_items as item', function ($join): void {
                    $join->on('item.id', '=', 'im.inventory_item_id')
                        ->on('item.tenant_id', '=', 'im.tenant_id');
                })
                ->where('im.payment_method', 'credit')
                ->when(! empty($filters['supplier_id']), fn ($query) => $query->where('im.supplier_id', $filters['supplier_id']))
                ->when(! empty($filters['payment_method']) && $filters['payment_method'] === 'cash', fn ($query) => $query->whereRaw('1 = 0'))
                ->when(! empty($filters['from']), fn ($query) => $query->where('im.transaction_date', '>=', $filters['from']))
                ->when(! empty($filters['to']), fn ($query) => $query->where('im.transaction_date', '<=', $filters['to']))
                ->orderByDesc('im.transaction_date')
                ->orderByDesc('im.id')
                ->get([
                    'im.id',
                    'im.supplier_id',
                    'im.transaction_date',
                    'im.reference_number',
                    'im.notes',
                    'im.quantity',
                    'im.total_cost',
                    's.name as supplier_name',
                    'item.name as item_name',
                    'item.unit as item_unit',
                ]);

            $rows = $rows->concat($inventoryRows->map(function (object $row): array {
                $amount = (float) $row->total_cost;

                return [
                    'id' => 'inventory-'.$row->id,
                    'supplier_id' => (int) $row->supplier_id,
                    'date' => $row->transaction_date,
                    'supplier_name' => $row->supplier_name,
                    'source' => 'شراء مخزون',
                    'reference' => $row->reference_number,
                    'payment_method' => 'credit',
                    'expense_account' => 'المخزون '.$row->item_name.' — '.$row->quantity.' '.$row->item_unit,
                    'cash_account' => '',
                    'purchase_amount' => $amount,
                    'paid_amount' => 0,
                    'remaining_amount' => $amount,
                    'status' => 'unpaid',
                    'notes' => $row->notes,
                    'currency_code' => 'EGP',
                ];
            }));
        }

        $rows = $rows
            ->sortByDesc(fn (array $row): string => (string) $row['date'])
            ->values();

        $summary = [
            'purchase_total' => round((float) $rows->sum('purchase_amount'), 2),
            'cash_total' => round((float) $rows->where('payment_method', 'cash')->sum('purchase_amount'), 2),
            'credit_total' => round((float) $rows->where('payment_method', 'credit')->sum('purchase_amount'), 2),
            'paid_total' => round((float) $rows->sum('paid_amount'), 2),
            'remaining_total' => round((float) $rows->sum('remaining_amount'), 2),
        ];

        return view('admin.pages.supplier-purchase-statements', $this->pageData([
            'suppliers' => $suppliers,
            'rows' => $rows,
            'summary' => $summary,
            'filters' => $filters,
            'currencies' => $this->standardCurrencies(),
        ]));
    }

    public function store(Request $request)
    {
        $this->accounting->assertSchemaReady();
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('tenant_id', TenantContext::id())->where('status', true)],
            'expense_account_id' => ['required', 'integer'],
            'cash_account_id' => ['nullable', 'required_if:payment_method,cash', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'purchase_date' => ['required', 'date_format:Y-m-d'],
            'payment_method' => ['required', 'in:cash,credit'],
            'amount' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
            'paid_amount' => ['nullable', 'required_if:payment_method,credit', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
            'region' => ['required', 'string', 'max:100', Rule::exists('regions', 'name')->where('tenant_id', TenantContext::id())->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'currency_code' => ['required', 'in:EGP,EUR,GBP,USD'],
            'request_key' => ['required', 'uuid'],
        ]);

        $supplier = Supplier::query()->findOrFail($data['supplier_id']);
        abort_unless((int) $supplier->tenant_id === TenantContext::id(), 404);
        $expense = $this->accounting->assertEligibleOperationExpenseAccount((int) $data['expense_account_id']);
        if (! $this->accountMatchesCurrency($expense, $data['currency_code'])) {
            throw ValidationException::withMessages([
                'expense_account_id' => 'حساب المصروف لا يطابق عملة المشتريات.',
            ]);
        }

        $amountCents = $this->moneyToCents($data['amount']);
        $paidCents = $data['payment_method'] === 'credit'
            ? $this->moneyToCents($data['paid_amount'] ?? '0')
            : $amountCents;
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'يجب أن يكون المبلغ أكبر من صفر.']);
        }
        if ($paidCents < 0 || $paidCents > $amountCents) {
            throw ValidationException::withMessages(['paid_amount' => 'المبلغ المدفوع يجب أن يكون بين صفر وإجمالي المشتريات.']);
        }
        if ($data['payment_method'] === 'credit' && $paidCents > 0 && empty($data['cash_account_id'])) {
            throw ValidationException::withMessages(['cash_account_id' => 'اختر الصندوق أو البنك عند وجود دفعة أولى للمشتريات الآجلة.']);
        }

        $cash = null;
        if ($data['payment_method'] === 'cash'
            || ($data['payment_method'] === 'credit' && $paidCents > 0)) {
            $cash = $this->eligibleCashAccount((int) $data['cash_account_id']);
            if (! $this->accountMatchesCurrency($cash, $data['currency_code'])) {
                throw ValidationException::withMessages([
                    'cash_account_id' => 'حساب الصندوق أو البنك لا يطابق عملة المشتريات.',
                ]);
            }
        }

        return DB::transaction(function () use ($supplier, $expense, $cash, $data, $amountCents, $paidCents) {
            $existing = TenantDatabase::table('supplier_purchases')
                ->where('request_key', $data['request_key'])
                ->first();
            if ($existing) {
                return redirect()->route('accounting.suppliers.purchases')
                    ->with('status', 'تم تأكيد عملية الشراء المسجلة مسبقًا.');
            }

            $liabilityTransaction = null;
            $paymentTransaction = null;
            $status = $data['payment_method'] === 'cash'
                ? 'paid'
                : ($paidCents === 0 ? 'unpaid' : ($paidCents >= $amountCents ? 'paid' : 'partial'));

            if ($data['payment_method'] === 'credit') {
                $liabilityTransaction = $this->accounting->postTransaction($supplier, 'liability', [
                    'amount' => number_format($amountCents / 100, 2, '.', ''),
                    'transaction_date' => $data['purchase_date'],
                    'currency_code' => $data['currency_code'],
                    'counterpart_account_id' => $expense->id,
                    'reference_number' => $data['reference_number'] ?? null,
                    'notes' => 'شراء من المورد'.($data['notes'] ? ' — '.$data['notes'] : ''),
                    'region' => $data['region'],
                    'request_key' => (string) Str::uuid(),
                ]);

                if ($paidCents > 0) {
                    $paymentTransaction = $this->accounting->postTransaction($supplier, 'payment', [
                        'amount' => number_format($paidCents / 100, 2, '.', ''),
                        'transaction_date' => $data['purchase_date'],
                        'currency_code' => $data['currency_code'],
                        'counterpart_account_id' => $cashAccountId = $cash ? $cash->id : $this->defaultCashAccountId(),
                        'reference_number' => $data['reference_number'] ?? null,
                        'notes' => 'دفعة مرتبطة بعملية شراء'.($data['notes'] ? ' — '.$data['notes'] : ''),
                        'region' => $data['region'],
                        'request_key' => (string) Str::uuid(),
                    ]);
                }
            } else {
                $this->postCashPurchase(
                    $expense,
                    $cash,
                    $amountCents,
                    $data,
                );
            }

            TenantDatabase::table('supplier_purchases')->insert([
                'tenant_id' => TenantContext::id(),
                'supplier_id' => $supplier->id,
                'expense_account_id' => $expense->id,
                'cash_account_id' => $cash?->id,
                'liability_transaction_id' => $liabilityTransaction?->id,
                'payment_transaction_id' => $paymentTransaction?->id,
                'created_by' => auth()->id(),
                'reference_number' => $data['reference_number'] ?? null,
                'purchase_date' => $data['purchase_date'],
                'payment_method' => $data['payment_method'],
                'amount' => number_format($amountCents / 100, 2, '.', ''),
                'paid_amount' => number_format($paidCents / 100, 2, '.', ''),
                'status' => $status,
                'currency_code' => $data['currency_code'],
                'region' => $data['region'],
                'notes' => $data['notes'] ?? null,
                'request_key' => $data['request_key'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return redirect()->route('accounting.suppliers.purchases')
                ->with('status', 'تم تسجيل عملية الشراء وترحيلها محاسبيًا.');
        });
    }

    public function pay(Request $request, SupplierPurchase $purchase)
    {
        $this->assertPurchaseTenant($purchase);
        $this->accounting->assertSchemaReady();
        $data = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'cash_account_id' => ['required', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'request_key' => ['required', 'uuid'],
        ]);
        if ($purchase->payment_method !== 'credit') {
            throw ValidationException::withMessages(['amount' => 'عمليات الشراء النقدية لا تحتاج تسجيل دفع إضافي.']);
        }

        $amountCents = $this->moneyToCents($data['amount']);
        $remainingCents = $this->moneyToCents((string) ($purchase->amount - $purchase->paid_amount));
        if ($amountCents <= 0 || $amountCents > $remainingCents) {
            throw ValidationException::withMessages(['amount' => 'المبلغ يجب أن يكون موجبًا ولا يتجاوز المبلغ المتبقي.']);
        }
        $cash = $this->eligibleCashAccount((int) $data['cash_account_id']);
        if (! $this->accountMatchesCurrency($cash, (string) $purchase->currency_code)) {
            throw ValidationException::withMessages([
                'cash_account_id' => 'حساب الصندوق أو البنك لا يطابق عملة الشراء.',
            ]);
        }
        $supplier = Supplier::query()->findOrFail($purchase->supplier_id);

        DB::transaction(function () use ($purchase, $supplier, $cash, $data, $amountCents, $remainingCents): void {
            $payment = $this->accounting->postTransaction($supplier, 'payment', [
                'amount' => number_format($amountCents / 100, 2, '.', ''),
                'transaction_date' => $data['payment_date'],
                'currency_code' => $purchase->currency_code,
                'counterpart_account_id' => $cash->id,
                'reference_number' => $data['reference_number'] ?? $purchase->reference_number,
                'notes' => 'دفعة مرتبطة بعملية شراء'.($data['notes'] ? ' — '.$data['notes'] : ''),
                'region' => $purchase->region,
                'request_key' => $data['request_key'],
            ]);

            $paidCents = $this->moneyToCents((string) $purchase->paid_amount) + $amountCents;
            $totalCents = $this->moneyToCents((string) $purchase->amount);
            $status = $paidCents >= $totalCents ? 'paid' : 'partial';
            $purchase->update([
                'paid_amount' => number_format($paidCents / 100, 2, '.', ''),
                'status' => $status,
                'payment_transaction_id' => $payment->id,
            ]);
        });

        return redirect()->route('accounting.suppliers.purchases')
            ->with('status', 'تم تسجيل دفعة المورد وخفض الرصيد المستحق.');
    }

    private function expenseAccounts()
    {
        return TenantDatabase::table('accounts')
            ->where('type', 'مصروفات')
            ->where('is_active', true)
            ->where('is_supplier_account', false)
            ->where('is_supplier_payables_parent', false)
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'currency_id']);
    }

    private function cashAccounts()
    {
        return TenantDatabase::table('accounts')
            ->where('type', 'أصول')
            ->where('is_active', true)
            ->where('is_cashbox', true)
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'currency_id']);
    }

    private function eligibleCashAccount(int $accountId): object
    {
        $account = TenantDatabase::table('accounts')
            ->where('id', $accountId)
            ->where('type', 'أصول')
            ->where('is_active', true)
            ->where('is_cashbox', true)
            ->first();
        abort_unless($account, 422);

        return $account;
    }

    private function defaultCashAccountId(): int
    {
        $account = $this->cashAccounts()->first();
        abort_unless($account, 422, 'لا يوجد صندوق أو بنك نشط للاستقطاع من دفعات المشتريات.');

        return (int) $account->id;
    }

    private function standardCurrencies()
    {
        if (! Schema::hasTable('currencies')) {
            return collect();
        }
        $columns = ['id', 'code'];
        if (Schema::hasColumn('currencies', 'name')) {
            $columns[] = 'name';
        }
        if (Schema::hasColumn('currencies', 'symbol')) {
            $columns[] = 'symbol';
        }
        $currencyQuery = TenantDatabase::table('currencies')
            ->whereIn('code', ['EGP', 'EUR', 'GBP', 'USD']);
        if (Schema::hasColumn('currencies', 'is_active')) {
            $currencyQuery->where('is_active', true);
        }

        return $currencyQuery
            ->orderByRaw("CASE code WHEN 'EGP' THEN 1 WHEN 'EUR' THEN 2 WHEN 'GBP' THEN 3 WHEN 'USD' THEN 4 ELSE 5 END")
            ->get($columns);
    }

    private function accountMatchesCurrency(object $account, string $currencyCode): bool
    {
        $currencyId = TenantDatabase::table('currencies')
            ->where('code', $currencyCode)
            ->where('is_active', true)
            ->value('id');

        return $currencyId && (
            $account->currency_id === null
                ? $currencyCode === 'EGP'
                : (int) $account->currency_id === (int) $currencyId
        );
    }

    private function currencyExchangeRate(int $currencyId): float
    {
        if (Schema::hasTable('tenant_currency_rates')) {
            $override = TenantDatabase::table('tenant_currency_rates')
                ->where('currency_id', $currencyId)
                ->value('exchange_rate');
            if ($override !== null) {
                $rate = (float) $override;
                if (is_finite($rate) && $rate > 0) {
                    return $rate;
                }
            }
        }

        $rate = (float) TenantDatabase::table('currencies')->where('id', $currencyId)->value('exchange_rate');
        return is_finite($rate) && $rate > 0 ? $rate : 1.0;
    }

    private function postCashPurchase(object $expense, object $cash, int $amountCents, array $data): void
    {
        $tenantId = TenantContext::id();
        $currency = DB::table('currencies')
            ->where('code', $data['currency_code'])
            ->where('is_active', true)
            ->first();
        abort_unless($currency, 422, 'العملة المحددة غير مفعلة.');

        $amount = number_format($amountCents / 100, 2, '.', '');
        $exchangeRate = (string) $currency->code === 'EGP'
            ? 1.0
            : $this->currencyExchangeRate((int) $currency->id);
        $baseAmount = number_format(round($amountCents * $exchangeRate) / 100, 2, '.', '');
        $now = now();
        $movementNo = 'PUR-'.str_replace('-', '', $data['request_key']);
        $entryId = TenantDatabase::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => $movementNo,
            'entry_date' => $data['purchase_date'],
            'description' => 'شراء نقدي من مورد',
            'region' => $data['region'],
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_by' => auth()->id(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $journalLines = [
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $expense->id,
                'debit' => $baseAmount,
                'credit' => 0,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $cash->id,
                'debit' => 0,
                'credit' => $baseAmount,
            ],
        ];
        if (Schema::hasColumn('journal_lines', 'currency_id')
            && Schema::hasColumn('journal_lines', 'currency_amount')) {
            $journalLines = array_map(fn (array $line): array => $line + [
                'currency_id' => (int) $currency->id,
                'currency_amount' => $amount,
                'exchange_rate' => $exchangeRate,
            ], $journalLines);
        }
        TenantDatabase::table('journal_lines')->insert($journalLines);
    }

    private function moneyToCents(string $amount): int
    {
        $parts = explode('.', $amount, 2);
        $whole = (int) ($parts[0] ?: 0);
        $fraction = str_pad($parts[1] ?? '0', 2, '0');

        return $whole * 100 + (int) substr($fraction, 0, 2);
    }

    private function assertPurchaseTenant(SupplierPurchase $purchase): void
    {
        abort_unless(TenantContext::isInitialized()
            && TenantContext::id() !== null
            && (int) $purchase->tenant_id === TenantContext::id(), 404);
    }

    private function pageData(array $data): array
    {
        $settings = TenantDatabase::table('settings')->pluck('value', 'key');

        return $data + [
            'user' => auth()->user(),
            'companyName' => $settings->get('company_name', 'النظام المحاسبي المتكامل'),
            'roleName' => 'مدير النظام',
        ];
    }
}
