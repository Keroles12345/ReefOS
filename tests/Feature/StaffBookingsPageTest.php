<?php

namespace Tests\Feature;

use App\Http\Controllers\Staff\StaffBookingsController;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class StaffBookingsPageTest extends TestCase
{
    private int $tenantId;

    private User $staff;

    private int $regionId;

    private int $tripId;

    private int $companyId;

    private int $currencyId;

    private int $extraId;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
        $this->createSchema();

        $this->tenantId = DB::table('tenants')->insertGetId(['name' => 'Tenant A', 'status' => true]);
        TenantContext::initialize($this->tenantId);
        $this->staff = User::query()->create([
            'tenant_id' => $this->tenantId,
            'name' => 'Regional Staff',
            'username' => 'regional-staff',
            'email' => 'regional-staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
        ]);
        $this->regionId = DB::table('regions')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'North Region',
            'is_active' => true,
        ]);
        DB::table('staff_region_assignments')->insert([
            'tenant_id' => $this->tenantId,
            'user_id' => $this->staff->id,
            'region_id' => $this->regionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->tripId = DB::table('trips')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => 'Island Tour',
            'status' => true,
        ]);
        $this->companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Tenant Company',
            'status' => true,
        ]);
        $this->currencyId = DB::table('currencies')->insertGetId([
            'name' => 'Egyptian Pound',
            'code' => 'EGP',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        DB::table('prices_company')->insert([
            'tenant_id' => $this->tenantId,
            'id_company' => $this->companyId,
            'id_trip' => $this->tripId,
            'id_currency' => $this->currencyId,
            'price_adult' => 100,
            'price_child' => 50,
            'price_infant' => 0,
        ]);
        $this->extraId = DB::table('extras')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Lunch',
            'price' => 15,
            'status' => true,
        ]);

        $this->withoutMiddleware();
        $this->staff->setRelation('permissions', collect([
            (object) ['name' => 'system.staff_bookings.view', 'guard_name' => 'web'],
            (object) ['name' => 'system.staff_bookings.update', 'guard_name' => 'web'],
            (object) ['name' => 'system.tickets.view', 'guard_name' => 'web'],
        ]));
        $this->actingAs($this->staff, 'staff');
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        TenantContext::clear();
        foreach ([
            'journal_entries',
            'payments',
            'tickets',
            'operation_extras',
            'extras',
            'prices_company',
            'tenant_currency_rates',
            'currencies',
            'customers',
            'companies',
            'operations',
            'trips_hotels',
            'hotels',
            'trips',
            'staff_region_assignments',
            'regions',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_index_page_renders_for_staff_with_booking_permissions(): void
    {
        $this->staff->setRelation('permissions', collect([
            (object) ['name' => 'system.staff_bookings.view', 'guard_name' => 'web'],
            (object) ['name' => 'system.staff_bookings.update', 'guard_name' => 'web'],
            (object) ['name' => 'system.tickets.view', 'guard_name' => 'web'],
        ]));
        Auth::guard('staff')->setUser($this->staff);
        View::share('errors', new ViewErrorBag());

        $this->get(route('staff.bookings.index'))
            ->assertOk()
            ->assertSee('staff-bookings-heading')
            ->assertSee('bulk-ticket-print-form')
            ->assertSee('طباعة التذاكر المحددة')
            ->assertSee('data-infinite-scroll', false)
            ->assertSee('data-rows="#staff-bookings-list"', false);
    }

    public function test_feed_scopes_to_assigned_region_and_current_tenant(): void
    {
        $creator = User::query()->create([
            'tenant_id' => $this->tenantId,
            'name' => 'Booking Creator',
            'username' => 'booking-creator',
            'email' => 'booking-creator@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
        ]);
        $allowedOperationId = $this->booking([
            'booking_id' => 'BOOK-ALLOWED',
            'custom_hotel_name' => 'North Lodge',
            'by_created' => $creator->id,
        ]);
        DB::table('tickets')->insert([
            'tenant_id' => $this->tenantId,
            'operation_id' => $allowedOperationId,
            'ticket_code' => 'TICKET-ALLOWED',
            'token' => 'allowed-ticket-token',
            'status' => 'active',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherRegionId = DB::table('regions')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'South Region',
            'is_active' => true,
        ]);
        $otherTripId = DB::table('trips')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $otherRegionId,
            'name' => 'Other trip',
            'status' => true,
        ]);
        $inaccessibleId = $this->booking(['id_trip' => $otherTripId, 'booking_id' => 'BOOK-OTHER-REGION']);

        $otherTenant = DB::table('tenants')->insertGetId(['name' => 'Tenant B', 'status' => true]);
        $otherRegion = DB::table('regions')->insertGetId([
            'tenant_id' => $otherTenant,
            'name' => 'Other Tenant Region',
            'is_active' => true,
        ]);
        $otherTenantTrip = DB::table('trips')->insertGetId([
            'tenant_id' => $otherTenant,
            'region_id' => $otherRegion,
            'name' => 'Other tenant trip',
            'status' => true,
        ]);
        $this->booking(['tenant_id' => $otherTenant, 'id_trip' => $otherTenantTrip, 'booking_id' => 'BOOK-OTHER-TENANT']);

        $response = $this->getJson(route('staff.bookings.feed'));

        $response->assertOk()
            ->assertJsonStructure(['html', 'nextPageUrl', 'hasMore'])
            ->assertJsonPath('hasMore', false);
        $this->assertStringContainsString('BOOK-ALLOWED', $response->json('html'));
        $this->assertStringContainsString('Booking Creator', $response->json('html'));
        $this->assertStringContainsString('North Region', $response->json('html'));
        $this->assertStringNotContainsString('BOOK-OTHER-REGION', $response->json('html'));
        $this->assertStringNotContainsString('BOOK-OTHER-TENANT', $response->json('html'));
        $this->assertStringContainsString('data-print-ticket', $response->json('html'));
        $this->getJson(route('staff.bookings.show', $inaccessibleId))->assertNotFound();
        $this->getJson(route('staff.bookings.edit', $inaccessibleId))->assertNotFound();
        $this->putJson(route('staff.bookings.update', $inaccessibleId), [])->assertNotFound();
    }

    public function test_search_filters_and_pagination_are_stable(): void
    {
        $customerId = DB::table('customers')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Avery Customer',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->booking([
            'booking_id' => 'BOOK-0001',
            'customer_id' => $customerId,
            'trip_date' => '2026-12-10',
            'booking_status' => 'confirmed',
        ]);
        $this->booking([
            'booking_id' => 'BOOK-0002',
            'custom_hotel_name' => 'Blue Cove Hotel',
            'trip_date' => '2026-12-11',
            'booking_status' => 'pending',
        ]);
        $searchResponse = $this->getJson(route('staff.bookings.feed', [
            'q' => 'Avery',
            'region_id' => $this->regionId,
            'trip_date_from' => '2026-12-10',
            'trip_date_to' => '2026-12-10',
            'booking_status' => 'confirmed',
        ]))
            ->assertOk()
            ->assertJsonPath('hasMore', false);
        $this->assertStringContainsString('BOOK-0001', $searchResponse->json('html'));
        $this->assertStringNotContainsString('BOOK-0002', $searchResponse->json('html'));
        $hotelResponse = $this->getJson(route('staff.bookings.feed', ['q' => 'Blue Cove']))
            ->assertOk()
            ->assertJsonPath('hasMore', false);
        $this->assertStringContainsString('BOOK-0002', $hotelResponse->json('html'));
        $this->assertStringNotContainsString('BOOK-0001', $hotelResponse->json('html'));

        for ($index = 0; $index < 11; $index++) {
            $this->booking(['booking_id' => sprintf('PAGE-%02d', $index)]);
        }
        $firstPage = $this->getJson(route('staff.bookings.feed', ['q' => 'PAGE-']));
        $firstPage->assertOk()->assertJsonPath('hasMore', true);
        $this->assertStringContainsString('PAGE-10', $firstPage->json('html'));
        $this->assertStringContainsString('PAGE-01', $firstPage->json('html'));
        $this->assertStringNotContainsString('PAGE-00', $firstPage->json('html'));
        $this->assertSame(
            __('عرض :from إلى :to من أصل :total حجز', ['from' => '1', 'to' => '10', 'total' => '11']),
            $firstPage->json('summary'),
        );
        $next = $firstPage->json('nextPageUrl');
        $this->assertNotNull($next);
        $secondPage = $this->getJson($next);
        $secondPage->assertOk()->assertJsonPath('hasMore', false);
        $this->assertStringContainsString('PAGE-00', $secondPage->json('html'));
        $this->assertNull($secondPage->json('nextPageUrl'));
    }

    public function test_index_load_more_url_targets_the_feed_and_preserves_filters(): void
    {
        for ($index = 0; $index < 11; $index++) {
            $this->booking(['booking_id' => sprintf('PAGE-%02d', $index)]);
        }
        View::share('errors', new ViewErrorBag());

        $response = $this->get(route('staff.bookings.index', [
            'q' => 'PAGE-',
            'region_id' => $this->regionId,
        ]))->assertOk();
        preg_match('/data-next-page="([^"]*)"/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null);

        $nextPageUrl = html_entity_decode($matches[1], ENT_QUOTES);
        $this->assertSame(
            parse_url(route('staff.bookings.feed'), PHP_URL_PATH),
            parse_url($nextPageUrl, PHP_URL_PATH),
        );
        parse_str((string) parse_url($nextPageUrl, PHP_URL_QUERY), $query);
        $this->assertSame('2', $query['page'] ?? null);
        $this->assertSame('PAGE-', $query['q'] ?? null);
        $this->assertSame((string) $this->regionId, $query['region_id'] ?? null);
    }

    public function test_invalid_region_and_date_filters_are_rejected(): void
    {
        $unassignedRegion = DB::table('regions')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Unassigned',
            'is_active' => true,
        ]);
        $this->getJson(route('staff.bookings.feed', ['region_id' => $unassignedRegion]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('region_id');
        $this->getJson(route('staff.bookings.feed', [
            'trip_date_from' => '2026-12-15',
            'trip_date_to' => '2026-12-01',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trip_date_to');
    }

    public function test_edit_hotel_options_include_their_linked_trip_ids(): void
    {
        $operationId = $this->booking();
        $otherTripId = DB::table('trips')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => 'Second Tour',
            'status' => true,
        ]);
        $currentHotelId = DB::table('hotels')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => 'Current Trip Hotel',
            'status' => true,
        ]);
        $secondHotelId = DB::table('hotels')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => 'Second Trip Hotel',
            'status' => true,
        ]);
        DB::table('trips_hotels')->insert([
            [
                'tenant_id' => $this->tenantId,
                'trip_id' => $this->tripId,
                'hotel_id' => $currentHotelId,
                'status' => true,
            ],
            [
                'tenant_id' => $this->tenantId,
                'trip_id' => $otherTripId,
                'hotel_id' => $secondHotelId,
                'status' => true,
            ],
        ]);

        $view = app(StaffBookingsController::class)->edit($operationId);
        $hotels = $view->getData()['activeHotels'];

        $this->assertSame(
            [$this->tripId, $otherTripId],
            $hotels->pluck('trip_id')->all(),
        );
        $this->assertSame(
            ['Current Trip Hotel', 'Second Trip Hotel'],
            $hotels->pluck('name')->all(),
        );
    }

    public function test_ticket_metadata_is_only_exposed_with_tickets_view_permission(): void
    {
        $operationId = $this->booking();
        $ticketId = DB::table('tickets')->insertGetId([
            'tenant_id' => $this->tenantId,
            'operation_id' => $operationId,
            'ticket_code' => 'TICKET-1',
            'token' => 'test-ticket-token',
            'status' => 'active',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->staff->system_permissions_managed = true;
        $this->staff->setRelation('permissions', collect());
        Auth::guard('staff')->setUser($this->staff);

        $withoutTicketPermission = $this->getJson(route('staff.bookings.feed'))->assertOk();
        $this->assertStringNotContainsString(
            route('operation.ticket.download', $ticketId),
            $withoutTicketPermission->json('html'),
        );
        $this->assertStringNotContainsString('data-print-ticket', $withoutTicketPermission->json('html'));
        $detail = app(StaffBookingsController::class)->show($operationId)->getData()['booking'];
        $this->assertArrayNotHasKey('ticket_id', $detail->getAttributes());
        $this->assertArrayNotHasKey('ticket_url', $detail->getAttributes());
        $this->assertFalse($detail->relationLoaded('ticket'));
        $editData = app(StaffBookingsController::class)->edit($operationId)->getData();
        $this->assertArrayNotHasKey('ticketUrl', $editData);
        $this->assertArrayNotHasKey('ticket_id', $editData['operation']->getAttributes());
        $this->assertFalse($editData['operation']->relationLoaded('ticket'));

        $this->staff->system_permissions_managed = false;
        $this->staff->setRelation('permissions', collect());
        Auth::guard('staff')->setUser($this->staff);
        $withTicketPermission = $this->getJson(route('staff.bookings.feed'))->assertOk();
        $this->assertStringContainsString(
            route('operation.ticket.download', $ticketId),
            $withTicketPermission->json('html'),
        );
        $this->assertStringContainsString('data-print-ticket', $withTicketPermission->json('html'));
    }

    public function test_bulk_ticket_print_renders_only_accessible_selected_bookings_with_tickets(): void
    {
        $accessibleOperationId = $this->booking(['booking_id' => 'PRINT-ALLOWED']);
        $accessibleTicketId = DB::table('tickets')->insertGetId([
            'tenant_id' => $this->tenantId,
            'operation_id' => $accessibleOperationId,
            'ticket_code' => 'PRINT-TICKET-ALLOWED',
            'token' => 'print-ticket-allowed',
            'status' => 'active',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherRegionId = DB::table('regions')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Unassigned Print Region',
            'is_active' => true,
        ]);
        $otherTripId = DB::table('trips')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $otherRegionId,
            'name' => 'Unassigned Print Trip',
            'status' => true,
        ]);
        $inaccessibleOperationId = $this->booking([
            'id_trip' => $otherTripId,
            'booking_id' => 'PRINT-FORBIDDEN',
        ]);
        DB::table('tickets')->insert([
            'tenant_id' => $this->tenantId,
            'operation_id' => $inaccessibleOperationId,
            'ticket_code' => 'PRINT-TICKET-FORBIDDEN',
            'token' => 'print-ticket-forbidden',
            'status' => 'active',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->post(route('staff.bookings.tickets.print'), [
            'ticket_ids' => [$accessibleOperationId],
        ]);
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));

        $this->postJson(route('staff.bookings.tickets.print'), [
            'ticket_ids' => [$accessibleOperationId, $inaccessibleOperationId],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('ticket_ids');
        $this->assertDatabaseHas('tickets', ['id' => $accessibleTicketId]);

        $this->staff->system_permissions_managed = true;
        $this->staff->setRelation('permissions', collect());
        Auth::guard('staff')->setUser($this->staff);
        $this->post(route('staff.bookings.tickets.print'), [
            'ticket_ids' => [$accessibleOperationId],
        ])->assertForbidden();
    }

    public function test_update_recalculates_extras_and_booking_totals(): void
    {
        $operationId = $this->booking([
            'custom_hotel_name' => 'Old Hotel',
            'status_payment' => 'partial',
            'amount_paid' => 20,
            'amount_remaining' => 80,
        ]);

        $response = $this->put(route('staff.bookings.update', $operationId), [
            'company_id' => $this->companyId,
            'trip_id' => $this->tripId,
            'hotel_name' => 'Walk-in Hotel',
            'without_transfer' => true,
            'pick_time' => '10:30:00',
            'trip_date' => '2026-12-20',
            'trip_time' => '10:30',
            'adults' => 2,
            'children' => 0,
            'infants' => 0,
            'number_room' => 'A-12',
            'remarks' => 'Late arrival',
            'extras' => [$this->extraId],
            'currency_id' => $this->currencyId,
            'price' => 100,
            'discount' => 0,
            'rate_tax' => 0,
            'paid' => 20,
        ]);

        $response->assertRedirect(route('staff.bookings.show', $operationId));
        $this->assertDatabaseHas('operations', [
            'id' => $operationId,
            'custom_hotel_name' => 'Walk-in Hotel',
            'without_transfer' => true,
            'time_pickup' => null,
            'method_payment' => 'cash',
            'number_room' => 'A-12',
            'remarks' => 'Late arrival',
            'amount_extra' => 30,
            'subtotal' => 130,
            'amount_total' => 130,
            'amount_paid' => 20,
            'amount_remaining' => 110,
            'booking_status' => 'confirmed',
            'status_payment' => 'partial',
        ]);
        $this->assertDatabaseHas('operation_extras', [
            'operation_id' => $operationId,
            'extra_id' => $this->extraId,
            'quantity' => 2,
            'price' => 15,
            'amount_total' => 30,
        ]);
    }

    public function test_credit_booking_edit_preserves_a_manually_recorded_partial_payment(): void
    {
        $operationId = $this->booking([
            'method_payment' => 'credit',
            'status_payment' => 'partial',
            'amount_paid' => 20,
            'amount_remaining' => 80,
        ]);

        $this->put(route('staff.bookings.update', $operationId), $this->validUpdate([
            'method_payment' => 'credit',
            'paid' => 20,
        ]))->assertRedirect(route('staff.bookings.show', $operationId));

        $this->assertDatabaseHas('operations', [
            'id' => $operationId,
            'method_payment' => 'credit',
            'status_payment' => 'partial',
            'amount_paid' => 20,
            'amount_remaining' => 80,
            'booking_status' => 'confirmed',
        ]);
    }

    public function test_financial_edits_are_rejected_for_recorded_payments_and_posted_entries(): void
    {
        $paymentOperationId = $this->booking([
            'subtotal' => 115,
            'amount_extra' => 15,
            'amount_total' => 115,
            'totalamount' => 115,
            'amount_remaining' => 115,
        ]);
        DB::table('operation_extras')->insert([
            'tenant_id' => $this->tenantId,
            'operation_id' => $paymentOperationId,
            'extra_id' => $this->extraId,
            'price' => 15,
            'quantity' => 1,
            'amount_total' => 15,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payments')->insert([
            'tenant_id' => $this->tenantId,
            'operation_id' => $paymentOperationId,
            'provider' => 'gateway',
            'amount' => 50,
            'amount_refunded' => 0,
            'currency_code' => 'EGP',
            'status' => 'succeeded',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->putJson(route('staff.bookings.update', $paymentOperationId), $this->validUpdate([
            'adults' => 1,
            'price' => 200,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('financials');
        $nonFinancialUpdate = $this->validUpdate([
            'adults' => 1,
            'remarks' => 'Updated booking note',
        ]);
        foreach (['extras', 'currency_id', 'price', 'discount', 'rate_tax', 'method_payment', 'paid'] as $financialField) {
            unset($nonFinancialUpdate[$financialField]);
        }
        $this->put(route('staff.bookings.update', $paymentOperationId), $nonFinancialUpdate)
            ->assertRedirect(route('staff.bookings.show', $paymentOperationId));
        $this->assertDatabaseHas('operations', [
            'id' => $paymentOperationId,
            'remarks' => 'Updated booking note',
            'amount_extra' => 15,
            'amount_total' => 115,
            'amount_paid' => 0,
        ]);
        $this->assertDatabaseHas('operation_extras', [
            'operation_id' => $paymentOperationId,
            'extra_id' => $this->extraId,
            'quantity' => 1,
            'amount_total' => 15,
        ]);

        $postedOperationId = $this->booking(['accounting_entry_id' => 1]);
        DB::table('journal_entries')->insert([
            'id' => 1,
            'tenant_id' => $this->tenantId,
            'movement_no' => 'JRN-1',
            'entry_date' => '2026-12-01',
            'region' => 'North Region',
            'status' => 'posted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->putJson(route('staff.bookings.update', $postedOperationId), $this->validUpdate([
            'adults' => 1,
            'discount' => 5,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('financials');

        $secondTripId = DB::table('trips')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => 'Second Tour',
            'status' => true,
        ]);
        $secondCompanyId = DB::table('companies')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Second Company',
            'status' => true,
        ]);
        $this->putJson(route('staff.bookings.update', $postedOperationId), $this->validUpdate([
            'company_id' => $secondCompanyId,
            'trip_id' => $secondTripId,
            'adults' => 3,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['company_id', 'trip_id', 'adults']);
        $this->putJson(route('staff.bookings.update', $postedOperationId), $this->validUpdate([
            'adults' => 1,
            'trip_date' => '2026-12-11',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trip_date');
    }

    public function test_edit_cannot_silently_change_paid_state_or_booking_lifecycle(): void
    {
        $operationId = $this->booking();

        $this->putJson(route('staff.bookings.update', $operationId), $this->validUpdate(['paid' => 100]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('paid');

        $this->assertDatabaseHas('operations', [
            'id' => $operationId,
            'booking_status' => 'confirmed',
            'status_payment' => 'pending',
            'amount_paid' => 0,
            'amount_total' => 100,
        ]);

        $paidOperationId = $this->booking([
            'booking_status' => 'paid',
            'status_payment' => 'paid',
            'amount_paid' => 100,
            'amount_remaining' => 0,
        ]);
        $this->putJson(route('staff.bookings.update', $paidOperationId), $this->validUpdate(['paid' => 0]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('paid');
        $this->assertDatabaseHas('operations', [
            'id' => $paidOperationId,
            'booking_status' => 'paid',
            'status_payment' => 'paid',
            'amount_paid' => 100,
            'amount_remaining' => 0,
        ]);
    }

    private function validUpdate(array $overrides = []): array
    {
        return array_merge([
            'company_id' => $this->companyId,
            'trip_id' => $this->tripId,
            'hotel_name' => 'Walk-in Hotel',
            'without_transfer' => true,
            'trip_date' => '2026-12-20',
            'trip_time' => '10:30',
            'adults' => 2,
            'children' => 0,
            'infants' => 0,
            'extras' => [],
            'currency_id' => $this->currencyId,
            'price' => 100,
            'discount' => 0,
            'rate_tax' => 0,
            'method_payment' => 'cash',
            'paid' => 0,
        ], $overrides);
    }

    private function booking(array $overrides = []): int
    {
        static $counter = 0;
        $counter++;

        return DB::table('operations')->insertGetId(array_merge([
            'tenant_id' => $this->tenantId,
            'booking_id' => sprintf('BOOK-%04d', $counter),
            'id_trip' => $this->tripId,
            'id_company' => $this->companyId,
            'by_created' => $this->staff->id,
            'trip_date' => '2026-12-10',
            'trip_time' => '10:00',
            'custom_hotel_name' => null,
            'without_transfer' => false,
            'id_currency' => $this->currencyId,
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
            'price_adult' => 100,
            'price_child' => 50,
            'price_infant' => 0,
            'subtotal' => 100,
            'amount_extra' => 0,
            'amount_discount' => 0,
            'rate_tax' => 0,
            'amount_tax' => 0,
            'amount_total' => 100,
            'totalamount' => 100,
            'method_payment' => 'cash',
            'status_payment' => 'pending',
            'amount_paid' => 0,
            'amount_remaining' => 100,
            'status' => 'complete',
            'booking_status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function createSchema(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status');
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->string('username');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->boolean('status');
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->boolean('is_active');
            $table->timestamps();
        });
        Schema::create('staff_region_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('user_id');
            $table->foreignId('region_id');
            $table->timestamps();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('region_id');
            $table->string('name');
            $table->boolean('status');
            $table->timestamps();
        });
        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('region_id');
            $table->string('name');
            $table->boolean('status');
            $table->timestamps();
        });
        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('trip_id');
            $table->foreignId('hotel_id');
            $table->time('pickup_time')->nullable();
            $table->boolean('status');
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->boolean('status');
            $table->timestamps();
        });
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->string('email')->nullable();
            $table->timestamps();
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->decimal('exchange_rate', 15, 6);
            $table->boolean('is_default');
            $table->boolean('is_active');
        });
        Schema::create('tenant_currency_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('currency_id');
            $table->decimal('exchange_rate', 15, 6);
        });
        Schema::create('prices_company', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('id_company');
            $table->foreignId('id_trip');
            $table->foreignId('id_currency');
            $table->decimal('price_adult', 10, 2);
            $table->decimal('price_child', 10, 2);
            $table->decimal('price_infant', 10, 2);
        });
        Schema::create('extras', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->decimal('price', 10, 2);
            $table->boolean('status');
            $table->timestamps();
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('booking_id');
            $table->foreignId('id_trip');
            $table->foreignId('id_company');
            $table->foreignId('by_created');
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('trip_hotel_id')->nullable();
            $table->foreignId('id_currency')->nullable();
            $table->string('custom_hotel_name')->nullable();
            $table->boolean('without_transfer')->default(false);
            $table->date('trip_date')->nullable();
            $table->string('trip_time')->nullable();
            $table->string('time_pickup')->nullable();
            $table->integer('adults')->default(0);
            $table->integer('children')->default(0);
            $table->integer('infants')->default(0);
            $table->string('number_room', 50)->nullable();
            $table->decimal('price_adult', 10, 2)->default(0);
            $table->decimal('price_child', 10, 2)->default(0);
            $table->decimal('price_infant', 10, 2)->default(0);
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('amount_extra', 10, 2)->default(0);
            $table->decimal('amount_discount', 10, 2)->default(0);
            $table->decimal('rate_tax', 5, 2)->default(0);
            $table->decimal('amount_tax', 10, 2)->default(0);
            $table->decimal('amount_total', 10, 2)->default(0);
            $table->decimal('totalamount', 10, 2)->default(0);
            $table->string('method_payment')->nullable();
            $table->string('status_payment')->default('pending');
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_remaining', 10, 2)->default(0);
            $table->string('remarks')->nullable();
            $table->string('status')->default('pending');
            $table->string('booking_status')->default('pending');
            $table->foreignId('accounting_entry_id')->nullable();
            $table->timestamps();
        });
        Schema::create('operation_extras', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('operation_id');
            $table->foreignId('extra_id');
            $table->decimal('price', 10, 2);
            $table->integer('quantity');
            $table->decimal('amount_total', 10, 2);
            $table->timestamps();
        });
        Schema::create('tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('operation_id');
            $table->string('ticket_code');
            $table->string('token');
            $table->string('status');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('operation_id');
            $table->string('provider');
            $table->decimal('amount', 10, 2);
            $table->decimal('amount_refunded', 10, 2);
            $table->string('currency_code');
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('movement_no');
            $table->date('entry_date');
            $table->string('region');
            $table->string('status');
            $table->timestamps();
        });
    }
}
