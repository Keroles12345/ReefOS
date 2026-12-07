<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SupplierBookingStatementController extends Controller
{
    public function index(Request $request, SupplierAccountingService $accounting)
    {
        $input = $request->validate([
            'supplier_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'assigned_page' => ['sometimes', 'integer', 'min:1'],
            'cost_page' => ['sometimes', 'integer', 'min:1'],
            'payment_page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $tenantId = TenantContext::id();
        abort_unless(TenantContext::isInitialized() && $tenantId !== null, 403);

        $suppliers = TenantDatabase::table('suppliers')
            ->orderBy('name')
            ->get(['id', 'name', 'status']);
        $selectedSupplier = null;
        $bookingCosts = null;
        $bookingCount = 0;
        $costEntryCount = 0;
        $totalBookingCosts = 0.0;
        $currentPayable = null;
        $totalPostedSupplierCredits = null;
        $totalPostedSupplierDebits = null;
        $paymentPanelReady = false;
        $paymentReadinessMessage = null;
        $paymentAccounts = collect();
        $paymentRegions = collect();
        $paymentHistory = new LengthAwarePaginator([], 0, 25, (int) ($input['payment_page'] ?? 1), [
            'path' => $request->url(),
            'query' => $request->query(),
            'pageName' => 'payment_page',
        ]);
        $paymentRequestKey = null;
        $assignedBookingCount = 0;
        $assignedBookings = collect();
        $operationCostsAvailable = $this->operationCostsSchemaReady();

        if (! empty($input['supplier_id'])) {
            $selectedSupplier = TenantDatabase::table('suppliers')
                ->where('id', $input['supplier_id'])
                ->first(['id', 'name', 'status']);
            abort_unless($selectedSupplier !== null, 404);

            $assignedQuery = $this->assignedBookingQuery((int) $selectedSupplier->id, $tenantId);
            $assignedBookingCount = (clone $assignedQuery)->distinct()->count('o.id');
            $assignedBookings = (clone $assignedQuery)
                ->orderByDesc('o.trip_date')
                ->orderByDesc('o.id')
                ->orderByDesc('oa.id')
                ->paginate(25, ['*'], 'assigned_page')
                ->withQueryString();

            if (! $this->paymentPanelSchemaReady($accounting)) {
                $paymentReadinessMessage = 'مخطط محاسبة الموردين غير مكتمل، لذلك لا يمكن تسجيل أو عرض دفعات المورد.';
            } else {
                $supplierAccount = $this->validSupplierAccount((int) $selectedSupplier->id, $tenantId);
                if (! $supplierAccount) {
                    $paymentReadinessMessage = 'حساب المورد المرتبط غير موجود أو غير صالح ضمن الشركة الحالية.';
                } else {
                    $currentPayable = round(
                        $accounting->postedPayableCents((int) $supplierAccount->id) / 100,
                        2,
                    );
                    $supplierTotals = $this->postedSupplierTotals((int) $supplierAccount->id, $tenantId);
                    $totalPostedSupplierCredits = $supplierTotals['credits'];
                    $totalPostedSupplierDebits = $supplierTotals['debits'];
                    $paymentAccounts = TenantDatabase::table('accounts')
                        ->where('type', 'أصول')
                        ->where('is_active', true)
                        ->where('is_cashbox', true)
                        ->where('is_supplier_account', false)
                        ->where('is_supplier_payables_parent', false)
                        ->where('acc_no', '!=', '1201')
                        ->where('acc_no', 'not like', 'COM-%')
                        ->where('acc_no', 'not like', 'EMP-%')
                        ->orderBy('acc_no')
                        ->get(['id', 'acc_no', 'name', 'type', 'currency_id']);
                    $paymentRegions = TenantDatabase::table('regions')
                        ->where('is_active', true)
                        ->orderBy('name')
                        ->pluck('name');
                    $paymentHistory = $this->paymentHistoryQuery(
                        (int) $selectedSupplier->id,
                        (int) $supplierAccount->id,
                        $tenantId,
                    )
                        ->orderByDesc('je.entry_date')
                        ->orderByDesc('je.id')
                        ->paginate(25, ['*'], 'payment_page')
                        ->withQueryString();
                    $paymentHistory->getCollection()->transform(function ($row): object {
                        $row->amount = (float) $row->amount;
                        $row->is_reversed = (bool) $row->is_reversed;

                        return $row;
                    });
                    $paymentRequestKey = (string) Str::uuid();
                    $paymentPanelReady = true;
                }
            }

            if ($operationCostsAvailable) {
                $query = $this->bookingCostQuery((int) $selectedSupplier->id, $tenantId);
                $bookingCount = (clone $query)->distinct()->count('st.source_operation_id');
                $costEntryCount = (clone $query)->count();
                $totalBookingCosts = round((float) (clone $query)->sum('st.total_cost'), 2);
                $bookingCosts = (clone $query)
                    ->orderByDesc('o.trip_date')
                    ->orderByDesc('st.id')
                    ->paginate(25, ['*'], 'cost_page')
                    ->withQueryString();
            }
        }

        return view('admin.pages.supplier-booking-statements', [
            'user' => $request->user(),
            'roleName' => $request->user()?->role ?? 'admin',
            'suppliers' => $suppliers,
            'selectedSupplier' => $selectedSupplier,
            'assignedBookings' => $assignedBookings,
            'assignedBookingCount' => $assignedBookingCount,
            'bookingCosts' => $bookingCosts,
            'bookingCount' => $bookingCount,
            'costEntryCount' => $costEntryCount,
            'totalBookingCosts' => $totalBookingCosts,
            'currentPayable' => $currentPayable,
            'totalPostedSupplierCredits' => $totalPostedSupplierCredits,
            'totalPostedSupplierDebits' => $totalPostedSupplierDebits,
            'paymentPanelReady' => $paymentPanelReady,
            'paymentReadinessMessage' => $paymentReadinessMessage,
            'paymentAccounts' => $paymentAccounts,
            'paymentRegions' => $paymentRegions,
            'paymentHistory' => $paymentHistory,
            'paymentRequestKey' => $paymentRequestKey,
            'operationCostsAvailable' => $operationCostsAvailable,
            'currencies' => $this->standardCurrencies(),
        ]);
    }

    private function postedSupplierTotals(int $accountId, int $tenantId): array
    {
        $totals = DB::table('journal_lines as line')
            ->join('journal_entries as entry', function ($join): void {
                $join->on('entry.id', '=', 'line.entry_id')
                    ->on('entry.tenant_id', '=', 'line.tenant_id');
            })
            ->where('line.tenant_id', $tenantId)
            ->where('line.account_id', $accountId)
            ->where('entry.status', 'posted')
            ->selectRaw('COALESCE(SUM(line.credit), 0) AS credits')
            ->selectRaw('COALESCE(SUM(line.debit), 0) AS debits')
            ->first();

        return [
            'credits' => round((float) $totals->credits, 2),
            'debits' => round((float) $totals->debits, 2),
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

    private function paymentPanelSchemaReady(SupplierAccountingService $accounting): bool
    {
        return $accounting->schemaReady()
            && Schema::hasTable('journal_entries')
            && Schema::hasTable('journal_lines')
            && Schema::hasTable('users')
            && Schema::hasTable('regions')
            && Schema::hasColumns('supplier_transactions', [
                'tenant_id',
                'supplier_id',
                'journal_entry_id',
                'transaction_type',
                'reversal_of_id',
                'counterpart_account_id',
                'created_by',
                'reference_number',
                'notes',
            ])
            && Schema::hasColumns('journal_entries', ['tenant_id', 'entry_date', 'movement_no', 'status'])
            && Schema::hasColumns('journal_lines', ['tenant_id', 'entry_id', 'account_id', 'debit'])
            && Schema::hasColumns('accounts', [
                'tenant_id',
                'acc_no',
                'name',
                'type',
                'is_active',
                'is_cashbox',
                'is_supplier_account',
                'is_supplier_payables_parent',
                'parent_account_id',
            ])
            && Schema::hasColumns('regions', ['tenant_id', 'name', 'is_active'])
            && Schema::hasColumns('users', ['tenant_id', 'name']);
    }

    private function validSupplierAccount(int $supplierId, int $tenantId): ?object
    {
        return TenantDatabase::table('suppliers as s')
            ->join('accounts as a', function ($join): void {
                $join->on('a.id', '=', 's.account_id')
                    ->on('a.tenant_id', '=', 's.tenant_id');
            })
            ->join('accounts as parent', function ($join): void {
                $join->on('parent.id', '=', 'a.parent_account_id')
                    ->on('parent.tenant_id', '=', 'a.tenant_id');
            })
            ->where('s.id', $supplierId)
            ->where('s.tenant_id', $tenantId)
            ->where('a.type', 'خصوم')
            ->where('a.is_active', true)
            ->where('a.is_supplier_account', true)
            ->where('parent.acc_no', '2101')
            ->where('parent.name', 'الموردون (الدائنون)')
            ->where('parent.type', 'خصوم')
            ->where('parent.is_active', true)
            ->whereNull('parent.parent_account_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('accounts as marked_parent')
                    ->whereColumn('marked_parent.tenant_id', 'parent.tenant_id')
                    ->where('marked_parent.is_supplier_payables_parent', true)
                    ->whereColumn('marked_parent.id', '!=', 'parent.id');
            })
            ->first(['a.id', 'a.acc_no', 'a.name']);
    }

    private function paymentHistoryQuery(int $supplierId, int $supplierAccountId, int $tenantId)
    {
        $amounts = DB::table('journal_lines as supplier_line')
            ->join('journal_entries as supplier_entry', function ($join): void {
                $join->on('supplier_entry.id', '=', 'supplier_line.entry_id')
                    ->on('supplier_entry.tenant_id', '=', 'supplier_line.tenant_id');
            })
            ->where('supplier_line.tenant_id', $tenantId)
            ->where('supplier_line.account_id', $supplierAccountId)
            ->where('supplier_entry.status', 'posted')
            ->select([
                'supplier_line.tenant_id',
                'supplier_line.entry_id',
            ])
            ->selectRaw('SUM(supplier_line.debit) AS amount')
            ->groupBy('supplier_line.tenant_id', 'supplier_line.entry_id');

        $reversed = DB::table('supplier_transactions as reversal')
            ->join('journal_entries as reversal_entry', function ($join): void {
                $join->on('reversal_entry.id', '=', 'reversal.journal_entry_id')
                    ->on('reversal_entry.tenant_id', '=', 'reversal.tenant_id');
            })
            ->where('reversal.tenant_id', $tenantId)
            ->where('reversal.transaction_type', 'reversal')
            ->where('reversal_entry.status', 'posted')
            ->whereNotNull('reversal.reversal_of_id')
            ->select([
                'reversal.tenant_id',
                'reversal.supplier_id',
                'reversal.reversal_of_id as transaction_id',
            ])
            ->selectRaw('1 AS is_reversed')
            ->groupBy('reversal.tenant_id', 'reversal.supplier_id', 'reversal.reversal_of_id');

        return TenantDatabase::table('supplier_transactions as st')
            ->join('journal_entries as je', function ($join): void {
                $join->on('je.id', '=', 'st.journal_entry_id')
                    ->on('je.tenant_id', '=', 'st.tenant_id');
            })
            ->joinSub($amounts, 'posted_amount', function ($join): void {
                $join->on('posted_amount.entry_id', '=', 'st.journal_entry_id')
                    ->on('posted_amount.tenant_id', '=', 'st.tenant_id');
            })
            ->leftJoinSub($reversed, 'posted_reversal', function ($join): void {
                $join->on('posted_reversal.transaction_id', '=', 'st.id')
                    ->on('posted_reversal.tenant_id', '=', 'st.tenant_id')
                    ->on('posted_reversal.supplier_id', '=', 'st.supplier_id');
            })
            ->leftJoin('accounts as counterpart', function ($join): void {
                $join->on('counterpart.id', '=', 'st.counterpart_account_id')
                    ->on('counterpart.tenant_id', '=', 'st.tenant_id');
            })
            ->leftJoin('users as creator', function ($join): void {
                $join->on('creator.id', '=', 'st.created_by')
                    ->on('creator.tenant_id', '=', 'st.tenant_id');
            })
            ->where('st.tenant_id', $tenantId)
            ->where('st.supplier_id', $supplierId)
            ->where('st.transaction_type', 'payment')
            ->where('je.status', 'posted')
            ->where('posted_amount.amount', '>', 0)
            ->select([
                'je.entry_date as date',
                'posted_amount.amount as amount',
                'counterpart.acc_no as counterpart_account_number',
                'counterpart.name as counterpart_account_name',
                'st.reference_number',
                'creator.name as created_by_name',
                'je.movement_no',
                'st.notes',
            ])
            ->selectRaw('COALESCE(posted_reversal.is_reversed, 0) AS is_reversed');
    }

    private function assignedBookingQuery(int $supplierId, int $tenantId)
    {
        return TenantDatabase::table('operation_assignments as oa')
            ->join('operations as o', function ($join): void {
                $join->on('o.id', '=', 'oa.operation_id')
                    ->on('o.tenant_id', '=', 'oa.tenant_id');
            })
            ->leftJoin('trips as trip', function ($join): void {
                $join->on('trip.id', '=', 'o.id_trip')
                    ->on('trip.tenant_id', '=', 'o.tenant_id');
            })
            ->leftJoin('boats as boat', function ($join): void {
                $join->on('boat.id', '=', 'oa.resource_id')
                    ->on('boat.tenant_id', '=', 'oa.tenant_id');
            })
            ->leftJoin('vehicles as vehicle', function ($join): void {
                $join->on('vehicle.id', '=', 'oa.resource_id')
                    ->on('vehicle.tenant_id', '=', 'oa.tenant_id');
            })
            ->where('oa.tenant_id', $tenantId)
            ->where('o.status', 'complete')
            ->where(function ($query) use ($supplierId): void {
                $query->where(function ($query) use ($supplierId): void {
                    $query->where('oa.type', 'boat')
                        ->where('boat.supplier_id', $supplierId)
                        ->where('boat.ownership_type', 'external');
                })->orWhere(function ($query) use ($supplierId): void {
                    $query->where('oa.type', 'vehicle')
                        ->where('vehicle.supplier_id', $supplierId)
                        ->where('vehicle.ownership_type', 'external');
                });
            })
            ->when(
                Schema::hasColumn('operation_assignments', 'status'),
                fn ($query) => $query->where('oa.status', 'active'),
            )
            ->select([
                'o.id as operation_id',
                'o.booking_id',
                'o.trip_date',
                'trip.name as trip_name',
                'oa.id as assignment_id',
                'oa.type as resource_type',
                'boat.name as boat_name',
                'vehicle.name as vehicle_name',
            ])
            ->selectRaw("CASE WHEN oa.type = 'boat' THEN boat.name ELSE vehicle.name END as resource_name");
    }

    private function bookingCostQuery(int $supplierId, int $tenantId)
    {
        return TenantDatabase::table('supplier_transactions as st')
            ->join('journal_entries as cost_entry', function ($join): void {
                $join->on('cost_entry.id', '=', 'st.journal_entry_id')
                    ->on('cost_entry.tenant_id', '=', 'st.tenant_id');
            })
            ->join('operations as o', function ($join): void {
                $join->on('o.id', '=', 'st.source_operation_id')
                    ->on('o.tenant_id', '=', 'st.tenant_id')
                    ->on('o.accounting_entry_id', '=', 'st.operation_journal_entry_id');
            })
            ->join('journal_entries as operation_entry', function ($join): void {
                $join->on('operation_entry.id', '=', 'st.operation_journal_entry_id')
                    ->on('operation_entry.tenant_id', '=', 'st.tenant_id');
            })
            ->leftJoin('trips as trip', function ($join): void {
                $join->on('trip.id', '=', 'o.id_trip')
                    ->on('trip.tenant_id', '=', 'o.tenant_id');
            })
            ->where('st.tenant_id', $tenantId)
            ->where('st.supplier_id', $supplierId)
            ->where('st.transaction_type', 'liability')
            ->whereNotNull('st.source_operation_id')
            ->whereNotNull('st.source_assignment_id')
            ->where('cost_entry.status', 'posted')
            ->where('operation_entry.status', 'posted')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('supplier_transactions as reversal')
                    ->join('journal_entries as reversal_entry', function ($join): void {
                        $join->on('reversal_entry.id', '=', 'reversal.journal_entry_id')
                            ->on('reversal_entry.tenant_id', '=', 'reversal.tenant_id');
                    })
                    ->whereColumn('reversal.reversal_of_id', 'st.id')
                    ->whereColumn('reversal.tenant_id', 'st.tenant_id')
                    ->where('reversal.transaction_type', 'reversal')
                    ->where('reversal_entry.status', 'posted');
            })
            ->select([
                'st.id as cost_transaction_id',
                'st.source_operation_id',
                'st.operation_reference',
                'st.resource_type',
                'st.resource_name_snapshot',
                'st.resource_code_snapshot',
                'st.cost_mode',
                'st.participant_count',
                'st.unit_cost',
                'st.total_cost',
                'cost_entry.entry_date as posted_date',
                'cost_entry.movement_no as liability_reference',
                'o.booking_id',
                'o.trip_date',
                'o.adults',
                'o.children',
                'o.infants',
                'trip.name as trip_name',
            ]);
    }

    private function operationCostsSchemaReady(): bool
    {
        return Schema::hasTable('supplier_transactions')
            && Schema::hasTable('journal_entries')
            && Schema::hasTable('operations')
            && Schema::hasTable('trips')
            && Schema::hasColumns('supplier_transactions', [
                'tenant_id',
                'supplier_id',
                'journal_entry_id',
                'transaction_type',
                'reversal_of_id',
                'source_operation_id',
                'source_assignment_id',
                'operation_journal_entry_id',
                'operation_reference',
                'resource_type',
                'resource_name_snapshot',
                'resource_code_snapshot',
                'cost_mode',
                'participant_count',
                'unit_cost',
                'total_cost',
            ])
            && Schema::hasColumns('journal_entries', ['tenant_id', 'entry_date', 'status'])
            && Schema::hasColumns('operations', [
                'tenant_id',
                'accounting_entry_id',
                'id_trip',
                'booking_id',
                'trip_date',
                'adults',
                'children',
                'infants',
            ])
            && Schema::hasColumns('trips', ['tenant_id', 'name']);
    }
}
