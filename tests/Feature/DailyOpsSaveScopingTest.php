<?php

namespace Tests\Feature;

use App\Http\Controllers\DailyOpsController;
use App\Models\User;
use App\Services\OperationRevenueAccountService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            $table->unsignedBigInteger('id_trip');
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->string('custom_hotel_name')->nullable();
            $table->date('trip_date');
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('boats', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('region_id');
            $table->boolean('is_active')->default(true);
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
        Schema::create('driver_boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('boat_id');
            $table->unsignedBigInteger('driver_id');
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
