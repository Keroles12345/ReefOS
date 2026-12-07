<?php

namespace Tests\Feature;

use App\Http\Controllers\DailyOpsController;
use App\Http\Controllers\OperationAssignmentController;
use App\Models\User;
use App\Services\OperationRevenueAccountService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DailyOpsSaveScopingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('username')->nullable();
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('staff_region_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('region_id');
            $table->timestamps();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('region_id');
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('region_id');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('hotel_id');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('id_trip');
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->string('custom_hotel_name')->nullable();
            $table->date('trip_date');
            $table->string('trip_time')->nullable();
            $table->string('time_pickup')->nullable();
            $table->boolean('without_transfer')->default(false);
            $table->string('status');
            $table->unsignedBigInteger('accounting_entry_id')->nullable();
            $table->decimal('totalamount', 10, 2)->default(0);
            $table->decimal('amount_total', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_remaining', 10, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('boats', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->unsignedBigInteger('region_id');
            $table->string('ownership_type')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('supplier_price', 10, 2)->nullable();
            $table->string('supplier_cost_basis')->default('fixed');
            $table->unsignedInteger('capacity')->default(1);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('revenue_account_id')->nullable();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamps();
        });
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('region_id');
            $table->unsignedBigInteger('vehicle_type_id')->nullable();
            $table->string('code')->nullable();
            $table->string('ownership_type')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('supplier_price', 10, 2)->nullable();
            $table->string('supplier_cost_basis')->default('fixed');
            $table->string('status')->default('active');
            $table->unsignedInteger('capacity')->default(20);
            $table->unsignedBigInteger('revenue_account_id')->nullable();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->string('color')->nullable();
            $table->string('codes')->nullable();
            $table->string('codee')->nullable();
        });
        Schema::create('vehicle_types', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('drives', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('status')->nullable();
        });
        Schema::create('driver_boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('boat_id');
            $table->unsignedBigInteger('driver_id');
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('vehicle_drivers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('vehicle_id');
            $table->unsignedBigInteger('driver_id');
        });
        Schema::create('operation_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('operation_id');
            $table->string('type');
            $table->unsignedBigInteger('resource_id');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->date('assign_date');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        TenantContext::clear();

        foreach ([
            'operation_assignments',
            'vehicle_drivers',
            'driver_boats',
            'vehicle_types',
            'vehicles',
            'boats',
            'drives',
            'companies',
            'customers',
            'suppliers',
            'operations',
            'trips_hotels',
            'hotels',
            'trips',
            'staff_region_assignments',
            'regions',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_typed_trip_save_preserves_other_types_trips_and_cancelled_assignments(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();

        $hotelId = DB::table('hotels')->insertGetId([
            'name' => 'Regional hotel',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tripIds = [];
        $tripHotelIds = [];
        foreach (['Selected trip', 'Other trip'] as $name) {
            $tripIds[] = DB::table('trips')->insertGetId([
                'name' => $name,
                'region_id' => $regionId,
                'status' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $tripHotelIds[] = DB::table('trips_hotels')->insertGetId([
                'trip_id' => end($tripIds),
                'hotel_id' => $hotelId,
                'status' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $date = '2026-03-10';
        $operationIds = [];
        foreach ([[$tripIds[0], 'complete'], [$tripIds[1], 'complete'], [$tripIds[0], 'cancel']] as [$tripId, $status]) {
            $tripIndex = $tripId === $tripIds[0] ? 0 : 1;
            $operationIds[] = DB::table('operations')->insertGetId([
                'id_trip' => $tripId,
                'trip_hotel_id' => $tripHotelIds[$tripIndex],
                'trip_date' => $date,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        [$selectedOperationId, $otherTripOperationId, $cancelledOperationId] = $operationIds;

        $boatIds = [];
        foreach (['Old boat', 'Replacement boat', 'Other-trip boat', 'Cancelled boat'] as $name) {
            $boatIds[] = DB::table('boats')->insertGetId([
                'name' => $name,
                'region_id' => $regionId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $vehicleIds = [];
        foreach (['Existing vehicle', 'Replacement vehicle'] as $name) {
            $vehicleIds[] = DB::table('vehicles')->insertGetId([
                'name' => $name,
                'region_id' => $regionId,
                'status' => 'active',
            ]);
        }
        [$oldBoatId, $replacementBoatId, $otherTripBoatId, $cancelledBoatId] = $boatIds;
        [$existingVehicleId, $replacementVehicleId] = $vehicleIds;

        $assignments = [
            [$selectedOperationId, 'boat', $oldBoatId],
            [$selectedOperationId, 'vehicle', $existingVehicleId],
            [$otherTripOperationId, 'boat', $otherTripBoatId],
            [$cancelledOperationId, 'boat', $cancelledBoatId],
        ];
        foreach ($assignments as [$operationId, $type, $resourceId]) {
            DB::table('operation_assignments')->insert([
                'operation_id' => $operationId,
                'type' => $type,
                'resource_id' => $resourceId,
                'assign_date' => $date,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $controller = app(DailyOpsController::class);
        $boatResponse = $controller->save(Request::create('/daily-ops/boats/save', 'POST', [
            'date' => $date,
            'trip_id' => $tripIds[0],
            'assignments' => [[
                'operation_id' => $selectedOperationId,
                'type' => 'boat',
                'resource_id' => $replacementBoatId,
                'driver_id' => null,
            ]],
        ]), 'boat');

        self::assertSame(200, $boatResponse->getStatusCode());
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $selectedOperationId,
            'type' => 'boat',
            'resource_id' => $replacementBoatId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $selectedOperationId,
            'type' => 'vehicle',
            'resource_id' => $existingVehicleId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $otherTripOperationId,
            'type' => 'boat',
            'resource_id' => $otherTripBoatId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $cancelledOperationId,
            'type' => 'boat',
            'resource_id' => $cancelledBoatId,
        ]);

        $vehicleResponse = $controller->save(Request::create('/daily-ops/vehicles/save', 'POST', [
            'date' => $date,
            'trip_id' => $tripIds[0],
            'assignments' => [[
                'operation_id' => $selectedOperationId,
                'type' => 'vehicle',
                'resource_id' => $replacementVehicleId,
                'driver_id' => null,
            ]],
        ]), 'vehicle');

        self::assertSame(200, $vehicleResponse->getStatusCode());
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $selectedOperationId,
            'type' => 'boat',
            'resource_id' => $replacementBoatId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $selectedOperationId,
            'type' => 'vehicle',
            'resource_id' => $replacementVehicleId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $otherTripOperationId,
            'type' => 'boat',
            'resource_id' => $otherTripBoatId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $cancelledOperationId,
            'type' => 'boat',
            'resource_id' => $cancelledBoatId,
        ]);
    }

    public function test_planners_hide_without_transfer_operations_and_posted_operations(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $hotelId = DB::table('hotels')->insertGetId([
            'name' => 'Regional hotel',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tripId = DB::table('trips')->insertGetId([
            'name' => 'Regional trip',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tripHotelId = DB::table('trips_hotels')->insertGetId([
            'trip_id' => $tripId,
            'hotel_id' => $hotelId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $date = '2026-03-10';
        $postedOperationId = DB::table('operations')->insertGetId([
            'id_trip' => $tripId,
            'trip_hotel_id' => $tripHotelId,
            'trip_date' => $date,
            'status' => 'complete',
            'accounting_entry_id' => 75,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $editableOperationId = DB::table('operations')->insertGetId([
            'id_trip' => $tripId,
            'trip_hotel_id' => $tripHotelId,
            'trip_date' => $date,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $withoutTransferOperationId = DB::table('operations')->insertGetId([
            'id_trip' => $tripId,
            'trip_hotel_id' => $tripHotelId,
            'trip_date' => $date,
            'without_transfer' => true,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $boatId = DB::table('boats')->insertGetId([
            'name' => 'Regional boat',
            'region_id' => $regionId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $vehicleId = DB::table('vehicles')->insertGetId([
            'name' => 'Regional vehicle',
            'region_id' => $regionId,
            'status' => 'active',
        ]);
        DB::table('operation_assignments')->insert([
            'operation_id' => $withoutTransferOperationId,
            'type' => 'boat',
            'resource_id' => $boatId,
            'assign_date' => $date,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('operation_assignments')->insert([
            'operation_id' => $withoutTransferOperationId,
            'type' => 'vehicle',
            'resource_id' => $vehicleId,
            'assign_date' => $date,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['boat', 'vehicle'] as $type) {
            $response = app(DailyOpsController::class)->index(
                Request::create('/daily-ops/'.$type.'s', 'GET', ['date' => $date]),
                $type,
            );
            $operationIds = $response->getData()['operations']->keys()->map(
                static fn ($id): int => (int) $id,
            );

            self::assertContains($editableOperationId, $operationIds->all());
            self::assertNotContains($postedOperationId, $operationIds->all());
            if ($type === 'vehicle') {
                self::assertNotContains($withoutTransferOperationId, $operationIds->all());
            } else {
                self::assertContains($withoutTransferOperationId, $operationIds->all());
            }
        }

        $combinedResponse = app(DailyOpsController::class)->index(
            Request::create('/daily-ops', 'GET', ['date' => $date]),
        );
        self::assertArrayHasKey('boat:'.$boatId, $combinedResponse->getData()['assignments']->all());
        self::assertArrayNotHasKey('vehicle:'.$vehicleId, $combinedResponse->getData()['assignments']->all());

        foreach ([
            ['type' => 'boat', 'resource_id' => $boatId],
            ['type' => 'vehicle', 'resource_id' => $vehicleId],
        ] as $assignment) {
            $saveResponse = app(DailyOpsController::class)->save(Request::create('/daily-ops/save', 'POST', [
                'date' => $date,
                'assignments' => [[
                    'operation_id' => $withoutTransferOperationId,
                    'type' => $assignment['type'],
                    'resource_id' => $assignment['resource_id'],
                    'driver_id' => null,
                ]],
            ]));

            self::assertSame($assignment['type'] === 'boat' ? 200 : 422, $saveResponse->getStatusCode());
            self::assertSame($assignment['type'] === 'boat' ? 1 : 0, DB::table('operation_assignments')
                ->where('operation_id', $withoutTransferOperationId)
                ->where('type', $assignment['type'])
                ->where('resource_id', $assignment['resource_id'])
                ->count());
        }
    }

    public function test_resource_assignment_list_and_form_show_no_transfer_for_boats_only(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $tripId = DB::table('trips')->insertGetId([
            'name' => 'Regional trip',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $withTransferId = DB::table('operations')->insertGetId([
            'booking_id' => 'WITH-TRANSFER',
            'id_trip' => $tripId,
            'trip_date' => '2026-03-10',
            'without_transfer' => false,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $withoutTransferId = DB::table('operations')->insertGetId([
            'booking_id' => 'WITHOUT-TRANSFER',
            'id_trip' => $tripId,
            'trip_date' => '2026-03-10',
            'without_transfer' => true,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $boatId = DB::table('boats')->insertGetId([
            'name' => 'Regional boat',
            'region_id' => $regionId,
            'is_active' => true,
        ]);
        $unusedBoatId = DB::table('boats')->insertGetId([
            'name' => 'Available boat',
            'region_id' => $regionId,
            'is_active' => true,
        ]);
        $vehicleId = DB::table('vehicles')->insertGetId([
            'name' => 'Regional vehicle',
            'region_id' => $regionId,
            'status' => 'active',
        ]);
        foreach ([$withTransferId, $withoutTransferId] as $operationId) {
            DB::table('operation_assignments')->insert([
                'operation_id' => $operationId,
                'type' => 'boat',
                'resource_id' => $boatId,
                'assign_date' => '2026-03-10',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('operation_assignments')->insert([
            'operation_id' => $withoutTransferId,
            'type' => 'vehicle',
            'resource_id' => $vehicleId,
            'assign_date' => '2026-03-10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $controller = app(OperationAssignmentController::class);
        $list = $controller->index(Request::create('/operation-assignments', 'GET', ['type' => 'boat']));
        $listedOperationIds = $list->getData()['assignments']->getCollection()->pluck('operation_id')->map(
            static fn ($id): int => (int) $id,
        )->all();
        self::assertContains($withTransferId, $listedOperationIds);
        self::assertContains($withoutTransferId, $listedOperationIds);

        $vehicleList = $controller->index(Request::create('/operation-assignments', 'GET', ['type' => 'vehicle']));
        $listedVehicleOperationIds = $vehicleList->getData()['assignments']->getCollection()->pluck('operation_id')->map(
            static fn ($id): int => (int) $id,
        )->all();
        self::assertNotContains($withoutTransferId, $listedVehicleOperationIds);

        $form = $controller->create();
        $availableOperationIds = $form->getData()['operations']->pluck('id')->map(
            static fn ($id): int => (int) $id,
        )->all();

        self::assertContains($withTransferId, $availableOperationIds);
        self::assertContains($withoutTransferId, $availableOperationIds);

        $assertValidLinks = new ReflectionMethod(OperationAssignmentController::class, 'assertValidLinks');
        $assertValidLinks->setAccessible(true);
        $assertValidLinks->invoke($controller, [
            'operation_id' => $withoutTransferId,
            'type' => 'boat',
            'resource_id' => $unusedBoatId,
            'assign_date' => '2026-03-10',
        ]);
        try {
            $assertValidLinks->invoke($controller, [
                'operation_id' => $withoutTransferId,
                'type' => 'vehicle',
                'resource_id' => $vehicleId,
                'assign_date' => '2026-03-10',
            ]);
            self::fail('A vehicle cannot be assigned to an operation without transfer.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_typed_save_preserves_posted_operations_and_saves_editable_assignments(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $hotelId = DB::table('hotels')->insertGetId([
            'name' => 'Regional hotel',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tripId = DB::table('trips')->insertGetId([
            'name' => 'Regional trip',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $tripHotelId = DB::table('trips_hotels')->insertGetId([
            'trip_id' => $tripId,
            'hotel_id' => $hotelId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $date = '2026-03-10';
        $postedOperationId = DB::table('operations')->insertGetId([
            'id_trip' => $tripId,
            'trip_hotel_id' => $tripHotelId,
            'trip_date' => $date,
            'status' => 'complete',
            'accounting_entry_id' => 75,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $editableOperationId = DB::table('operations')->insertGetId([
            'id_trip' => $tripId,
            'trip_hotel_id' => $tripHotelId,
            'trip_date' => $date,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $boatIds = [];
        foreach (['Posted boat', 'Replacement boat', 'Editable boat'] as $name) {
            $boatIds[] = DB::table('boats')->insertGetId([
                'name' => $name,
                'region_id' => $regionId,
                'is_active' => $name !== 'Posted boat',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $vehicleIds = [];
        foreach (['Existing vehicle', 'Replacement vehicle'] as $name) {
            $vehicleIds[] = DB::table('vehicles')->insertGetId([
                'name' => $name,
                'region_id' => $regionId,
                'status' => 'active',
            ]);
        }
        [$postedBoatId, $replacementBoatId, $editableBoatId] = $boatIds;
        [$vehicleId, $replacementVehicleId] = $vehicleIds;

        foreach ([
            [$postedOperationId, 'boat', $postedBoatId],
            [$postedOperationId, 'vehicle', $vehicleId],
            [$editableOperationId, 'boat', $editableBoatId],
            [$editableOperationId, 'vehicle', $vehicleId],
        ] as [$operationId, $type, $resourceId]) {
            DB::table('operation_assignments')->insert([
                'operation_id' => $operationId,
                'type' => $type,
                'resource_id' => $resourceId,
                'assign_date' => $date,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $response = app(DailyOpsController::class)->save(
            Request::create('/daily-ops/boats/save', 'POST', [
                'date' => $date,
                'trip_id' => $tripId,
                'assignments' => [
                    [
                        'operation_id' => $editableOperationId,
                        'type' => 'boat',
                        'resource_id' => $replacementBoatId,
                        'driver_id' => null,
                    ],
                ],
            ]),
            'boat',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, DB::table('operation_assignments')
            ->where('operation_id', $postedOperationId)
            ->where('type', 'boat')
            ->count());
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $postedOperationId,
            'type' => 'boat',
            'resource_id' => $postedBoatId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $editableOperationId,
            'type' => 'boat',
            'resource_id' => $replacementBoatId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $postedOperationId,
            'type' => 'vehicle',
            'resource_id' => $vehicleId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $editableOperationId,
            'type' => 'vehicle',
            'resource_id' => $vehicleId,
        ]);

        $vehicleResponse = app(DailyOpsController::class)->save(
            Request::create('/daily-ops/vehicles/save', 'POST', [
                'date' => $date,
                'trip_id' => $tripId,
                'assignments' => [
                    [
                        'operation_id' => $editableOperationId,
                        'type' => 'vehicle',
                        'resource_id' => $replacementVehicleId,
                        'driver_id' => null,
                    ],
                ],
            ]),
            'vehicle',
        );

        self::assertSame(200, $vehicleResponse->getStatusCode());
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $postedOperationId,
            'type' => 'vehicle',
            'resource_id' => $vehicleId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $editableOperationId,
            'type' => 'vehicle',
            'resource_id' => $replacementVehicleId,
        ]);
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $postedOperationId,
            'type' => 'vehicle',
            'resource_id' => $vehicleId,
        ]);

        try {
            app(DailyOpsController::class)->save(
                Request::create('/daily-ops/boats/save', 'POST', [
                    'date' => $date,
                    'trip_id' => $tripId,
                    'assignments' => [
                        [
                            'operation_id' => $postedOperationId,
                            'type' => 'boat',
                            'resource_id' => $replacementBoatId,
                            'driver_id' => null,
                        ],
                        [
                            'operation_id' => $editableOperationId,
                            'type' => 'boat',
                            'resource_id' => $replacementBoatId,
                            'driver_id' => null,
                        ],
                    ],
                ]),
                'boat',
            );
            self::fail('Posted operation assignments must remain unchanged.');
        } catch (ValidationException $exception) {
            self::assertSame(
                'لا يمكن تغيير توزيع عملية سبق ترحيلها محاسبيًا. أعد تحميل الخطة.',
                $exception->errors()['assignments'][0],
            );
        }

        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $postedOperationId,
            'type' => 'boat',
            'resource_id' => $postedBoatId,
        ]);
    }

    public function test_vehicle_save_rejects_operation_without_hotel(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $tripId = DB::table('trips')->insertGetId([
            'name' => 'No hotel trip',
            'region_id' => $regionId,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $operationId = DB::table('operations')->insertGetId([
            'id_trip' => $tripId,
            'trip_hotel_id' => null,
            'custom_hotel_name' => null,
            'trip_date' => '2026-03-10',
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $vehicleId = DB::table('vehicles')->insertGetId([
            'name' => 'Regional vehicle',
            'region_id' => $regionId,
            'status' => 'active',
        ]);

        $response = app(DailyOpsController::class)->save(
            Request::create('/daily-ops/vehicles/save', 'POST', [
                'date' => '2026-03-10',
                'assignments' => [[
                    'operation_id' => $operationId,
                    'type' => 'vehicle',
                    'resource_id' => $vehicleId,
                    'driver_id' => null,
                ]],
            ]),
            'vehicle',
        );

        self::assertSame(422, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertStringContainsString('بدون فندق', (string) ($body['message'] ?? ''));
    }

    public function test_vehicle_creation_persists_capacity_for_the_staff_region(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $vehicleTypeId = DB::table('vehicle_types')->insertGetId(['name' => 'Minibus']);
        $revenueAccounts = \Mockery::mock(OperationRevenueAccountService::class);
        $revenueAccounts->shouldReceive('ensure')->twice();

        $response = app(DailyOpsController::class)->storeVehicle(
            Request::create('/daily-ops/vehicles', 'POST', [
                'name' => 'Regional minibus',
                'code' => 'REGIONAL-MINIBUS-DEFAULT',
                'vehicle_type_id' => $vehicleTypeId,
                'ownership_type' => 'internal',
                'region_id' => $regionId,
            ]),
            $revenueAccounts,
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertDatabaseHas('vehicles', [
            'name' => 'Regional minibus',
            'code' => 'REGIONAL-MINIBUS-DEFAULT',
            'region_id' => $regionId,
            'capacity' => 20,
            'status' => 'active',
        ]);

        $customCapacityResponse = app(DailyOpsController::class)->storeVehicle(
            Request::create('/daily-ops/vehicles', 'POST', [
                'name' => 'Custom minibus',
                'code' => 'REGIONAL-MINIBUS-CUSTOM',
                'vehicle_type_id' => $vehicleTypeId,
                'ownership_type' => 'internal',
                'capacity' => 24,
                'region_id' => $regionId,
            ]),
            $revenueAccounts,
        );

        self::assertSame(302, $customCapacityResponse->getStatusCode());
        self::assertDatabaseHas('vehicles', [
            'name' => 'Custom minibus',
            'code' => 'REGIONAL-MINIBUS-CUSTOM',
            'region_id' => $regionId,
            'capacity' => 24,
            'status' => 'active',
        ]);
    }

    public function test_staff_vehicle_creation_requires_positive_external_cost_and_persists_cost_basis(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $vehicleTypeId = DB::table('vehicle_types')->insertGetId(['name' => 'Minibus']);
        $supplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => null,
            'name' => 'External supplier',
            'status' => true,
        ]);
        $revenueAccounts = \Mockery::mock(OperationRevenueAccountService::class);
        $revenueAccounts->shouldReceive('ensure')->once();
        $controller = app(DailyOpsController::class);

        try {
            $controller->storeVehicle(Request::create('/daily-ops/vehicles', 'POST', [
                'name' => 'Zero-cost minibus',
                'code' => 'ZERO-COST-MINIBUS',
                'vehicle_type_id' => $vehicleTypeId,
                'ownership_type' => 'external',
                'supplier_id' => $supplierId,
                'supplier_price' => 0,
                'supplier_cost_basis' => 'fixed',
                'region_id' => $regionId,
            ]), $revenueAccounts);
            self::fail('An external vehicle supplier cost must be greater than zero.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supplier_price', $exception->errors());
        }

        $response = $controller->storeVehicle(Request::create('/daily-ops/vehicles', 'POST', [
            'name' => 'Per-person minibus',
            'code' => 'PER-PERSON-MINIBUS',
            'vehicle_type_id' => $vehicleTypeId,
            'ownership_type' => 'external',
            'supplier_id' => $supplierId,
            'supplier_price' => 3.5,
            'supplier_cost_basis' => 'per_participant',
            'region_id' => $regionId,
        ]), $revenueAccounts);

        self::assertSame(302, $response->getStatusCode());
        self::assertDatabaseHas('vehicles', [
            'code' => 'PER-PERSON-MINIBUS',
            'supplier_price' => 3.5,
            'supplier_cost_basis' => 'per_participant',
        ]);
        self::assertDatabaseMissing('vehicles', ['code' => 'ZERO-COST-MINIBUS']);

        try {
            $controller->storeVehicle(Request::create('/daily-ops/vehicles', 'POST', [
                'name' => 'Sub-cent minibus',
                'code' => 'SUB-CENT-MINIBUS',
                'vehicle_type_id' => $vehicleTypeId,
                'ownership_type' => 'external',
                'supplier_id' => $supplierId,
                'supplier_price' => 0.001,
                'supplier_cost_basis' => 'fixed',
                'region_id' => $regionId,
            ]), $revenueAccounts);
            self::fail('An external vehicle supplier cost must be at least one currency cent.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supplier_price', $exception->errors());
        }
        self::assertDatabaseMissing('vehicles', ['code' => 'SUB-CENT-MINIBUS']);
    }

    public function test_staff_boat_creation_requires_positive_external_cost_and_persists_cost_basis(): void
    {
        [, $regionId] = $this->createAssignedStaffRegion();
        $supplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => null,
            'name' => 'External boat supplier',
            'status' => true,
        ]);
        $revenueAccounts = \Mockery::mock(OperationRevenueAccountService::class);
        $revenueAccounts->shouldReceive('ensure')->once();
        $controller = app(DailyOpsController::class);

        try {
            $controller->storeBoat(Request::create('/daily-ops/boats', 'POST', [
                'name' => 'Zero-cost boat',
                'code' => 'ZERO-COST-BOAT',
                'ownership_type' => 'external',
                'supplier_id' => $supplierId,
                'supplier_price' => 0,
                'supplier_cost_basis' => 'fixed',
                'capacity' => 10,
                'region_id' => $regionId,
            ]), $revenueAccounts);
            self::fail('An external boat supplier cost must be greater than zero.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supplier_price', $exception->errors());
        }

        $response = $controller->storeBoat(Request::create('/daily-ops/boats', 'POST', [
            'name' => 'Per-person boat',
            'code' => 'PER-PERSON-BOAT',
            'ownership_type' => 'external',
            'supplier_id' => $supplierId,
            'supplier_price' => 3.5,
            'supplier_cost_basis' => 'per_participant',
            'capacity' => 10,
            'region_id' => $regionId,
        ]), $revenueAccounts);

        self::assertSame(302, $response->getStatusCode());
        self::assertDatabaseHas('boats', [
            'code' => 'PER-PERSON-BOAT',
            'supplier_price' => 3.5,
            'supplier_cost_basis' => 'per_participant',
        ]);
        self::assertDatabaseMissing('boats', ['code' => 'ZERO-COST-BOAT']);
    }

    private function createAssignedStaffRegion(): array
    {
        $staff = User::create([
            'name' => 'Regional Staff',
            'email' => 'daily-ops-staff@example.test',
            'username' => 'daily-ops-staff',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
        ]);
        Auth::guard('staff')->setUser($staff);

        $regionId = DB::table('regions')->insertGetId([
            'name' => 'Assigned region',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $staff->regions()->attach($regionId);

        return [$staff, $regionId];
    }
}
