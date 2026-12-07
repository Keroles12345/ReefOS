<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\SupplierAccountingService;
use App\Support\TenantDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class SupplierAccountingController extends Controller
{
    public function __construct(private SupplierAccountingService $accounting)
    {
    }

    public function linkAccount(Supplier $supplier)
    {
        $this->assertSupplierTenant($supplier);
        $this->accounting->ensureAccountForSupplier($supplier);

        return redirect()->route('accounting.suppliers')->with('status', 'تم ربط حساب المورد بنجاح.');
    }

    public function statement(Request $request, Supplier $supplier)
    {
        $this->assertSupplierTenant($supplier);
        $this->accounting->assertSchemaReady();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'currency_code' => ['nullable', 'in:EGP,EUR,GBP,USD'],
        ]);
        if (! empty($data['from']) && ! empty($data['to']) && $data['from'] > $data['to']) {
            throw ValidationException::withMessages(['to' => 'تاريخ النهاية يجب أن يكون بعد تاريخ البداية.']);
        }

        $account = $supplier->account;
        if (! $account || ! (bool) $account->is_supplier_account || $account->type !== 'خصوم') {
            abort(409, 'حساب المورد غير مربوط أو غير صالح. اربط الحساب قبل عرض الكشف.');
        }

        $ledgerRequest = Request::create('/api/ledger', 'GET', array_filter([
            'acc_no' => $account->acc_no,
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
        ], fn ($value) => $value !== null && $value !== ''));
        $ledger = app(AccountingController::class)->ledger($ledgerRequest)->getData(true);
        abort_if(isset($ledger['error']), 404);

        $transactionQuery = TenantDatabase::table('supplier_transactions as st')
            ->join('journal_entries as je', function ($join): void {
                $join->on('je.id', '=', 'st.journal_entry_id')
                    ->on('je.tenant_id', '=', 'st.tenant_id');
            })
            ->leftJoin('currencies as currency', 'currency.id', '=', 'st.currency_id')
            ->where('st.supplier_id', $supplier->id)
            ->when(! empty($data['currency_code']), function ($query) use ($data): void {
                $query->whereExists(function ($currency) use ($data): void {
                    $currency->selectRaw('1')
                        ->from('currencies')
                        ->whereColumn('currencies.id', 'st.currency_id')
                        ->where('currencies.code', $data['currency_code']);
                });
            })
            ->when(! empty($data['from']), fn ($query) => $query->where('je.entry_date', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($query) => $query->where('je.entry_date', '<=', $data['to']));
        $transactionColumns = [
            'st.*',
            'je.movement_no',
            'currency.code as currency_code',
        ];
        if (Schema::hasColumn('supplier_transactions', 'source_operation_id')
            && Schema::hasTable('operations')
            && Schema::hasTable('trips')
            && Schema::hasColumns('operations', ['tenant_id', 'id_trip', 'booking_id', 'trip_date'])
            && Schema::hasColumns('trips', ['tenant_id', 'name'])) {
            $transactionQuery
                ->leftJoin('operations as operation', function ($join): void {
                    $join->on('operation.id', '=', 'st.source_operation_id')
                        ->on('operation.tenant_id', '=', 'st.tenant_id');
                })
                ->leftJoin('trips as trip', function ($join): void {
                    $join->on('trip.id', '=', 'operation.id_trip')
                        ->on('trip.tenant_id', '=', 'operation.tenant_id');
                });
            $transactionColumns = [
                ...$transactionColumns,
                'operation.booking_id as booking_id',
                'operation.trip_date as operation_trip_date',
                'trip.name as operation_trip_name',
            ];
        }
        $transactions = $transactionQuery->get($transactionColumns)
            ->keyBy('movement_no');
        $reversedIds = TenantDatabase::table('supplier_transactions')
            ->where('supplier_id', $supplier->id)
            ->whereNotNull('reversal_of_id')
            ->pluck('reversal_of_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $rows = collect($ledger['rows'])->map(function (array $row) use ($transactions, $reversedIds): array {
            $transaction = $transactions->get($row['movement_no']);
            $resourceLabel = match ($transaction->resource_type ?? null) {
                'boat' => 'مركب',
                'vehicle' => 'عربية',
                default => null,
            };
            $description = (string) ($row['description'] ?? '');
            if ($transaction && ! empty($transaction->source_assignment_id) && $resourceLabel !== null
                && ! str_contains($description, '('.$resourceLabel.')')) {
                $description = $description === ''
                    ? 'تكلفة عملية للمورد ('.$resourceLabel.')'
                    : $description.' ('.$resourceLabel.')';
            }

            return array_replace($row, [
                'description' => $description,
                'payable_balance' => round(-1 * (float) $row['balance'], 2),
                'transaction' => $transaction,
                'can_reverse' => $transaction
                    && $transaction->transaction_type !== 'reversal'
                    && ! in_array((int) $transaction->id, $reversedIds, true),
                'reverse_request_key' => (string) Str::uuid(),
            ]);
        });
        if (! empty($data['currency_code'])) {
            $rows = $rows->filter(fn (array $row): bool =>
                $row['transaction'] !== null
                && (string) $row['transaction']->currency_code === $data['currency_code']
            )->values();
        }
        $statement = [
            'opening' => round(-1 * (float) $ledger['opening'], 2),
            'debit' => $ledger['totals']['debit'],
            'credit' => $ledger['totals']['credit'],
            'closing' => round(-1 * (float) $ledger['totals']['balance'], 2),
        ];
        if (! empty($data['currency_code'])) {
            $lastRow = $rows->last();
            $statement = [
                'opening' => 0.0,
                'debit' => round((float) $rows->sum('debit'), 2),
                'credit' => round((float) $rows->sum('credit'), 2),
                'closing' => $lastRow ? round((float) $lastRow['payable_balance'], 2) : 0.0,
            ];
        }

        return view('admin.pages.supplier-statement', $this->pageData([
            'supplier' => $supplier,
            'account' => $account,
            'rows' => $rows,
            'statement' => $statement,
            'from' => $data['from'] ?? '',
            'to' => $data['to'] ?? '',
            'currencyCode' => $data['currency_code'] ?? '',
            'currencies' => $this->standardCurrencies(),
        ]));
    }

    public function exportStatement(Request $request, Supplier $supplier)
    {
        $this->assertSupplierTenant($supplier);
        $this->accounting->assertSchemaReady();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'currency_code' => ['nullable', 'in:EGP,EUR,GBP,USD'],
        ]);
        if (! empty($data['from']) && ! empty($data['to']) && $data['from'] > $data['to']) {
            throw ValidationException::withMessages(['to' => 'تاريخ النهاية يجب أن يكون بعد تاريخ البداية.']);
        }

        $account = $supplier->account;
        abort_unless($account && (bool) $account->is_supplier_account && $account->type === 'خصوم', 409);

        return app(AccountingController::class)->exportLedger(Request::create('/ledger/export.xlsx', 'GET', array_filter([
            'acc_no' => $account->acc_no,
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
        ], fn ($value) => $value !== null && $value !== '')));
    }

    public function createTransaction(Supplier $supplier, string $type)
    {
        $this->assertSupplierTenant($supplier);
        $this->accounting->assertSchemaReady();
        abort_unless(in_array($type, ['liability', 'payment', 'opening', 'adjustment'], true), 404);
        $account = $supplier->account;
        abort_unless($account && (bool) $account->is_supplier_account && $account->type === 'خصوم', 409);

        $allowedTypes = match ($type) {
            'payment' => ['أصول'],
            'opening' => ['حقوق ملكية'],
            'liability' => ['أصول', 'مصروفات'],
            'adjustment' => ['أصول', 'مصروفات', 'إيرادات'],
        };
        $accounts = TenantDatabase::table('accounts')
            ->whereIn('type', $allowedTypes)
            ->where('is_active', true)
            ->where('is_supplier_account', false)
            ->where('is_supplier_payables_parent', false)
            ->whereNotIn('acc_no', ['1201'])
            ->where('acc_no', 'not like', 'COM-%')
            ->where('acc_no', 'not like', 'EMP-%')
            ->when($type === 'payment', fn ($query) => $query->where('is_cashbox', true))
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'type', 'currency_id']);
        $regions = TenantDatabase::table('regions')->where('is_active', true)->orderBy('name')->pluck('name');

        return view('admin.pages.supplier-transaction', $this->pageData([
            'supplier' => $supplier,
            'type' => $type,
            'accounts' => $accounts,
            'regions' => $regions,
            'currentPayable' => $this->accounting->postedPayableCents((int) $account->id) / 100,
            'requestKey' => (string) Str::uuid(),
            'currencies' => $this->standardCurrencies(),
        ]));
    }

    public function storeTransaction(Request $request, Supplier $supplier, string $type)
    {
        abort_unless(in_array($type, ['liability', 'payment', 'opening', 'adjustment'], true), 404);
        $data = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'currency_code' => ['required', 'in:EGP,EUR,GBP,USD'],
            'counterpart_account_id' => ['required', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'region' => [
                'required',
                'string',
                'max:100',
                \Illuminate\Validation\Rule::exists('regions', 'name')
                    ->where('tenant_id', \App\Support\TenantContext::id())
                    ->where('is_active', true),
            ],
            'direction' => [$type === 'adjustment' ? 'required' : 'nullable', 'in:increase,decrease'],
            'request_key' => ['required', 'uuid'],
            'return_to' => [$type === 'payment' ? 'sometimes' : 'prohibited', 'in:booking_statement'],
        ]);
        $returnToBookingStatement = $type === 'payment'
            && ($data['return_to'] ?? null) === 'booking_statement';
        unset($data['return_to']);

        $result = $this->accounting->postTransaction($supplier, $type, $data);
        $message = $result->replayed ? 'تم تأكيد الحركة المسجلة مسبقًا.' : 'تم ترحيل الحركة إلى حساب المورد.';

        if ($returnToBookingStatement) {
            return redirect()->route('accounting.suppliers.booking-statements', [
                'supplier_id' => $supplier->id,
            ])->with('status', $message);
        }

        return redirect()->route('accounting.suppliers.statement', [$supplier, 'from' => $data['transaction_date']])
            ->with('status', $message);
    }

    public function reverse(Request $request, Supplier $supplier, int $transaction)
    {
        $data = $request->validate([
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['required', 'string', 'max:500'],
            'request_key' => ['required', 'uuid'],
        ]);
        $this->accounting->reverse($supplier, $transaction, $data);

        return redirect()->route('accounting.suppliers.statement', $supplier)
            ->with('status', 'تم ترحيل قيد العكس دون تعديل القيد الأصلي.');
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
        $query = TenantDatabase::table('currencies')
            ->whereIn('code', ['EGP', 'EUR', 'GBP', 'USD']);
        if (Schema::hasColumn('currencies', 'is_active')) {
            $query->where('is_active', true);
        }

        return $query
            ->orderByRaw("CASE code WHEN 'EGP' THEN 1 WHEN 'EUR' THEN 2 WHEN 'GBP' THEN 3 WHEN 'USD' THEN 4 ELSE 5 END")
            ->get($columns);
    }

    private function assertSupplierTenant(Supplier $supplier): void
    {
        abort_unless(
            \App\Support\TenantContext::isInitialized()
                && \App\Support\TenantContext::id() !== null
                && (int) $supplier->tenant_id === \App\Support\TenantContext::id(),
            404,
        );
    }
}
