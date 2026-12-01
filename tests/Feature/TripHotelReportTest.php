<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SystemPermissions;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TripHotelReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystemPermissionTables();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->foreignId('tenant_id')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });
        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });
        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('hotel_id');
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_id', 30)->nullable();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('id_trip');
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->string('custom_hotel_name')->nullable();
            $table->date('trip_date');
            $table->integer('adults')->default(0);
            $table->integer('children')->default(0);
            $table->integer('infants')->default(0);
            $table->string('status')->default('pending');
            $table->string('booking_status')->nullable()->default('pending');
        });

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        \Carbon\Carbon::setTestNow('2026-03-15 12:00:00');
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        TenantContext::clear();

        foreach (['operations', 'trips_hotels', 'hotels', 'trips', 'users', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_report_aggregates_bookings_passengers_trips_hotels_and_all_statuses(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $this->createReportFixtures($admin->tenant_id);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertOk()
            ->assertViewIs('admin.pages.trip_hotel_reports')
            ->assertViewHas('from', '2026-03-01')
            ->assertViewHas('to', '2026-03-31')
            ->assertViewHas('summary', [
                'bookings' => 4,
                'passengers' => 10,
                'trips' => 2,
                'hotels' => 2,
                'unassigned_bookings' => 1,
            ])
            ->assertViewHas('tripReports', function ($rows): bool {
                return $rows->map(fn ($row): array => (array) $row)->all() === [
                    ['trip_id' => 1, 'trip_name' => 'Island trip', 'bookings' => 2, 'passengers' => 5],
                    ['trip_id' => 2, 'trip_name' => 'Mountain trip', 'bookings' => 1, 'passengers' => 3],
                ];
            })
            ->assertViewHas('hotelReports', function ($rows): bool {
                return $rows->map(fn ($row): array => (array) $row)->all() === [
                    ['hotel_id' => 1, 'hotel_name' => 'Blue hotel', 'bookings' => 1, 'passengers' => 4],
                    ['hotel_id' => 2, 'hotel_name' => 'Green hotel', 'bookings' => 1, 'passengers' => 3],
                ];
            })
            ->assertViewHas('statusReports', function ($rows): bool {
                return $rows->map(fn ($row): array => (array) $row)->all() === [
                    ['status' => 'cancelled', 'bookings' => 1, 'passengers' => 1],
                    ['status' => 'confirmed', 'bookings' => 1, 'passengers' => 4],
                    ['status' => 'paid', 'bookings' => 1, 'passengers' => 3],
                    ['status' => 'pending', 'bookings' => 1, 'passengers' => 2],
                ];
            });
    }

    public function test_report_applies_explicit_date_filters_using_operation_trip_date(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $this->createReportFixtures($admin->tenant_id);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', ['from' => '2026-03-10', 'to' => '2026-03-10']))
            ->assertOk()
            ->assertViewHas('from', '2026-03-10')
            ->assertViewHas('to', '2026-03-10')
            ->assertViewHas('summary', [
                'bookings' => 1,
                'passengers' => 3,
                'trips' => 1,
                'hotels' => 1,
                'unassigned_bookings' => 0,
            ]);
    }

    public function test_report_includes_manual_hotel_names_and_does_not_count_them_as_unassigned(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);
        DB::table('operations')->insert([
            'tenant_id' => $admin->tenant_id,
            'booking_id' => 'MANUAL-HOTEL',
            'id_trip' => $ids['tripA'],
            'trip_hotel_id' => null,
            'custom_hotel_name' => 'Walk-in hotel',
            'trip_date' => '2026-03-03',
            'adults' => 2,
            'children' => 0,
            'infants' => 0,
            'booking_status' => 'confirmed',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertOk()
            ->assertViewHas('summary', [
                'bookings' => 5,
                'passengers' => 12,
                'trips' => 2,
                'hotels' => 3,
                'unassigned_bookings' => 1,
            ])
            ->assertViewHas('hotelReports', function ($rows): bool {
                $manualHotel = $rows->firstWhere('hotel_name', 'Walk-in hotel');

                return $manualHotel !== null
                    && $manualHotel->hotel_id === null
                    && (int) $manualHotel->bookings === 1;
            })
            ->assertViewHas('bookingDetails', null);
    }

    public function test_report_remains_available_before_custom_hotel_migration(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $this->createReportFixtures($admin->tenant_id);
        Schema::table('operations', function (Blueprint $table): void {
            $table->dropColumn('custom_hotel_name');
        });

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertOk()
            ->assertViewHas('summary')
            ->assertViewHas('hotelReports');
    }

    public function test_status_details_display_the_manual_hotel_name(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);
        DB::table('operations')->insert([
            'tenant_id' => $admin->tenant_id,
            'booking_id' => 'MANUAL-HOTEL',
            'id_trip' => $ids['tripA'],
            'trip_hotel_id' => null,
            'custom_hotel_name' => 'Walk-in hotel',
            'trip_date' => '2026-03-03',
            'adults' => 1,
            'booking_status' => 'confirmed',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', ['status' => 'confirmed']))
            ->assertOk()
            ->assertViewHas('bookingDetails', function ($details): bool {
                $manualBooking = $details->getCollection()->firstWhere('booking_id', 'MANUAL-HOTEL');

                return $manualBooking !== null && $manualBooking->hotel_name === 'Walk-in hotel';
            });
    }

    public function test_report_combines_blank_statuses_as_unknown(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);

        DB::table('operations')->insert([
            [
                'tenant_id' => $admin->tenant_id,
                'booking_id' => 'UNKNOWN-EMPTY',
                'id_trip' => $ids['tripA'],
                'trip_hotel_id' => null,
                'trip_date' => '2026-03-05',
                'adults' => 1,
                'children' => 0,
                'infants' => 0,
                'booking_status' => '',
            ],
            [
                'tenant_id' => $admin->tenant_id,
                'booking_id' => 'UNKNOWN-LITERAL',
                'id_trip' => $ids['tripA'],
                'trip_hotel_id' => null,
                'trip_date' => '2026-03-05',
                'adults' => 2,
                'children' => 0,
                'infants' => 0,
                'booking_status' => 'unknown',
            ],
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertOk()
            ->assertViewHas('statusReports', function ($rows): bool {
                $unknown = $rows->firstWhere('status', 'unknown');

                return $unknown !== null
                    && (int) $unknown->bookings === 2
                    && (int) $unknown->passengers === 3;
            });
    }

    public function test_selecting_a_status_returns_only_bounded_booking_details(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $this->createReportFixtures($admin->tenant_id);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', ['status' => 'confirmed']))
            ->assertOk()
            ->assertViewHas('selectedStatus', 'confirmed')
            ->assertViewHas('bookingDetails', function ($details): bool {
                return $details !== null
                    && $details->total() === 1
                    && $details->perPage() === 25
                    && $details->getCollection()->map(fn ($row): array => (array) $row)->all() === [
                        [
                            'booking_id' => 'BOOKING-1',
                            'trip_name' => 'Island trip',
                            'hotel_name' => 'Blue hotel',
                            'trip_date' => '2026-03-02',
                            'adults' => 2,
                            'children' => 1,
                            'infants' => 1,
                            'booking_status' => 'confirmed',
                        ],
                    ];
            });
    }

    public function test_status_summary_and_details_combine_case_variants(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);

        DB::table('operations')->insert([
            'booking_id' => 'BOOKING-PAID-UPPER',
            'tenant_id' => $admin->tenant_id,
            'id_trip' => $ids['tripB'],
            'trip_date' => '2026-03-11',
            'adults' => 4,
            'booking_status' => 'PAID',
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', ['status' => 'pAiD']))
            ->assertOk()
            ->assertViewHas('selectedStatus', 'paid')
            ->assertViewHas('statusReports', function ($rows): bool {
                $paid = $rows->firstWhere('status', 'paid');

                return $paid !== null
                    && (int) $paid->bookings === 2
                    && (int) $paid->passengers === 7;
            })
            ->assertViewHas('bookingDetails', function ($details): bool {
                return $details->total() === 2
                    && $details->getCollection()->pluck('booking_id')->all() === [
                        'BOOKING-3',
                        'BOOKING-PAID-UPPER',
                    ];
            });
    }

    public function test_unknown_selection_matches_null_blank_whitespace_and_case_insensitive_unknown(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);

        DB::table('operations')->insert([
            [
                'booking_id' => 'UNKNOWN-EMPTY',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_date' => '2026-03-05',
                'adults' => 5,
                'booking_status' => '',
            ],
            [
                'booking_id' => 'UNKNOWN-NULL',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_date' => '2026-03-05',
                'adults' => 1,
                'booking_status' => null,
            ],
            [
                'booking_id' => 'UNKNOWN-WHITESPACE',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_date' => '2026-03-05',
                'adults' => 2,
                'booking_status' => " \t ",
            ],
            [
                'booking_id' => 'UNKNOWN-MIXED-CASE',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_date' => '2026-03-05',
                'adults' => 3,
                'booking_status' => 'UnKnOwN',
            ],
            [
                'booking_id' => 'UNKNOWN-TRIMMED',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_date' => '2026-03-05',
                'adults' => 4,
                'booking_status' => ' unknown ',
            ],
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', [
                'from' => '2026-03-05',
                'to' => '2026-03-05',
                'status' => 'unknown',
            ]))
            ->assertOk()
            ->assertViewHas('from', '2026-03-05')
            ->assertViewHas('to', '2026-03-05')
            ->assertViewHas('selectedStatus', 'unknown')
            ->assertViewHas('statusReports', function ($rows): bool {
                $unknown = $rows->firstWhere('status', 'unknown');

                return $unknown !== null
                    && (int) $unknown->bookings === 5
                    && (int) $unknown->passengers === 15;
            })
            ->assertViewHas('bookingDetails', function ($details): bool {
                return $details !== null
                    && $details->total() === 5
                    && $details->getCollection()->pluck('booking_id')->all() === [
                        'UNKNOWN-EMPTY',
                        'UNKNOWN-MIXED-CASE',
                        'UNKNOWN-NULL',
                        'UNKNOWN-TRIMMED',
                        'UNKNOWN-WHITESPACE',
                    ];
            });
    }

    public function test_booking_details_paginate_and_retain_date_and_status_filters(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);

        $extraBookings = [];
        for ($index = 1; $index <= 27; $index++) {
            $extraBookings[] = [
                'booking_id' => sprintf('PAGE-%02d', $index),
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_date' => '2026-03-15',
                'adults' => 1,
                'booking_status' => 'confirmed',
            ];
        }
        DB::table('operations')->insert($extraBookings);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', [
                'from' => '2026-03-01',
                'to' => '2026-03-31',
                'status' => 'confirmed',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertViewHas('bookingDetails', function ($details): bool {
                parse_str((string) parse_url($details->url(1), PHP_URL_QUERY), $firstPageQuery);

                return $details->total() === 28
                    && $details->perPage() === 25
                    && $details->currentPage() === 2
                    && count($details->items()) === 3
                    && $firstPageQuery === [
                        'from' => '2026-03-01',
                        'to' => '2026-03-31',
                        'status' => 'confirmed',
                        'page' => '1',
                    ];
            });
    }

    public function test_status_and_page_filters_are_validated(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $baseUrl = route('accounting.trip-hotel-reports');

        $this->actingAs($admin, 'admin')
            ->from($baseUrl)
            ->get(route('accounting.trip-hotel-reports', ['status' => str_repeat('x', 21)]))
            ->assertRedirect($baseUrl)
            ->assertSessionHasErrors('status');

        $this->get(route('accounting.trip-hotel-reports', ['status' => ['confirmed']]))
            ->assertRedirect($baseUrl)
            ->assertSessionHasErrors('status');

        $this->get(route('accounting.trip-hotel-reports', ['page' => 0]))
            ->assertRedirect($baseUrl)
            ->assertSessionHasErrors('page');

        $this->get(route('accounting.trip-hotel-reports', ['page' => 'not-a-page']))
            ->assertRedirect($baseUrl)
            ->assertSessionHasErrors('page');
    }

    public function test_booking_details_do_not_expose_cross_tenant_joined_resources(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);

        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Foreign hotel tenant',
            'status' => true,
        ]);
        $foreignHotelId = DB::table('hotels')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Private linked hotel',
        ]);
        $foreignHotelLink = DB::table('trips_hotels')->insertGetId([
            'tenant_id' => $admin->tenant_id,
            'trip_id' => $ids['tripA'],
            'hotel_id' => $foreignHotelId,
        ]);
        $foreignTenantLink = DB::table('trips_hotels')->insertGetId([
            'tenant_id' => $otherTenantId,
            'trip_id' => $ids['tripA'],
            'hotel_id' => $ids['hotelA'],
        ]);
        DB::table('operations')->insert([
            [
                'booking_id' => 'FOREIGN-LINKED-HOTEL',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_hotel_id' => $foreignHotelLink,
                'trip_date' => '2026-03-12',
                'adults' => 1,
                'booking_status' => 'confirmed',
            ],
            [
                'booking_id' => 'FOREIGN-LINK',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['tripA'],
                'trip_hotel_id' => $foreignTenantLink,
                'trip_date' => '2026-03-12',
                'adults' => 1,
                'booking_status' => 'confirmed',
            ],
            [
                'booking_id' => 'FOREIGN-TRIP',
                'tenant_id' => $admin->tenant_id,
                'id_trip' => $ids['otherTrip'],
                'trip_hotel_id' => null,
                'trip_date' => '2026-03-12',
                'adults' => 1,
                'booking_status' => 'confirmed',
            ],
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports', ['status' => 'confirmed']))
            ->assertOk()
            ->assertViewHas('bookingDetails', function ($details): bool {
                $foreignHotelRow = $details->getCollection()->firstWhere('booking_id', 'FOREIGN-LINKED-HOTEL');
                $foreignLinkRow = $details->getCollection()->firstWhere('booking_id', 'FOREIGN-LINK');

                return $foreignHotelRow !== null
                    && $foreignHotelRow->hotel_name === null
                    && $foreignLinkRow !== null
                    && $foreignLinkRow->hotel_name === null
                    && $details->getCollection()->where('booking_id', 'FOREIGN-TRIP')->isEmpty()
                    && $details->getCollection()->pluck('trip_name')->doesntContain('Private other trip')
                    && $details->getCollection()->pluck('hotel_name')->doesntContain('Private other hotel')
                    && $details->getCollection()->pluck('hotel_name')->doesntContain('Private linked hotel');
            });
    }

    public function test_report_rejects_reversed_and_over_366_day_ranges(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $this->actingAs($admin, 'admin')
            ->from(route('accounting.trip-hotel-reports'))
            ->get(route('accounting.trip-hotel-reports', ['from' => '2026-03-20', 'to' => '2026-03-01']))
            ->assertRedirect(route('accounting.trip-hotel-reports'))
            ->assertSessionHasErrors('to');

        $this->get(route('accounting.trip-hotel-reports', ['from' => '2025-01-01', 'to' => '2026-01-04']))
            ->assertRedirect(route('accounting.trip-hotel-reports'))
            ->assertSessionHasErrors('to');

        $this->get(route('accounting.trip-hotel-reports', ['from' => '2026-03-1', 'to' => '2026-03-31']))
            ->assertRedirect(route('accounting.trip-hotel-reports'))
            ->assertSessionHasErrors('from');
    }

    public function test_route_requires_admin_role_and_trip_hotel_view_permission(): void
    {
        $this->get(route('accounting.trip-hotel-reports'))
            ->assertRedirect(route('Admin.login'));

        [$admin] = $this->createAdminWithReportPermission(false);
        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertForbidden();

        $accountant = $this->createUser((int) $admin->tenant_id, 'accountant', true);
        $accountant->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('trip_hotels', 'view'),
            'web',
        ));
        $this->actingAs($accountant, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertForbidden();
    }

    public function test_report_scopes_operations_and_every_joined_resource_to_the_active_tenant(): void
    {
        [$admin] = $this->createAdminWithReportPermission();
        $ids = $this->createReportFixtures($admin->tenant_id);

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.trip-hotel-reports'))
            ->assertOk()
            ->assertViewHas('summary', [
                'bookings' => 4,
                'passengers' => 10,
                'trips' => 2,
                'hotels' => 2,
                'unassigned_bookings' => 1,
            ])
            ->assertViewHas('tripReports', function ($rows) use ($ids): bool {
                return $rows->pluck('trip_id')->all() === [$ids['tripA'], $ids['tripB']];
            })
            ->assertViewHas('hotelReports', function ($rows) use ($ids): bool {
                return $rows->pluck('hotel_id')->all() === [$ids['hotelA'], $ids['hotelB']];
            });
    }

    private function createAdminWithReportPermission(bool $grantPermission = true): array
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Report tenant', 'status' => true]);
        $admin = $this->createUser($tenantId, 'admin', true);
        if ($grantPermission) {
            $admin->givePermissionTo(Permission::findOrCreate(
                SystemPermissions::name('trip_hotels', 'view'),
                'web',
            ));
        }

        return [$admin, $tenantId];
    }

    private function createUser(int $tenantId, string $role, bool $managed): User
    {
        return User::withoutGlobalScopes()->create([
            'name' => ucfirst($role).' user',
            'username' => $role.'-'.uniqid(),
            'email' => $role.'-'.uniqid().'@example.test',
            'password' => Hash::make('TestPass123'),
            'role' => $role,
            'status' => true,
            'tenant_id' => $tenantId,
            'system_permissions_managed' => $managed,
        ]);
    }

    private function createReportFixtures(int $tenantId): array
    {
        $otherTenantId = DB::table('tenants')->insertGetId(['name' => 'Other tenant', 'status' => true]);

        $tripA = DB::table('trips')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Island trip']);
        $tripB = DB::table('trips')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Mountain trip']);
        $otherTrip = DB::table('trips')->insertGetId(['tenant_id' => $otherTenantId, 'name' => 'Private other trip']);

        $hotelA = DB::table('hotels')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Blue hotel']);
        $hotelB = DB::table('hotels')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Green hotel']);
        $otherHotel = DB::table('hotels')->insertGetId(['tenant_id' => $otherTenantId, 'name' => 'Private other hotel']);

        $linkA = DB::table('trips_hotels')->insertGetId([
            'tenant_id' => $tenantId,
            'trip_id' => $tripA,
            'hotel_id' => $hotelA,
        ]);
        $linkB = DB::table('trips_hotels')->insertGetId([
            'tenant_id' => $tenantId,
            'trip_id' => $tripB,
            'hotel_id' => $hotelB,
        ]);
        $otherLink = DB::table('trips_hotels')->insertGetId([
            'tenant_id' => $otherTenantId,
            'trip_id' => $otherTrip,
            'hotel_id' => $otherHotel,
        ]);

        DB::table('operations')->insert([
            [
                'booking_id' => 'BOOKING-1',
                'tenant_id' => $tenantId,
                'id_trip' => $tripA,
                'trip_hotel_id' => $linkA,
                'trip_date' => '2026-03-02',
                'adults' => 2,
                'children' => 1,
                'infants' => 1,
                'booking_status' => 'confirmed',
            ],
            [
                'booking_id' => 'BOOKING-2',
                'tenant_id' => $tenantId,
                'id_trip' => $tripA,
                'trip_hotel_id' => null,
                'trip_date' => '2026-03-02',
                'adults' => 1,
                'children' => 0,
                'infants' => 0,
                'booking_status' => 'cancelled',
            ],
            [
                'booking_id' => 'BOOKING-3',
                'tenant_id' => $tenantId,
                'id_trip' => $tripB,
                'trip_hotel_id' => $linkB,
                'trip_date' => '2026-03-10',
                'adults' => 1,
                'children' => 2,
                'infants' => 0,
                'booking_status' => 'paid',
            ],
            [
                'booking_id' => 'BOOKING-4',
                'tenant_id' => $tenantId,
                'id_trip' => $tripA,
                'trip_hotel_id' => null,
                'trip_date' => '2026-04-01',
                'adults' => 5,
                'children' => 0,
                'infants' => 0,
                'booking_status' => 'refunded',
            ],
            [
                'booking_id' => 'OTHER-TENANT-BOOKING',
                'tenant_id' => $otherTenantId,
                'id_trip' => $otherTrip,
                'trip_hotel_id' => $otherLink,
                'trip_date' => '2026-03-12',
                'adults' => 8,
                'children' => 0,
                'infants' => 0,
                'booking_status' => 'confirmed',
            ],
            [
                'booking_id' => 'OTHER-TRIP-BOOKING',
                'tenant_id' => $tenantId,
                'id_trip' => $otherTrip,
                'trip_hotel_id' => $otherLink,
                'trip_date' => '2026-03-12',
                'adults' => 2,
                'children' => 0,
                'infants' => 0,
                'booking_status' => 'pending',
            ],
        ]);

        return compact('tripA', 'tripB', 'hotelA', 'hotelB', 'otherTrip');
    }
}
