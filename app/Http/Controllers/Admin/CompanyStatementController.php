<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CompanyCollectionBalanceService;
use App\Services\CompanyCollectionTransferService;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CompanyStatementController extends Controller
{
    public function index(Request $request)
    {
        $input = Validator::make($request->query(), [
            'company_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])->validate();

        $tenantId = TenantContext::id();
        abort_unless($tenantId !== null, 403);

        $companies = DB::table('companies')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'status']);

        $selectedCompany = null;
        $currencySummaries = collect();
        $bookingDetails = null;
        $unassignedCurrencyBookings = 0;
        $collectionBalance = [];
        $collectionCurrencies = collect();
        $companyDeposits = collect();
        $cashboxAccounts = collect();
        $transferFeatureAvailable = $this->transferSchemaReady();

        if (! empty($input['company_id'])) {
            $selectedCompany = DB::table('companies')
                ->where('tenant_id', $tenantId)
                ->where('id', $input['company_id'])
                ->first(['id', 'name', 'email', 'status']);

            abort_unless($selectedCompany !== null, 404);

            $bookingDetails = DB::table('operations as o')
                ->join('companies as company', function ($join) use ($tenantId): void {
                    $join->on('company.id', '=', 'o.id_company')
                        ->whereColumn('company.tenant_id', 'o.tenant_id')
                        ->where('company.tenant_id', $tenantId);
                })
                ->leftJoin('customers as customer', function ($join) use ($tenantId): void {
                    $join->on('customer.id', '=', 'o.customer_id')
                        ->whereColumn('customer.tenant_id', 'o.tenant_id')
                        ->where('customer.tenant_id', $tenantId);
                })
                ->leftJoin('trips as trip', function ($join) use ($tenantId): void {
                    $join->on('trip.id', '=', 'o.id_trip')
                        ->whereColumn('trip.tenant_id', 'o.tenant_id')
                        ->where('trip.tenant_id', $tenantId);
                })
                ->leftJoin('currencies as currency', 'currency.id', '=', 'o.id_currency')
                ->where('o.tenant_id', $tenantId)
                ->where('o.id_company', $selectedCompany->id)
                ->orderByDesc('o.trip_date')
                ->orderByDesc('o.id')
                ->paginate(25, [
                    'o.booking_id AS booking_id',
                    'customer.name AS customer_name',
                    'trip.name AS trip_name',
                    'o.trip_date AS trip_date',
                    'o.adults AS adults',
                    'o.children AS children',
                    'o.infants AS infants',
                    'currency.code AS currency_code',
                    'currency.symbol AS currency_symbol',
                    'o.amount_total AS amount_total',
                    'o.amount_paid AS amount_paid',
                    'o.amount_remaining AS amount_remaining',
                    'o.booking_status AS booking_status',
                    'o.status_payment AS status_payment',
                    'o.status AS operation_status',
                ], 'page', (int) ($input['page'] ?? 1))
                ->appends(['company_id' => $selectedCompany->id]);

            $bookingDetails->getCollection()->transform(function ($booking): object {
                foreach (['amount_total', 'amount_paid', 'amount_remaining'] as $amountField) {
                    $booking->{$amountField} = number_format((float) $booking->{$amountField}, 2, '.', '');
                }

                return $booking;
            });

            if ($request->expectsJson()) {
                return response()->json([
                    'html' => view('admin.pages.partials.company-booking-rows', [
                        'bookings' => $bookingDetails,
                    ])->render(),
                    'nextPageUrl' => $bookingDetails->nextPageUrl(),
                    'hasMore' => $bookingDetails->hasMorePages(),
                    'summary' => __('عرض :from إلى :to من أصل :total حجز', [
                        'from' => number_format($bookingDetails->firstItem() ?? 0),
                        'to' => number_format($bookingDetails->lastItem() ?? 0),
                        'total' => number_format($bookingDetails->total()),
                    ]),
                ]);
            }

            if ($transferFeatureAvailable) {
                $collectionBalance = app(CompanyCollectionBalanceService::class)
                    ->forCompany((int) $selectedCompany->id);
                $currencyColumns = ['id', 'code'];
                if (Schema::hasColumn('currencies', 'name')) {
                    $currencyColumns[] = 'name';
                }
                if (Schema::hasColumn('currencies', 'symbol')) {
                    $currencyColumns[] = 'symbol';
                }
                $currencyQuery = TenantDatabase::table('currencies')
                    ->whereIn('code', ['EGP', 'EUR', 'GBP', 'USD']);
                if (Schema::hasColumn('currencies', 'is_active')) {
                    $currencyQuery->where('is_active', true);
                }
                $collectionCurrencies = $currencyQuery
                    ->get($currencyColumns)
                    ->sortBy(function ($currency): int {
                        return match ((string) $currency->code) {
                            'EGP' => 1,
                            'EUR' => 2,
                            'GBP' => 3,
                            'USD' => 4,
                            default => 99,
                        };
                    })
                    ->values();
                $cashboxAccounts = TenantDatabase::table('accounts')
                    ->where('is_active', true)
                    ->where('is_cashbox', true)
                    ->where('type', 'أصول')
                    ->where('acc_no', '<>', '1201')
                    ->where('acc_no', 'not like', 'COM-%')
                    ->where('acc_no', 'not like', 'EMP-%')
                    ->orderBy('acc_no')
                    ->get(['id', 'acc_no', 'name']);
                $companyDeposits = TenantDatabase::table('company_collection_deposits as deposit')
                    ->leftJoin('accounts as source', function ($join) use ($tenantId): void {
                        $join->on('source.id', '=', 'deposit.source_account_id')
                            ->whereColumn('source.tenant_id', 'deposit.tenant_id')
                            ->where('source.tenant_id', $tenantId);
                    })
                    ->leftJoin('accounts as destination', function ($join) use ($tenantId): void {
                        $join->on('destination.id', '=', 'deposit.destination_account_id')
                            ->whereColumn('destination.tenant_id', 'deposit.tenant_id')
                            ->where('destination.tenant_id', $tenantId);
                    })
                    ->leftJoin('currencies as currency', 'currency.id', '=', 'deposit.currency_id')
                    ->leftJoin('users as receiver', function ($join) use ($tenantId): void {
                        $join->on('receiver.id', '=', 'deposit.received_by')
                            ->whereColumn('receiver.tenant_id', 'deposit.tenant_id')
                            ->where('receiver.tenant_id', $tenantId);
                    })
                    ->leftJoin('journal_entries as entry', function ($join) use ($tenantId): void {
                        $join->on('entry.id', '=', 'deposit.journal_entry_id')
                            ->whereColumn('entry.tenant_id', 'deposit.tenant_id')
                            ->where('entry.tenant_id', $tenantId);
                    })
                    ->where('company_id', $selectedCompany->id)
                    ->orderByDesc('deposit.deposit_date')
                    ->orderByDesc('deposit.id')
                    ->get([
                        'deposit.id',
                        'deposit.amount',
                        'deposit.deposit_date',
                        'deposit.reference_number',
                        'deposit.notes',
                        'deposit.journal_entry_id',
                        'deposit.created_at',
                        'source.acc_no as source_account_number',
                        'source.name as source_account_name',
                        'destination.acc_no as destination_account_number',
                        'destination.name as destination_account_name',
                        'currency.code as currency_code',
                        'receiver.name as received_by_name',
                        'entry.movement_no as journal_reference',
                    ]);
            }

            $unassignedCurrencyBookings = DB::table('operations as o')
                ->leftJoin('currencies as currency', 'currency.id', '=', 'o.id_currency')
                ->where('o.tenant_id', $tenantId)
                ->where('o.id_company', $selectedCompany->id)
                ->whereNull('currency.code')
                ->count();

            $currencySummaries = DB::table('operations as o')
                ->leftJoin('currencies as currency', 'currency.id', '=', 'o.id_currency')
                ->where('o.tenant_id', $tenantId)
                ->where('o.id_company', $selectedCompany->id)
                ->whereNotNull('currency.code')
                ->selectRaw(
                    'currency.code AS currency_code, currency.symbol AS currency_symbol, COUNT(*) AS bookings, '.
                    'COALESCE(SUM(o.amount_total), 0) AS amount_total, '.
                    'COALESCE(SUM(o.amount_paid), 0) AS amount_paid, '.
                    'COALESCE(SUM(o.amount_remaining), 0) AS amount_remaining'
                )
                ->groupBy('currency.id', 'currency.code', 'currency.symbol')
                ->orderBy('currency.code')
                ->get()
                ->map(function ($summary): object {
                    $summary->bookings = (int) $summary->bookings;
                    foreach (['amount_total', 'amount_paid', 'amount_remaining'] as $amountField) {
                        $summary->{$amountField} = number_format((float) $summary->{$amountField}, 2, '.', '');
                    }

                    return $summary;
                });

        }

        return view('admin.pages.company_statements', [
            'user' => $request->user(),
            'roleName' => $request->user()->role,
            'companies' => $companies,
            'selectedCompany' => $selectedCompany,
            'currencySummaries' => $currencySummaries,
            'unassignedCurrencyBookings' => $unassignedCurrencyBookings,
            'bookingDetails' => $bookingDetails,
            'collectionBalance' => $collectionBalance,
            'collectionCurrencies' => $collectionCurrencies,
            'companyDeposits' => $companyDeposits,
            'cashboxAccounts' => $cashboxAccounts,
            'transferFeatureAvailable' => $transferFeatureAvailable,
            'requestKey' => (string) Str::uuid(),
            'companyToken' => $selectedCompany
                ? $this->companyToken($tenantId, (int) $request->user()->id, (int) $selectedCompany->id)
                : null,
        ]);
    }

    public function transfer(Request $request, CompanyCollectionTransferService $transfers)
    {
        abort_unless(
            $this->transferSchemaReady(),
            503,
            'Company collection transfers are unavailable until the approved account-linking schema is applied.'
        );

        $data = $request->validate([
            'company_id' => ['required', 'integer', 'tenant_exists:companies,id'],
            'company_token' => ['required', 'string', 'size:64'],
            'currency_id' => ['sometimes', 'nullable', 'integer', 'tenant_exists:currencies,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'destination_account_id' => ['required', 'integer', 'tenant_exists:accounts,id'],
            'deposit_date' => ['required', 'date'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'request_key' => ['required', 'uuid'],
        ]);
        if (! hash_equals(
            $this->companyToken(
                (int) TenantContext::id(),
                (int) $request->user()->id,
                (int) $data['company_id'],
            ),
            $data['company_token'],
        )) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'company_id' => 'الشركة لا تطابق كشف الحساب الذي تم فتحه.',
            ]);
        }

        $deposit = $transfers->transfer($data);

        return redirect()
            ->route('accounting.company-statements', ['company_id' => $deposit->company_id])
            ->with('status', $deposit->replayed
                ? 'تم تأكيد طلب التحصيل السابق دون إنشاء حركة مكررة.'
                : 'تم تسجيل التحصيل وترحيل قيده.');
    }

    private function transferSchemaReady(): bool
    {
        return app(CompanyCollectionBalanceService::class)->schemaReady();
    }

    private function companyToken(int $tenantId, int $userId, int $companyId): string
    {
        return hash_hmac('sha256', "{$tenantId}:{$userId}:{$companyId}", (string) config('app.key'));
    }
}
