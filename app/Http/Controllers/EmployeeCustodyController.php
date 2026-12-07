<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmployeeCustodyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeCustodyController extends Controller
{
    private const CURRENCY_CODES = ['EGP', 'EUR', 'GBP', 'USD'];

    public function index(Request $request, EmployeeCustodyService $custody)
    {
        $data = $request->validate([
            'employee_id' => ['nullable', 'integer'],
        ]);

        $employees = \App\Support\TenantDatabase::table('users')
            ->leftJoin('staff_profiles', 'staff_profiles.user_id', '=', 'users.id')
            ->where('users.role', 'staff')
            ->select('users.id', 'users.name', 'users.username', 'staff_profiles.phone', 'staff_profiles.position')
            ->orderBy('users.name')
            ->get();

        $employee = null;
        $sales = collect();
        $deposits = collect();
        $egpCurrencyId = DB::table('currencies')->where('code', 'EGP')->value('id');
        $currencies = DB::table('currencies')
            ->where('is_active', true)
            ->whereIn('code', self::CURRENCY_CODES)
            ->get(['id', 'code', 'name', 'symbol'])
            ->sortBy(fn ($currency) => array_search($currency->code, self::CURRENCY_CODES, true))
            ->values();
        $cashAccounts = collect();
        if (Schema::hasColumn('accounts', 'is_cashbox')
            && Schema::hasColumn('accounts', 'is_active')
            && Schema::hasColumn('accounts', 'currency_id')) {
            $cashAccounts = \App\Support\TenantDatabase::table('accounts')
                ->where('type', 'أصول')
                ->where('is_cashbox', true)
                ->where('is_active', true)
                ->orderBy('acc_no')
                ->get(['id', 'acc_no', 'name', 'currency_id'])
                ->each(function ($account) use ($egpCurrencyId): void {
                    $account->denomination_currency_id = $account->currency_id === null
                        ? (int) $egpCurrencyId
                        : (int) $account->currency_id;
                });
        }
        $currencyBalances = $currencies->mapWithKeys(fn ($currency) => [
            (int) $currency->id => [
                'currency' => $currency,
                'sales_total' => 0.0,
                'collected' => 0.0,
                'deposited' => 0.0,
                'balance' => 0.0,
            ],
        ])->all();

        if (! empty($data['employee_id'])) {
            $employee = User::query()
                ->where('role', 'staff')
                ->findOrFail($data['employee_id']);
            $employeeProfile = \App\Support\TenantDatabase::table('staff_profiles')
                ->leftJoin('departments', 'departments.id', '=', 'staff_profiles.department_id')
                ->where('staff_profiles.user_id', $employee->id)
                ->first([
                    'staff_profiles.phone',
                    'staff_profiles.position',
                    'departments.name as department_name',
                ]);

            $sales = \App\Support\TenantDatabase::table('operations')
                ->leftJoin('customers', 'customers.id', '=', 'operations.customer_id')
                ->leftJoin('trips', 'trips.id', '=', 'operations.id_trip')
                ->leftJoin('currencies', 'currencies.id', '=', 'operations.id_currency')
                ->where('operations.by_created', $employee->id)
                ->where('operations.status', 'complete')
                ->orderByDesc('operations.trip_date')
                ->orderByDesc('operations.id')
                ->get([
                    'operations.id',
                    'operations.booking_id',
                    'customers.name as customer_name',
                    'trips.name as trip_name',
                    'operations.trip_date',
                    'operations.trip_time',
                    'operations.totalamount',
                    'operations.amount_total',
                    'operations.amount_paid',
                    'operations.id_currency as currency_id',
                    'currencies.code as currency_code',
                    'currencies.symbol as currency_symbol',
                    'operations.status_payment',
                    'operations.accounting_entry_id',
                ]);

            foreach ($sales as $sale) {
                $sale->totalamount = round((float) $sale->amount_total, 2);
                $sale->collected_amount = $custody->nativeCollectedAmount(
                    (float) $sale->amount_total,
                    (float) $sale->amount_paid,
                );
                if (! $sale->currency_id && $egpCurrencyId !== null) {
                    $sale->currency_id = (int) $egpCurrencyId;
                    $sale->currency_code = $sale->currency_code ?: 'EGP';
                    $sale->currency_symbol = $sale->currency_symbol ?: 'ج.م';
                }
                $currencyId = (int) $sale->currency_id;
                if (isset($currencyBalances[$currencyId])) {
                    $currencyBalances[$currencyId]['sales_total'] += $sale->totalamount;
                    $currencyBalances[$currencyId]['collected'] += $sale->collected_amount;
                }
            }

            $depositQuery = \App\Support\TenantDatabase::table('employee_custody_deposits as deposits')
                ->leftJoin('users as receivers', 'receivers.id', '=', 'deposits.received_by')
                ->where('deposits.employee_id', $employee->id);
            if (Schema::hasColumn('employee_custody_deposits', 'currency_id')) {
                $depositQuery->leftJoin('currencies', 'currencies.id', '=', 'deposits.currency_id');
                $depositFields = [
                    'deposits.currency_id',
                    'currencies.code as currency_code',
                    'currencies.symbol as currency_symbol',
                ];
            } else {
                $depositFields = [
                    DB::raw((int) $egpCurrencyId.' as currency_id'),
                    DB::raw("'EGP' as currency_code"),
                    DB::raw("'ج.م' as currency_symbol"),
                ];
            }
            $deposits = $depositQuery
                ->orderByDesc('deposits.deposit_date')
                ->orderByDesc('deposits.id')
                ->get(array_merge([
                    'deposits.id',
                    'deposits.amount',
                    'deposits.deposit_date',
                    'deposits.region',
                    'deposits.notes',
                    'receivers.name as receiver_name',
                ], $depositFields));
            foreach ($deposits as $deposit) {
                $currencyId = (int) $deposit->currency_id;
                if (isset($currencyBalances[$currencyId])) {
                    $currencyBalances[$currencyId]['deposited'] += (float) $deposit->amount;
                }
            }
            foreach ($currencyBalances as &$currencyBalance) {
                $currencyBalance['sales_total'] = round($currencyBalance['sales_total'], 2);
                $currencyBalance['collected'] = round($currencyBalance['collected'], 2);
                $currencyBalance['deposited'] = round($currencyBalance['deposited'], 2);
                $currencyBalance['balance'] = round(max(
                    $currencyBalance['collected'] - $currencyBalance['deposited'],
                    0,
                ), 2);
            }
            unset($currencyBalance);
        }

        return view('admin.pages.employee_custody', [
            'user' => auth()->user(),
            'roleName' => [
                'admin' => 'مدير النظام',
                'accountant' => 'محاسب',
            ][auth()->user()->role] ?? '',
            'employees' => $employees,
            'employee' => $employee,
            'employeeProfile' => $employeeProfile ?? null,
            'sales' => $sales,
            'deposits' => $deposits,
            'currencies' => $currencies,
            'cashAccounts' => $cashAccounts,
            'currencyBalances' => $currencyBalances,
            'regions' => \App\Support\TenantDatabase::table('regions')->where('is_active', true)->orderBy('name')->pluck('name'),
            'selectedEmployeeId' => $employee?->id,
        ]);
    }

    public function deposit(Request $request, EmployeeCustodyService $custody)
    {
        $this->assertCurrencyDepositSchemaReady();
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'tenant_exists:users,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'currency_id' => ['required', 'integer', Rule::exists('currencies', 'id')->where('is_active', true)],
            'cash_account_id' => ['required', 'integer'],
            'deposit_date' => ['required', 'date'],
            'region' => ['required', 'string', 'tenant_exists:regions,name'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($data, $custody): void {
            $employee = User::query()
                ->where('role', 'staff')
                ->whereKey($data['employee_id'])
                ->lockForUpdate()
                ->first();

            if (! $employee) {
                throw ValidationException::withMessages([
                    'employee_id' => 'الموظف المحدد غير موجود.',
                ]);
            }

            $region = \App\Support\TenantDatabase::table('regions')
                ->where('name', $data['region'])
                ->where('is_active', true)
                ->first();
            if (! $region) {
                throw ValidationException::withMessages([
                    'region' => 'المنطقة المحددة غير مفعّلة.',
                ]);
            }

            $currency = DB::table('currencies')
                ->where('id', $data['currency_id'])
                ->where('is_active', true)
                ->whereIn('code', self::CURRENCY_CODES)
                ->first(['id', 'code', 'symbol']);
            if (! $currency) {
                throw ValidationException::withMessages([
                    'currency_id' => 'اختر عملة مفعّلة من العملات الأربع المعتمدة.',
                ]);
            }
            $cashAccountId = $custody->cashAccountId((int) $data['cash_account_id'], (int) $currency->id);

            $sales = \App\Support\TenantDatabase::table('operations')
                ->where('by_created', $employee->id)
                ->where('status', 'complete')
                ->where(function ($query) use ($currency): void {
                    $query->where('id_currency', $currency->id);
                    if ($currency->code === 'EGP') {
                        $query->orWhereNull('id_currency');
                    }
                })
                ->get(['amount_total', 'amount_paid']);

            $collectedTotal = $sales->sum(fn ($sale) => $custody->nativeCollectedAmount(
                (float) $sale->amount_total,
                (float) $sale->amount_paid,
            ));
            $depositedTotal = (float) \App\Support\TenantDatabase::table('employee_custody_deposits')
                ->where('employee_id', $employee->id)
                ->where('currency_id', $currency->id)
                ->sum('amount');
            $balance = round($collectedTotal - $depositedTotal, 2);
            $amount = round((float) $data['amount'], 2);

            if ($amount > $balance) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ أكبر من رصيد عهدة الموظف المتاح ('.number_format(max($balance, 0), 2).' '.$currency->code.').',
                ]);
            }

            $rate = $currency->code === 'EGP'
                ? 1.0
                : app(\App\Services\SplitCurrencyPaymentAccountingService::class)->activeRate((int) $currency->id);
            $baseAmount = round($amount * $rate, 2);
            if ($baseAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'قيمة المبلغ بالجنيه المصري بعد التحويل يجب أن تكون أكبر من صفر.',
                ]);
            }
            $depositId = \App\Support\TenantDatabase::table('employee_custody_deposits')->insertGetId([
                'employee_id' => $employee->id,
                'received_by' => auth()->id(),
                'amount' => $amount,
                'currency_id' => $currency->id,
                'cash_account_id' => $cashAccountId,
                'base_amount' => $baseAmount,
                'exchange_rate' => $rate,
                'deposit_date' => $data['deposit_date'],
                'region' => $region->name,
                'notes' => $data['notes'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $now = now();
            $entryId = \App\Support\TenantDatabase::table('journal_entries')->insertGetId([
                'movement_no' => 'CUSTODY-'.$depositId,
                'entry_date' => $data['deposit_date'],
                'description' => "توريد عهدة الموظف {$employee->name} للصندوق",
                'region' => $region->name,
                'status' => 'posted',
                'entry_type' => 'تسوية',
                'created_by' => auth()->id(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            \App\Support\TenantDatabase::table('journal_lines')->insert([
                [
                    'entry_id' => $entryId,
                    'account_id' => $cashAccountId,
                    'debit' => $baseAmount,
                    'credit' => 0,
                    'currency_id' => $currency->id,
                    'currency_amount' => $amount,
                    'exchange_rate' => $rate,
                ],
                [
                    'entry_id' => $entryId,
                    'account_id' => $custody->employeeAccountId($employee->id, $employee->name),
                    'debit' => 0,
                    'credit' => $baseAmount,
                    'currency_id' => $currency->id,
                    'currency_amount' => $amount,
                    'exchange_rate' => $rate,
                ],
            ]);

            \App\Support\TenantDatabase::table('employee_custody_deposits')->where('id', $depositId)->update([
                'journal_entry_id' => $entryId,
                'updated_at' => $now,
            ]);
            \App\Support\TenantDatabase::table('audit_log')->insert([
                'user' => auth()->user()->name,
                'action' => 'توريد عهدة موظف للصندوق',
                'details' => "{$employee->name} — {$amount} {$currency->code} — {$baseAmount} EGP — CUSTODY-{$depositId}",
                'at' => $now,
            ]);
        });

        return redirect()
            ->route('employee-custody.index', ['employee_id' => $data['employee_id']])
            ->with('status', 'تم استلام المبلغ وتسجيله في الصندوق.');
    }

    private function assertCurrencyDepositSchemaReady(): void
    {
        $requiredDepositColumns = ['currency_id', 'cash_account_id', 'base_amount', 'exchange_rate'];
        $requiredJournalColumns = ['currency_id', 'currency_amount', 'exchange_rate'];
        if (! Schema::hasTable('employee_custody_deposits')
            || ! Schema::hasTable('journal_lines')
            || ! Schema::hasTable('tenant_currency_rates')
            || ! Schema::hasColumn('operations', 'id_currency')
            || ! Schema::hasColumn('accounts', 'currency_id')
            || ! Schema::hasColumn('accounts', 'is_active')
            || ! Schema::hasColumn('accounts', 'is_cashbox')
            || ! Schema::hasColumn('tenant_currency_rates', 'tenant_id')
            || ! Schema::hasColumn('tenant_currency_rates', 'currency_id')
            || ! Schema::hasColumn('tenant_currency_rates', 'exchange_rate')
            || array_filter($requiredDepositColumns, fn (string $column) => ! Schema::hasColumn('employee_custody_deposits', $column))
            || array_filter($requiredJournalColumns, fn (string $column) => ! Schema::hasColumn('journal_lines', $column))) {
            abort(503, 'Employee custody currency accounting is not installed. Run the required database migrations first.');
        }
    }
}
