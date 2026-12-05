<?php

namespace App\Http\Controllers;

use App\Models\Boat;
use App\Models\Boat_Driver;
use App\Models\Drive;
use App\Models\OperationAssignment;
use App\Models\operations;
use App\Models\Vehicle;
use App\Services\BookingLifecycleService;
use App\Services\BookingNotificationDispatcher;
use App\Services\EmployeeCustodyService;
use App\Services\OperationRevenueAccountService;
use App\Services\OperationSupplierCostService;
use App\Services\StaffRegionAccess;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OperationAssignmentController extends Controller
{
    public function index(Request $request)
    {
        $query = OperationAssignment::query()
            ->select(
                'operation_assignments.*',
                'operations.booking_id',
                'operations.trip_date',
                'operations.trip_time',
                'operations.time_pickup',
                'operations.totalamount',
                'operations.amount_total',
                'operations.amount_paid',
                'operations.amount_remaining',
                'operations.accounting_entry_id',
                'operations.status as operation_status',
            )
            ->with(['operation.trip', 'operation.customer', 'operation.tripHotel.hotel'])
            ->join('operations', 'operations.id', '=', 'operation_assignments.operation_id')
            ->whereIn(
                'operations.id',
                StaffRegionAccess::operationQuery(Auth::guard('staff')->user())->select('operations.id')
            )
            ->when($request->filled('date'), fn ($q) => $q->whereDate('operation_assignments.assign_date', $request->input('date')))
            ->when($request->filled('type'), fn ($q) => $q->where('operation_assignments.type', $request->input('type')))
            ->when(
                Schema::hasColumn('operations', 'without_transfer'),
                fn ($q) => $q->where(function ($q) {
                    $q->where('operation_assignments.type', '!=', 'vehicle')
                        ->orWhereHas('operation', fn ($operationQuery) => $operationQuery->where('without_transfer', false));
                }),
            )
            ->when($request->filled('search'), fn ($q) => $q->where('operations.booking_id', 'like', '%'.$request->input('search').'%'))
            ->orderByDesc('operation_assignments.assign_date')->orderByDesc('operation_assignments.id');

        $perPage = 10;
        $assignments = $query->paginate($perPage)->withQueryString();
        $operationIds = $assignments->getCollection()->pluck('operation_id')->unique();
        $boatIds = $assignments->getCollection()->where('type', 'boat')->pluck('resource_id')->unique();
        $vehicleIds = $assignments->getCollection()->where('type', 'vehicle')->pluck('resource_id')->unique();
        $resourceNames = [];
        Boat::whereIn('id', $boatIds)->get(['id', 'name'])->each(fn ($item) => $resourceNames['boat:'.$item->id] = $item->name);
        Vehicle::whereIn('id', $vehicleIds)->get(['id', 'name'])->each(fn ($item) => $resourceNames['vehicle:'.$item->id] = $item->name);
        $externalOperationIds = TenantDatabase::table('operation_assignments as oa')
            ->leftJoin('boats as b', function ($join) {
                $join->on('b.id', '=', 'oa.resource_id')->where('oa.type', 'boat');
            })
            ->leftJoin('vehicles as v', function ($join) {
                $join->on('v.id', '=', 'oa.resource_id')->where('oa.type', 'vehicle');
            })
            ->whereRaw("CASE WHEN oa.type = 'boat' THEN b.ownership_type ELSE v.ownership_type END = 'external'")
            ->whereIn('oa.operation_id', $operationIds)
            ->distinct()
            ->pluck('oa.operation_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $boatDriverIds = $assignments->where('type', 'boat')->pluck('driver_id')->filter()->unique();
        $vehicleDriverIds = $assignments->where('type', 'vehicle')->pluck('driver_id')->filter()->unique();
        $driverNames = [
            'boat' => Boat_Driver::whereIn('id', $boatDriverIds)->pluck('name', 'id'),
            'vehicle' => Drive::whereIn('id', $vehicleDriverIds)->pluck('name', 'id'),
        ];
        if ($request->expectsJson()) {
            $currentPage = $assignments->currentPage();
            $previousOperationId = null;
            if ($currentPage > 1) {
                $previousOperationId = (clone $query)
                    ->select('operation_assignments.operation_id')
                    ->offset(($currentPage - 1) * $perPage - 1)
                    ->limit(1)
                    ->value('operation_assignments.operation_id');
            }

            return response()->json([
                'html' => view('staff.operation-assignments.partials.rows', compact(
                    'assignments',
                    'resourceNames',
                    'driverNames',
                    'externalOperationIds',
                    'previousOperationId',
                ))->render(),
                'nextPageUrl' => $assignments->nextPageUrl(),
                'hasMore' => $assignments->hasMorePages(),
                'summary' => __('عرض :from إلى :to من أصل :total سجل', [
                    'from' => number_format($assignments->firstItem()),
                    'to' => number_format($assignments->lastItem()),
                    'total' => number_format($assignments->total()),
                ]),
            ]);
        }

        $regions = TenantDatabase::table('regions')
            ->whereIn('id', StaffRegionAccess::regionIds(Auth::guard('staff')->user()))
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name');

        return view('staff.operation-assignments.index', compact('assignments', 'resourceNames', 'driverNames', 'externalOperationIds', 'regions'));
    }

    public function postToAccounting(
        Request $request,
        OperationRevenueAccountService $revenueAccounts,
        EmployeeCustodyService $custodyAccounts,
        ?OperationSupplierCostService $supplierCosts = null,
    ) {
        $data = $request->validate([
            'operation_ids' => ['required', 'array', 'min:1', 'max:100'],
            'operation_ids.*' => ['required', 'integer', 'distinct', 'tenant_exists:operations,id'],
            'region' => ['required', 'string', 'tenant_exists:regions,name'],
            'collected_amounts' => ['sometimes', 'array'],
            'collected_amounts.*' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $summary = DB::transaction(function () use ($data, $revenueAccounts, $custodyAccounts, $supplierCosts): array {
            $region = TenantDatabase::table('regions')->where('name', $data['region'])->where('is_active', true)->first();
            if (! $region) {
                throw ValidationException::withMessages(['region' => 'المنطقة المحددة غير مفعّلة. اختر منطقة مفعّلة.']);
            }

            $operations = operations::query()
                ->whereIn('id', $data['operation_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            if ($operations->count() !== count($data['operation_ids'])) {
                throw ValidationException::withMessages(['operation_ids' => 'تعذر العثور على إحدى العمليات المحددة.']);
            }

            $staff = Auth::guard('staff')->user();
            $accessibleCount = StaffRegionAccess::operationQuery($staff)
                ->whereIn('operations.id', $data['operation_ids'])
                ->count();
            $inRegionCount = TenantDatabase::table('operations')
                ->join('trips', 'trips.id', '=', 'operations.id_trip')
                ->leftJoin('trips_hotels', 'trips_hotels.id', '=', 'operations.trip_hotel_id')
                ->leftJoin('hotels', 'hotels.id', '=', 'trips_hotels.hotel_id')
                ->whereIn('operations.id', $data['operation_ids'])
                ->where(function ($query) use ($region) {
                    $query->where(function ($manualHotelQuery) use ($region) {
                        $manualHotelQuery
                            ->whereNull('operations.trip_hotel_id')
                            ->where('trips.region_id', $region->id);
                    })->orWhere(function ($linkedHotelQuery) use ($region) {
                        $linkedHotelQuery
                            ->whereNotNull('operations.trip_hotel_id')
                            ->whereColumn('trips_hotels.trip_id', 'operations.id_trip')
                            ->where('trips_hotels.status', true)
                            ->where('hotels.status', true)
                            ->whereColumn('hotels.region_id', 'trips.region_id')
                            ->where('hotels.region_id', $region->id);
                    });
                })
                ->count();
            if ($accessibleCount !== count($data['operation_ids']) || $inRegionCount !== count($data['operation_ids'])) {
                throw ValidationException::withMessages([
                    'operation_ids' => 'يجب أن تكون كل العمليات المحددة من منطقة مسموح بها ومطابقة للمنطقة المحاسبية.',
                ]);
            }

            $cashAccountId = $custodyAccounts->cashAccountId();
            $receivablesAccountId = $this->accountId('1201', 'العملاء (المدينون)', 'أصول');
            $posted = ['internal' => 0, 'external' => 0];
            $employees = TenantDatabase::table('users')
                ->whereIn('id', $operations->pluck('by_created')->filter()->unique())
                ->get(['id', 'name', 'role'])
                ->keyBy('id');

            foreach ($operations as $operation) {
                if ($operation->status !== 'complete') {
                    throw ValidationException::withMessages([
                        'operation_ids' => "العملية {$operation->booking_id} غير مكتملة ولا يمكن ترحيلها.",
                    ]);
                }
                if ($operation->accounting_entry_id) {
                    throw ValidationException::withMessages([
                        'operation_ids' => "العملية {$operation->booking_id} سبق ترحيلها إلى الحسابات.",
                    ]);
                }
                if (! OperationAssignment::where('operation_id', $operation->id)->exists()) {
                    throw ValidationException::withMessages([
                        'operation_ids' => "العملية {$operation->booking_id} لا يوجد لها مورد مُعيّن.",
                    ]);
                }

                $amount = round((float) $operation->totalamount, 2);
                if ($amount <= 0) {
                    throw ValidationException::withMessages([
                        'operation_ids' => "العملية {$operation->booking_id} ليس لها مبلغ صالح بالعملة الأساسية.",
                    ]);
                }

                $resources = TenantDatabase::table('operation_assignments as oa')
                    ->join('operations as assigned_operations', 'assigned_operations.id', '=', 'oa.operation_id')
                    ->join('trips as assigned_trips', 'assigned_trips.id', '=', 'assigned_operations.id_trip')
                    ->leftJoin('boats as b', function ($join) {
                        $join->on('b.id', '=', 'oa.resource_id')
                            ->where('b.tenant_id', TenantContext::id())
                            ->where('oa.type', 'boat');
                    })
                    ->leftJoin('vehicles as v', function ($join) {
                        $join->on('v.id', '=', 'oa.resource_id')
                            ->where('v.tenant_id', TenantContext::id())
                            ->where('oa.type', 'vehicle');
                    })
                    ->where('oa.operation_id', $operation->id)
                    ->whereIn('oa.type', ['boat', 'vehicle'])
                    ->select(
                        'oa.id as assignment_id',
                        'oa.type as resource_type',
                        'oa.resource_id',
                        'assigned_trips.region_id as operation_region_id',
                        DB::raw("CASE WHEN oa.type = 'boat' THEN b.name ELSE v.name END as resource_name"),
                        DB::raw("CASE WHEN oa.type = 'boat' THEN b.ownership_type ELSE v.ownership_type END as ownership_type"),
                        DB::raw("CASE WHEN oa.type = 'boat' THEN b.region_id ELSE v.region_id END as resource_region_id"),
                    )
                    ->orderBy('oa.type')
                    ->orderBy('oa.resource_id')
                    ->orderBy('oa.id')
                    ->get();
                $uniqueResources = $resources->unique(
                    fn ($resource) => $resource->resource_type.':'.$resource->resource_id,
                )->values();
                if ($uniqueResources->contains(fn ($resource) =>
                    $resource->resource_name === null
                    || ! in_array($resource->ownership_type, ['internal', 'external'], true)
                    || (int) $resource->resource_region_id !== (int) $resource->operation_region_id
                )) {
                    throw ValidationException::withMessages([
                        'operation_ids' => 'An assigned resource is missing or does not belong to the active tenant or operation region.',
                    ]);
                }
                $boats = $uniqueResources->where('resource_type', 'boat')->values();
                $revenueResources = $boats->isNotEmpty()
                    ? $boats
                    : $uniqueResources->where('resource_type', 'vehicle')->values();
                $isExternal = $resources->contains(fn ($resource) => $resource->ownership_type === 'external');

                $operationTotal = (float) $operation->amount_total;
                $paidRatio = $operationTotal > 0
                    ? min(max((float) $operation->amount_paid / $operationTotal, 0), 1)
                    : 0;
                $existingPaidAmount = round($amount * $paidRatio, 2);
                $collectedAmount = round((float) data_get($data, 'collected_amounts.'.$operation->id, 0), 2);
                $remainingBeforeCollection = round($amount - $existingPaidAmount, 2);
                if ($collectedAmount > $remainingBeforeCollection + 0.001) {
                    throw ValidationException::withMessages([
                        'collected_amounts' => "المبلغ المحصّل للعملية {$operation->booking_id} أكبر من المتبقي.",
                    ]);
                }
                $paidAmount = round($existingPaidAmount + $collectedAmount, 2);
                $receivableAmount = round($amount - $paidAmount, 2);
                $paidAccountId = $cashAccountId;
                $employee = $employees->get($operation->by_created);
                $isEgpCompanyBooking = false;
                if ($operation->id_company && $operation->id_currency) {
                    $isEgpCompanyBooking = DB::table('currencies')
                        ->where('id', $operation->id_currency)
                        ->where('code', 'EGP')
                        ->exists()
                        && TenantDatabase::table('companies')
                            ->where('id', $operation->id_company)
                            ->exists();
                }
                if ($paidAmount > 0 && $isEgpCompanyBooking) {
                    if (! $employee) {
                        throw ValidationException::withMessages([
                            'operation_ids' => "تعذر تحديد المستخدم الذي أنشأ الحجز {$operation->booking_id} لتسجيل عهدة التحصيل.",
                        ]);
                    }
                    $paidAccountId = $custodyAccounts->employeeAccountId((int) $employee->id, $employee->name);
                } elseif ($paidAmount > 0 && $this->shouldUseEmployeeCustody($isExternal, $employee?->role)) {
                    $paidAccountId = $custodyAccounts->employeeAccountId((int) $employee->id, $employee->name);
                }
                $revenueLines = [];
                if ($resources->isEmpty()) {
                    $revenueLines[] = [
                        'account_id' => $this->accountId('4103', 'إيرادات عمليات داخلية', 'إيرادات'),
                        'amount' => $amount,
                    ];
                } else {
                    $sharesInCents = $this->splitAmountCents((int) round($amount * 100), $revenueResources->count());
                    foreach ($revenueResources as $index => $resource) {
                        $shareCents = $sharesInCents[$index];
                        if ($shareCents === 0) {
                            continue;
                        }
                        $revenueLines[] = [
                            'account_id' => $revenueAccounts->ensure(
                                $resource->resource_type,
                                (int) $resource->resource_id,
                                $resource->resource_name,
                                $resource->ownership_type,
                            ),
                            'amount' => $shareCents / 100,
                        ];
                    }
                }

                $movementNo = 'OPS-'.$operation->id;
                if (TenantDatabase::table('journal_entries')->where('movement_no', $movementNo)->exists()) {
                    throw ValidationException::withMessages([
                        'operation_ids' => "رقم الحركة {$movementNo} مستخدم مسبقًا؛ لم يتم ترحيل العملية.",
                    ]);
                }

                $now = now();
                $resourceNames = $uniqueResources->pluck('resource_name')->implode('، ');
                $description = 'إيراد عملية '.$operation->booking_id;
                if ($paidAccountId !== $cashAccountId) {
                    $description .= ' - تحصيل بعهدة '.$employee->name;
                }
                if ($resources->isEmpty()) {
                    $description .= ' - تشغيل داخلي';
                } else {
                    $description .= ' - '.$resourceNames;
                }
                $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                    'tenant_id' => TenantContext::id(),
                    'movement_no' => $movementNo,
                    'entry_date' => $operation->trip_date->toDateString(),
                    'description' => $description,
                    'region' => $region->name,
                    'status' => 'posted',
                    'entry_type' => 'عادي',
                    'created_by' => auth()->id(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $lines = [];
                if ($paidAmount > 0) {
                    $lines[] = ['tenant_id' => TenantContext::id(), 'entry_id' => $entryId, 'account_id' => $paidAccountId, 'debit' => $paidAmount, 'credit' => 0];
                }
                if ($receivableAmount > 0) {
                    $lines[] = ['tenant_id' => TenantContext::id(), 'entry_id' => $entryId, 'account_id' => $receivablesAccountId, 'debit' => $receivableAmount, 'credit' => 0];
                }
                foreach ($revenueLines as $revenueLine) {
                    $lines[] = [
                        'tenant_id' => TenantContext::id(),
                        'entry_id' => $entryId,
                        'account_id' => $revenueLine['account_id'],
                        'debit' => 0,
                        'credit' => $revenueLine['amount'],
                    ];
                }
                TenantDatabase::table('journal_lines')->insert($lines);
                operations::whereKey($operation->id)->update(['accounting_entry_id' => $entryId]);
                if ($isExternal) {
                    ($supplierCosts ?? app(OperationSupplierCostService::class))->postExternalLiabilities(
                        $operation,
                        (int) $entryId,
                        (string) $region->name,
                    );
                }
                if ($collectedAmount > 0) {
                    $collectedBaseAmount = $operationTotal > 0
                        ? round($collectedAmount * $operationTotal / $amount, 2)
                        : 0;
                    $newPaidBaseAmount = round(min((float) $operation->amount_total, (float) $operation->amount_paid + $collectedBaseAmount), 2);
                    $newRemainingBaseAmount = round(max(0, (float) $operation->amount_total - $newPaidBaseAmount), 2);
                    $newPaymentStatus = $newRemainingBaseAmount <= 0.001 && $newPaidBaseAmount > 0
                        ? 'paid'
                        : ($newPaidBaseAmount > 0 ? 'partial' : 'pending');
                    $operationUpdate = [
                        'amount_paid' => $newPaidBaseAmount,
                        'amount_remaining' => $newRemainingBaseAmount,
                        'status_payment' => $newPaymentStatus,
                    ];
                    if ($newPaymentStatus === 'paid' && in_array((string) $operation->booking_status, ['pending', 'confirmed'], true)) {
                        $operationUpdate['booking_status'] = 'paid';
                    }
                    operations::whereKey($operation->id)->update($operationUpdate);

                    if (Schema::hasTable('payments')) {
                        $currencyCode = $operation->id_currency
                            ? DB::table('currencies')->where('id', $operation->id_currency)->value('code')
                            : null;
                        TenantDatabase::table('payments')->insert([
                            'tenant_id' => TenantContext::id(),
                            'operation_id' => $operation->id,
                            'provider' => 'cash',
                            'amount' => $collectedBaseAmount,
                            'amount_refunded' => 0,
                            'currency_code' => $currencyCode ?: 'EGP',
                            'status' => 'succeeded',
                            'transaction_reference' => 'OPS-COLLECTION-'.$operation->id.'-'.$entryId,
                            'succeeded_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
                $posted[$isExternal ? 'external' : 'internal']++;
                TenantDatabase::table('audit_log')->insert([
                    'user' => auth()->user()->name,
                    'action' => 'ترحيل إيراد عملية',
                    'details' => $operation->booking_id.' — '.$amount.' — '.($isExternal ? 'مورد خارجي' : 'تشغيل داخلي').' — '.$movementNo,
                    'at' => $now,
                ]);
            }

            return $posted;
        });

        return redirect()->route('operation-assignments.index')
            ->with('status', "تم ترحيل {$summary['internal']} عملية داخلية و{$summary['external']} عملية بموارد خارجية إلى الحسابات.");
    }

    public function create()
    {
        return view('staff.operation-assignments.form', $this->formData(new OperationAssignment));
    }

    public function store(Request $request)
    {
        $validated = $this->validateAssignment($request);
        DB::transaction(function () use ($validated): void {
            $this->lockAccessibleUnpostedOperation((int) $validated['operation_id']);
            $this->assertValidLinks($validated);
            OperationAssignment::create($validated);
        });

        return redirect()->route('operation-assignments.index')->with('status', 'Assignment created successfully.');
    }

    public function edit(OperationAssignment $operationAssignment)
    {
        $this->assertAssignmentAccess($operationAssignment);

        return view('staff.operation-assignments.form', $this->formData($operationAssignment));
    }

    public function update(Request $request, OperationAssignment $operationAssignment)
    {
        $validated = $this->validateAssignment($request, $operationAssignment);
        DB::transaction(function () use ($validated, $operationAssignment): void {
            $expectedOldOperationId = (int) $operationAssignment->operation_id;
            $operationIds = [$expectedOldOperationId, (int) $validated['operation_id']];
            sort($operationIds);
            foreach (array_unique($operationIds) as $operationId) {
                $this->lockAccessibleUnpostedOperation($operationId);
            }

            $lockedAssignment = OperationAssignment::query()
                ->whereKey($operationAssignment->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ((int) $lockedAssignment->operation_id !== $expectedOldOperationId) {
                throw ValidationException::withMessages([
                    'operation_id' => 'The assignment changed while it was being updated. Reload and retry.',
                ]);
            }
            $this->assertAssignmentAccess($lockedAssignment);

            $this->assertValidLinks($validated, $lockedAssignment);
            $lockedAssignment->update($validated);
        });

        return redirect()->route('operation-assignments.index')->with('status', 'Assignment updated successfully.');
    }

    public function destroy(
        OperationAssignment $operationAssignment,
        BookingLifecycleService $lifecycle,
        BookingNotificationDispatcher $notifications,
    ) {
        $cancelled = DB::transaction(function () use ($operationAssignment, $lifecycle): operations {
            $expectedOperationId = (int) $operationAssignment->operation_id;
            $operation = $this->lockAccessibleUnpostedOperation($expectedOperationId);
            $lockedAssignment = OperationAssignment::query()
                ->whereKey($operationAssignment->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ((int) $lockedAssignment->operation_id !== $expectedOperationId) {
                throw ValidationException::withMessages([
                    'operation_id' => 'The assignment changed while it was being deleted. Reload and retry.',
                ]);
            }
            $this->assertAssignmentAccess($lockedAssignment);

            if ($operation->booking_status !== 'cancelled') {
                if (! in_array($operation->booking_status, ['pending', 'confirmed'], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'A paid or refunded booking cannot be cancelled by deleting its resource assignment.',
                    ]);
                }

                $operation = $lifecycle->transition(
                    (int) $operation->id,
                    (int) $operation->tenant_id,
                    'cancelled',
                    Auth::guard('staff')->id() ? (int) Auth::guard('staff')->id() : null,
                    'Booking cancelled after its resource assignment was deleted.',
                    'user',
                    Auth::guard('staff')->id() ? (string) Auth::guard('staff')->id() : null,
                );
            }

            $lockedAssignment->delete();
            $operation->status = 'cancel';
            $operation->save();

            return $operation;
        });
        $notifications->dispatch($cancelled, 'cancelled', 'The booking was cancelled after its resource assignment was deleted.');

        return redirect()->route('operation-assignments.index')->with('status', 'Assignment deleted successfully.');
    }

    private function validateAssignment(Request $request, ?OperationAssignment $assignment = null): array
    {
        return $request->validate([
            'operation_id' => ['required', 'integer', 'tenant_exists:operations,id'],
            'type' => ['required', Rule::in(['boat', 'vehicle'])],
            'resource_id' => ['required', 'integer'],
            'driver_id' => ['nullable', 'integer'],
            'assign_date' => ['required', 'date'],
        ]);
    }

    private function assertValidLinks(array $data, ?OperationAssignment $assignment = null): void
    {
        $resourceModel = $data['type'] === 'boat' ? Boat::class : Vehicle::class;
        $operationColumns = [
            'operations.id',
            'operations.accounting_entry_id',
            'operations.trip_hotel_id',
            'trips.region_id',
        ];
        if (Schema::hasColumn('operations', 'custom_hotel_name')) {
            $operationColumns[] = 'operations.custom_hotel_name';
        }
        if (Schema::hasColumn('operations', 'without_transfer')) {
            $operationColumns[] = 'operations.without_transfer';
        }
        $operation = StaffRegionAccess::operationQuery(Auth::guard('staff')->user())
            ->join('trips', 'trips.id', '=', 'operations.id_trip')
            ->where('operations.id', $data['operation_id'])
            ->where('operations.status', 'complete')
            ->first($operationColumns);
        abort_unless($operation, 422, 'The selected operation is invalid.');
        if ($data['type'] === 'vehicle' && (bool) ($operation->without_transfer ?? false)) {
            abort(422, 'لا يمكن توزيع سيارة على حجز بدون ترانسفير.');
        }
        if (
            $data['type'] === 'vehicle'
            && empty($operation->trip_hotel_id)
            && trim((string) $operation->custom_hotel_name) === ''
        ) {
            abort(422, 'لا يمكن توزيع سيارة على حجز بدون فندق وبيك اب.');
        }
        $this->assertOperationUnposted((int) $operation->id);

        $resourceQuery = $resourceModel::whereKey($data['resource_id']);
        $resourceQuery->when($data['type'] === 'boat', fn ($query) => $query->where('is_active', true))
            ->when($data['type'] === 'vehicle', fn ($query) => $query->where('status', 'active'));
        $resourceQuery->where('region_id', $operation->region_id);
        abort_unless($resourceQuery->exists(), 422, 'The selected resource is invalid, inactive, or outside the operation region.');

        if (! empty($data['driver_id'])) {
            if ($data['type'] === 'boat') {
                $driverIsAttached = Boat_Driver::whereKey($data['driver_id'])
                    ->where('boat_id', $data['resource_id'])->exists();
            } else {
                $driverIsAttached = Drive::whereKey($data['driver_id'])->exists()
                    && TenantDatabase::table('vehicle_drivers')->where('vehicle_id', $data['resource_id'])
                        ->where('driver_id', $data['driver_id'])->exists();
            }
            abort_unless($driverIsAttached, 422, 'The selected driver is not assigned to this resource.');
        }

        $duplicate = OperationAssignment::where('operation_id', $data['operation_id'])
            ->where('type', $data['type'])->where('resource_id', $data['resource_id'])
            ->whereDate('assign_date', $data['assign_date'])
            ->when($assignment, fn ($q) => $q->where('id', '!=', $assignment->id))->exists();
        abort_if($duplicate, 422, 'This operation is already assigned to that resource on this date.');
    }

    private function formData(OperationAssignment $assignment): array
    {
        $operationColumns = ['id', 'booking_id', 'trip_date'];
        if (Schema::hasColumn('operations', 'without_transfer')) {
            $operationColumns[] = 'without_transfer';
        }

        return [
            'assignment' => $assignment,
            'operations' => StaffRegionAccess::operationQuery(Auth::guard('staff')->user())
                ->where('status', 'complete')
                ->whereNull('accounting_entry_id')
                ->orderByDesc('trip_date')
                ->get($operationColumns),
            'boats' => StaffRegionAccess::boatQuery(Auth::guard('staff')->user())
                ->orderBy('name')->get(['id', 'name', 'code', 'region_id']),
            'vehicles' => StaffRegionAccess::vehicleQuery(Auth::guard('staff')->user())
                ->orderBy('name')->get(['id', 'name', 'code', 'region_id']),
            'drivers' => [
                'boat' => Boat_Driver::where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'vehicle' => Drive::orderBy('name')->get(['id', 'name']),
            ],
            'resourceDrivers' => [
                'boat' => Boat_Driver::where('is_active', true)->get(['boat_id', 'id'])->groupBy('boat_id')->map(fn ($rows) => $rows->pluck('id')->values()),
                'vehicle' => TenantDatabase::table('vehicle_drivers')->get(['vehicle_id', 'driver_id'])->groupBy('vehicle_id')->map(fn ($rows) => $rows->pluck('driver_id')->values()),
            ],
        ];
    }

    private function assertAssignmentAccess(OperationAssignment $assignment): void
    {
        $accessible = StaffRegionAccess::operationQuery(Auth::guard('staff')->user())
            ->whereKey($assignment->operation_id)
            ->exists();
        abort_unless($accessible, 404);
    }

    private function accountId(string $preferredNumber, string $name, string $type): int
    {
        $account = TenantDatabase::table('accounts')->where('name', $name)->where('type', $type)->first();
        if ($account) {
            return (int) $account->id;
        }

        $accountNumber = (int) $preferredNumber;
        while (true) {
            if (intdiv($accountNumber, 100) !== 41) {
                throw ValidationException::withMessages([
                    'operation_ids' => "تعذر إنشاء حساب {$name} تلقائيًا؛ راجع دليل الحسابات.",
                ]);
            }
            if (! TenantDatabase::table('accounts')->where('acc_no', (string) $accountNumber)->exists()) {
                break;
            }
            $accountNumber++;
        }

        return (int) TenantDatabase::table('accounts')->insertGetId([
            'acc_no' => (string) $accountNumber,
            'name' => $name,
            'type' => $type,
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function splitAmountCents(int $amountInCents, int $recipientCount): array
    {
        if ($recipientCount < 1) {
            throw new \InvalidArgumentException('At least one boat is required to split revenue.');
        }

        $baseShare = intdiv($amountInCents, $recipientCount);
        $remainingCents = $amountInCents % $recipientCount;

        return array_map(
            fn (int $index): int => $baseShare + ($index < $remainingCents ? 1 : 0),
            range(0, $recipientCount - 1),
        );
    }

    private function shouldUseEmployeeCustody(bool $isExternal, ?string $employeeRole): bool
    {
        return ! $isExternal && $employeeRole === 'staff';
    }

    private function assertOperationUnposted(int $operationId): void
    {
        if (operations::whereKey($operationId)->whereNotNull('accounting_entry_id')->exists()) {
            throw ValidationException::withMessages([
                'operation_id' => 'لا يمكن تعديل أو حذف تعيينات عملية سبق ترحيلها إلى الحسابات.',
            ]);
        }

    }

    private function lockAccessibleUnpostedOperation(int $operationId): operations
    {
        $operation = operations::query()->whereKey($operationId)->lockForUpdate()->first();
        abort_unless($operation, 404);
        $this->assertAssignmentOperationAccess($operationId);
        $this->assertOperationUnposted($operationId);

        return $operation;
    }

    private function assertAssignmentOperationAccess(int $operationId): void
    {
        $accessible = StaffRegionAccess::operationQuery(Auth::guard('staff')->user())
            ->whereKey($operationId)
            ->exists();
        abort_unless($accessible, 404);
    }
}
