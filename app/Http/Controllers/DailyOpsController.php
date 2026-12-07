<?php

namespace App\Http\Controllers;

use App\Models\Boat;
use App\Models\Boat_Driver;
use App\Models\Companies;
use App\Models\OperationAssignment;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Models\Supplier;
use App\Models\operations;
use App\Services\StaffRegionAccess;
use App\Services\OperationRevenueAccountService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DailyOpsController extends Controller
{
    public function index(Request $request, ?string $assignmentType = null)
    {
        abort_if($assignmentType !== null && ! in_array($assignmentType, ['boat', 'vehicle'], true), 404);
        $date = Carbon::parse($request->input('date', today()->toDateString()))->toDateString();
        $selectedTripId = $request->filled('trip_id')
            ? (int) $request->validate(['trip_id' => ['required', 'integer', 'min:1']])['trip_id']
            : null;
        $staff = Auth::guard('staff')->user();
        $regionIds = StaffRegionAccess::regionIds($staff);

        $dayOperations = StaffRegionAccess::operationQuery($staff)
            ->with(['tripHotel.hotel', 'trip'])
            ->whereDate('trip_date', $date)
            // Remove this line to include non-complete operations in the planner.
            ->whereIn('status', ['complete', 'cancel'])
            ->when(
                Schema::hasColumn('operations', 'accounting_entry_id'),
                fn ($query) => $query->whereNull('operations.accounting_entry_id'),
            )
            ->when(
                $assignmentType === 'vehicle' && Schema::hasColumn('operations', 'without_transfer'),
                fn ($query) => $query->where(function ($transferQuery) {
                    $transferQuery->whereNull('operations.without_transfer')
                        ->orWhere('operations.without_transfer', false);
                }),
            )
            ->when(
                $assignmentType === 'vehicle',
                fn ($query) => $query->where(function ($hotelQuery) {
                    $hotelQuery->whereNotNull('operations.trip_hotel_id')
                        ->when(
                            Schema::hasColumn('operations', 'custom_hotel_name'),
                            fn ($query) => $query->orWhere(function ($customHotelQuery) {
                                $customHotelQuery->whereNotNull('operations.custom_hotel_name')
                                    ->where('operations.custom_hotel_name', '!=', '');
                            })
                        );
                })
            )
            ->orderBy('time_pickup')
            ->orderBy('trip_time')
            ->get();
        $trips = StaffRegionAccess::tripQuery($staff)->orderBy('name')->get(['id', 'name']);
        abort_if($selectedTripId !== null && ! $trips->contains('id', $selectedTripId), 404);
        if ($selectedTripId !== null) {
            $dayOperations = $dayOperations->filter(
                fn (operations $operation): bool => (int) $operation->id_trip === $selectedTripId,
            );
        }
        $operations = $dayOperations->keyBy('id');

        $boats = $assignmentType === 'vehicle'
            ? collect()
            : StaffRegionAccess::boatQuery($staff)->with(['boatDrivers', 'supplier', 'region'])->orderBy('name')->get();
        $vehicles = $assignmentType === 'boat'
            ? collect()
            : StaffRegionAccess::vehicleQuery($staff)->with(['vehicleDrivers.driver', 'region'])->orderBy('name')->get();
        $suppliers = Supplier::query()->where('status', true)->orderBy('name')->get();
        $vehicleTypes = VehicleType::query()->orderBy('name')->get(['id', 'name']);
        $companies = Companies::query()->where('status', true)->orderBy('name')->get();
        $regions = $staff->regions()->where('regions.is_active', true)->orderBy('regions.name')->get(['regions.id', 'regions.name']);

        $assignments = OperationAssignment::query()
            ->whereDate('assign_date', $date)
            ->whereIn('operation_id', $operations->keys())
            ->when($assignmentType !== null, fn ($query) => $query->where('type', $assignmentType))
            ->when(
                Schema::hasColumn('operations', 'without_transfer'),
                fn ($query) => $query->where(function ($query) {
                    $query->where('type', '!=', 'vehicle')
                        ->orWhereHas('operation', fn ($operationQuery) => $operationQuery->where('without_transfer', false));
                }),
            )
            ->get()
            ->groupBy(fn (OperationAssignment $assignment) => $assignment->type . ':' . $assignment->resource_id);

        return view('staff.daily-ops.index', compact(
            'date',
            'operations',
            'boats',
            'vehicles',
            'assignments',
            'suppliers',
            'vehicleTypes',
            'companies',
            'regions',
            'assignmentType',
            'trips',
            'selectedTripId',
        ));
    }

    public function storeBoat(Request $request, OperationRevenueAccountService $revenueAccounts)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'trip_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:50', Rule::unique('boats', 'code')->where('tenant_id', \App\Support\TenantContext::id())],
            'ownership_type' => ['required', Rule::in(['internal', 'external'])],
            'supplier_id' => ['nullable', 'required_if:ownership_type,external', 'integer', Rule::exists('suppliers', 'id')->where('status', true)->where('tenant_id', \App\Support\TenantContext::id())],
            'supplier_price' => ['nullable', 'required_if:ownership_type,external', 'numeric', 'min:0.01'],
            'supplier_cost_basis' => ['nullable', 'required_if:ownership_type,external', Rule::in(['fixed', 'per_participant'])],
            'capacity' => ['required', 'integer', 'min:1'],
            'region_id' => ['required', 'integer', Rule::in(StaffRegionAccess::regionIds(Auth::guard('staff')->user()))],
        ]);
        $returnDate = $validated['date'] ?? null;
        $returnTripId = $validated['trip_id'] ?? null;
        $this->assertAccessibleTripFilter($returnTripId);
        unset($validated['date'], $validated['trip_id']);

        if ($validated['ownership_type'] === 'internal') {
            $validated['supplier_id'] = null;
            $validated['supplier_price'] = null;
            $validated['supplier_cost_basis'] = 'fixed';
        } else {
            Supplier::query()->where('status', true)->findOrFail($validated['supplier_id']);
        }

        DB::transaction(function () use ($validated, $revenueAccounts): void {
            $boat = Boat::create($validated + ['is_active' => true]);
            $revenueAccounts->ensure('boat', (int) $boat->id, $boat->name, $boat->ownership_type);
        });

        return redirect()->route('daily-ops.boats.index', array_filter([
            'date' => $returnDate,
            'trip_id' => $returnTripId,
        ], fn ($value) => $value !== null))->with('status', __('تمت إضافة المركب بنجاح.'));
    }

    public function storeVehicle(Request $request, OperationRevenueAccountService $revenueAccounts)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'trip_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:50', Rule::unique('vehicles', 'code')->where('tenant_id', \App\Support\TenantContext::id())],
            'vehicle_type_id' => ['required', 'integer', Rule::exists('vehicle_types', 'id')],
            'ownership_type' => ['required', Rule::in(['internal', 'external'])],
            'supplier_id' => ['nullable', 'required_if:ownership_type,external', 'integer', Rule::exists('suppliers', 'id')->where('status', true)->where('tenant_id', \App\Support\TenantContext::id())],
            'supplier_price' => ['nullable', 'required_if:ownership_type,external', 'numeric', 'min:0.01'],
            'supplier_cost_basis' => ['nullable', 'required_if:ownership_type,external', Rule::in(['fixed', 'per_participant'])],
            'capacity' => ['nullable', 'integer', 'min:1'],
            'region_id' => ['required', 'integer', Rule::in(StaffRegionAccess::regionIds(Auth::guard('staff')->user()))],
            'color' => ['nullable', 'string', 'max:50'],
            'codes' => ['nullable', 'string', 'max:50'],
            'codee' => ['nullable', 'string', 'max:50'],
        ]);
        $returnDate = $validated['date'] ?? null;
        $returnTripId = $validated['trip_id'] ?? null;
        $this->assertAccessibleTripFilter($returnTripId);
        $validated['capacity'] = $validated['capacity'] ?? 20;
        unset($validated['date'], $validated['trip_id']);

        if ($validated['ownership_type'] === 'internal') {
            $validated['supplier_id'] = null;
            $validated['supplier_price'] = null;
        }

        DB::transaction(function () use ($validated, $revenueAccounts): void {
            $vehicle = Vehicle::create($validated + ['status' => 'active', 'created_at' => now()]);
            $revenueAccounts->ensure('vehicle', (int) $vehicle->id, $vehicle->name, $vehicle->ownership_type);
        });

        return redirect()->route('daily-ops.vehicles.index', array_filter([
            'date' => $returnDate,
            'trip_id' => $returnTripId,
        ], fn ($value) => $value !== null))->with('status', __('تمت إضافة السيارة بنجاح.'));
    }

    public function save(Request $request, ?string $assignmentType = null): JsonResponse
    {
        abort_if($assignmentType !== null && ! in_array($assignmentType, ['boat', 'vehicle'], true), 404);
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'trip_id' => ['nullable', 'integer', 'min:1'],
            'assignments' => ['present', 'array'],
            'assignments.*.operation_id' => ['required', 'integer'],
            'assignments.*.type' => ['required', Rule::in($assignmentType ? [$assignmentType] : ['boat', 'vehicle'])],
            'assignments.*.resource_id' => ['required', 'integer'],
            'assignments.*.driver_id' => ['nullable', 'integer'],
        ]);

        $date = $validated['date'];
        $tripId = isset($validated['trip_id']) ? (int) $validated['trip_id'] : null;
        $rows = $validated['assignments'];

        // Validate resource/driver relationships before modifying the existing plan.
        foreach ($rows as $row) {
            $resourceModel = $row['type'] === 'boat' ? Boat::class : Vehicle::class;
            $driverId = $row['driver_id'] ?? null;
            $staff = Auth::guard('staff')->user();
            $operationColumns = ['operations.id', 'operations.trip_hotel_id', 'trips.region_id'];
            if (Schema::hasColumn('operations', 'custom_hotel_name')) {
                $operationColumns[] = 'operations.custom_hotel_name';
            }
            if (Schema::hasColumn('operations', 'without_transfer')) {
                $operationColumns[] = 'operations.without_transfer';
            }
            $operation = StaffRegionAccess::operationQuery($staff)
                ->join('trips', 'trips.id', '=', 'operations.id_trip')
                ->where('operations.id', $row['operation_id'])
                ->first($operationColumns);
            if (! $operation) {
                return response()->json(['message' => __('إحدى العمليات المحددة خارج المناطق المسموح لك بها.')], 422);
            }
            if ($row['type'] === 'vehicle' && (bool) ($operation->without_transfer ?? false)) {
                return response()->json(['message' => __('لا يمكن توزيع سيارة على حجز بدون ترانسفير.')], 422);
            }
            if (
                $row['type'] === 'vehicle'
                && empty($operation->trip_hotel_id)
                && trim((string) $operation->custom_hotel_name) === ''
            ) {
                return response()->json(['message' => __('لا يمكن توزيع سيارة على حجز بدون فندق وبيك اب.')], 422);
            }

            $resourceQuery = $resourceModel::whereKey($row['resource_id']);
            $resourceQuery->where('region_id', $operation->region_id);
            if ($row['type'] === 'boat') {
                $resourceQuery->where('is_active', true);
            } else {
                $resourceQuery->where('status', 'active');
            }
            if (! $resourceQuery->exists()) {
                return response()->json(['message' => __('أحد الموارد المحددة لم يعد متاحًا.')], 422);
            }

            $driverIsAttached = $row['type'] === 'boat'
                ? Boat_Driver::query()
                    ->whereKey($driverId)
                    ->where('boat_id', $row['resource_id'])
                    ->where('is_active', true)
                    ->exists()
                : \App\Support\TenantDatabase::table('vehicle_drivers')
                    ->where('vehicle_id', $row['resource_id'])
                    ->where('driver_id', $driverId)
                    ->exists();

            if ($driverId !== null && ! $driverIsAttached) {
                return response()->json(['message' => __('السائق المحدد غير مرتبط بهذا المورد.')], 422);
            }

        }

        $hasDuplicate = collect($rows)->countBy(
            fn (array $row) => implode(':', [$row['operation_id'], $row['type'], $row['resource_id']])
        )->contains(fn (int $count) => $count > 1);
        if ($hasDuplicate) {
            return response()->json(['message' => __('لا يمكن إضافة العملية نفسها أكثر من مرة إلى المورد نفسه.')], 422);
        }

        $operationIds = collect($rows)->pluck('operation_id')->unique();
        $staff = Auth::guard('staff')->user();
        $validOperationCount = StaffRegionAccess::operationQuery($staff)
            ->whereIn('id', $operationIds)
            ->whereDate('trip_date', $date)
            ->where('status', 'complete')
            ->when($tripId !== null, fn ($query) => $query->where('id_trip', $tripId))
            ->count();

        if ($validOperationCount !== $operationIds->count()) {
            return response()->json(['message' => __('إحدى العمليات أو أكثر غير متاحة في التاريخ المحدد.')], 422);
        }

        $accessibleOperationIds = StaffRegionAccess::operationQuery($staff)
            ->whereDate('trip_date', $date)
            ->whereIn('status', ['complete', 'cancel'])
            ->when($tripId !== null, fn ($query) => $query->where('operations.id_trip', $tripId))
            ->pluck('operations.id');
        if ($tripId !== null && $accessibleOperationIds->isEmpty()) {
            return response()->json(['message' => __('الرحلة المحددة غير متاحة في هذا التاريخ.')], 422);
        }
        $replacementOperationIds = StaffRegionAccess::operationQuery($staff)
            ->whereDate('trip_date', $date)
            ->where('status', 'complete')
            ->when($tripId !== null, fn ($query) => $query->where('operations.id_trip', $tripId))
            ->pluck('operations.id');

        DB::transaction(function () use (
            $date,
            $rows,
            $accessibleOperationIds,
            $replacementOperationIds,
            $assignmentType,
            $staff,
            $tripId,
            $operationIds,
        ): void {
            $lockedOperationColumns = ['id', 'id_trip', 'trip_date', 'status'];
            if (Schema::hasColumn('operations', 'accounting_entry_id')) {
                $lockedOperationColumns[] = 'accounting_entry_id';
            }
            $lockedOperations = operations::query()
                ->whereIn('id', $accessibleOperationIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get($lockedOperationColumns);
            $lockedById = $lockedOperations->keyBy('id');
            $postedOperationIds = Schema::hasColumn('operations', 'accounting_entry_id')
                ? $replacementOperationIds
                    ->filter(fn ($operationId) => $lockedById->get($operationId)?->accounting_entry_id !== null)
                    ->map(fn ($operationId): int => (int) $operationId)
                    ->values()
                : collect();
            $editableReplacementOperationIds = $replacementOperationIds
                ->reject(fn ($operationId) => $postedOperationIds->contains((int) $operationId))
                ->values();

            $postableQuery = StaffRegionAccess::operationQuery($staff)
                ->whereIn('operations.id', $replacementOperationIds)
                ->whereDate('operations.trip_date', $date)
                ->where('operations.status', 'complete')
                ->when($tripId !== null, fn ($query) => $query->where('operations.id_trip', $tripId));
            if (Schema::hasColumn('operations', 'accounting_entry_id')) {
                $postableQuery->whereNull('operations.accounting_entry_id');
            }
            if ($postableQuery->count() !== $editableReplacementOperationIds->count()) {
                throw ValidationException::withMessages([
                    'assignments' => 'The operation plan changed while assignments were being saved. Reload the plan and retry.',
                ]);
            }

            if ($postedOperationIds->isNotEmpty()) {
                $storedPostedAssignments = \App\Support\TenantDatabase::table('operation_assignments')
                    ->whereIn('operation_id', $postedOperationIds)
                    ->when($assignmentType !== null, fn ($query) => $query->where('type', $assignmentType))
                    ->get(['operation_id', 'type', 'resource_id', 'driver_id']);
                $postedBoatIds = $storedPostedAssignments->where('type', 'boat')->pluck('resource_id');
                $postedVehicleIds = $storedPostedAssignments->where('type', 'vehicle')->pluck('resource_id');
                $visiblePostedBoatIds = $postedBoatIds->isEmpty()
                    ? collect()
                    : StaffRegionAccess::boatQuery($staff)
                        ->whereIn('boats.id', $postedBoatIds)
                        ->pluck('boats.id')
                        ->map(static fn ($id): int => (int) $id);
                $visiblePostedVehicleIds = $postedVehicleIds->isEmpty()
                    ? collect()
                    : StaffRegionAccess::vehicleQuery($staff)
                        ->whereIn('vehicles.id', $postedVehicleIds)
                        ->pluck('vehicles.id')
                        ->map(static fn ($id): int => (int) $id);
                $storedPostedAssignments = $storedPostedAssignments->filter(
                    fn ($assignment): bool => $assignment->type === 'boat'
                        ? $visiblePostedBoatIds->contains((int) $assignment->resource_id)
                        : $visiblePostedVehicleIds->contains((int) $assignment->resource_id),
                );
                $requestedPostedAssignments = collect($rows)
                    ->filter(fn (array $row) => $postedOperationIds->contains((int) $row['operation_id']));
                $assignmentKey = static fn ($assignment): string => implode(':', [
                    (int) data_get($assignment, 'operation_id'),
                    (string) data_get($assignment, 'type'),
                    (int) data_get($assignment, 'resource_id'),
                    data_get($assignment, 'driver_id') === null
                        ? ''
                        : (string) (int) data_get($assignment, 'driver_id'),
                ]);
                $storedAssignmentState = $storedPostedAssignments
                    ->map($assignmentKey)
                    ->sort()
                    ->values()
                    ->all();
                $requestedAssignmentState = $requestedPostedAssignments
                    ->map($assignmentKey)
                    ->sort()
                    ->values()
                    ->all();

                if ($requestedPostedAssignments->isNotEmpty()
                    && $storedAssignmentState !== $requestedAssignmentState) {
                    throw ValidationException::withMessages([
                        'assignments' => 'لا يمكن تغيير توزيع عملية سبق ترحيلها محاسبيًا. أعد تحميل الخطة.',
                    ]);
                }
            }

            foreach ($operationIds as $operationId) {
                $lockedOperation = $lockedById->get($operationId);
                if (! $lockedOperation
                    || $lockedOperation->status !== 'complete'
                    || Carbon::parse($lockedOperation->trip_date)->toDateString() !== $date
                    || ($tripId !== null && (int) $lockedOperation->id_trip !== $tripId)) {
                    throw ValidationException::withMessages([
                        'assignments' => 'An operation changed while assignments were being saved. Reload the plan and retry.',
                    ]);
                }
            }

            $assignmentsQuery = \App\Support\TenantDatabase::table('operation_assignments')
                ->whereDate('assign_date', $date)
                ->whereIn('operation_id', $editableReplacementOperationIds);
            if ($assignmentType !== null) {
                $assignmentsQuery->where('type', $assignmentType);
            }
            $assignmentsQuery->delete();

            $editableRows = array_values(array_filter(
                $rows,
                fn (array $row): bool => ! $postedOperationIds->contains((int) $row['operation_id']),
            ));
            if ($editableRows !== []) {
                $now = now();
                \App\Support\TenantDatabase::table('operation_assignments')->insert(array_map(fn (array $row) => [
                    'operation_id' => $row['operation_id'],
                    'type' => $row['type'],
                    'resource_id' => $row['resource_id'],
                    'driver_id' => $row['driver_id'] ?? null,
                    'assign_date' => $date,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $editableRows));
            }
        });

        return response()->json(['ok' => true]);
    }

    private function assertAccessibleTripFilter(?int $tripId): void
    {
        if ($tripId !== null && ! StaffRegionAccess::tripQuery(Auth::guard('staff')->user())->whereKey($tripId)->exists()) {
            throw ValidationException::withMessages(['trip_id' => __('الرحلة المحددة غير متاحة.')]);
        }
    }
}
