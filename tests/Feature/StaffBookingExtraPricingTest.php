<?php

namespace Tests\Feature;

use App\Http\Controllers\Staff\StaffOperations;
use App\Models\operations;
use App\Models\User;
use App\Services\BookingLifecycleService;
use App\Services\BookingNotificationDispatcher;
use App\Support\TenantContext;
use App\Support\TicketMailTransportGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class StaffBookingExtraPricingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->string('username');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->boolean('is_super_admin')->default(false);
            $table->timestamps();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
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
            $table->foreignId('tenant_id');
            $table->foreignId('region_id');
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->string('symbol')->nullable();
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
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
            $table->decimal('price_adult', 10, 2)->default(0);
            $table->decimal('price_child', 10, 2)->default(0);
            $table->decimal('price_infant', 10, 2)->default(0);
        });
        Schema::create('extras', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->decimal('price', 10, 2);
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('booking_id')->unique();
            $table->foreignId('id_trip');
            $table->foreignId('id_company');
            $table->foreignId('by_created');
            $table->date('trip_date')->nullable();
            $table->string('trip_time')->nullable();
            $table->string('time_pickup')->nullable();
            $table->foreignId('trip_hotel_id')->nullable();
            $table->foreignId('id_currency')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->integer('adults')->default(0);
            $table->integer('children')->default(0);
            $table->integer('infants')->default(0);
            $table->string('custom_hotel_name')->nullable();
            $table->boolean('without_transfer')->default(false);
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
            $table->string('status')->default('pending');
            $table->string('booking_status')->default('pending');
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

        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Booking extras', 'status' => true]);
        TenantContext::initialize($tenantId);
        $staff = User::query()->create([
            'tenant_id' => $tenantId,
            'name' => 'Booking Staff',
            'username' => 'booking-staff',
            'email' => 'booking-staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
        ]);
        $regionId = DB::table('regions')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Region',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('staff_region_assignments')->insert([
            'user_id' => $staff->id,
            'region_id' => $regionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Auth::guard('staff')->setUser($staff);

        $tripId = DB::table('trips')->insertGetId([
            'tenant_id' => $tenantId,
            'region_id' => $regionId,
            'name' => 'Trip',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Company',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('currencies')->insert([
            'id' => 1,
            'name' => 'Egyptian Pound',
            'code' => 'EGP',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        DB::table('prices_company')->insert([
            'tenant_id' => $tenantId,
            'id_company' => $companyId,
            'id_trip' => $tripId,
            'id_currency' => 1,
            'price_adult' => 10,
            'price_child' => 5,
            'price_infant' => 0,
        ]);
        $extraId = DB::table('extras')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Lunch',
            'price' => 15,
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('operations')->insert([
            'tenant_id' => $tenantId,
            'booking_id' => '26010001',
            'id_trip' => $tripId,
            'id_company' => $companyId,
            'by_created' => $staff->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        session(['bookingId' => '26010001']);
        $this->extraId = $extraId;
        $this->tenantId = $tenantId;
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        TenantContext::clear();

        foreach ([
            'tickets',
            'operation_extras',
            'operations',
            'extras',
            'prices_company',
            'tenant_currency_rates',
            'currencies',
            'companies',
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

    private int $extraId;

    private int $tenantId;

    public function test_selected_extra_is_charged_once_for_each_guest_using_server_pricing(): void
    {
        $lifecycle = Mockery::mock(BookingLifecycleService::class);
        $lifecycle->shouldReceive('transition')
            ->once()
            ->andReturnUsing(function (int $operationId, int $tenantId, string $status): operations {
                $operation = operations::query()->findOrFail($operationId);
                $operation->booking_status = $status;

                return $operation;
            });
        $notifications = Mockery::mock(BookingNotificationDispatcher::class);
        $notifications->shouldReceive('dispatch')->twice();

        $request = Request::create('/staff/operation/save', 'POST', [
            'trip_date' => '2026-12-10',
            'trip_time' => '10:00',
            'adults' => 8,
            'children' => 2,
            'info' => 0,
            'extras' => [$this->extraId],
            'company_id' => DB::table('companies')->value('id'),
            'hotel_name' => 'Hotel for reporting',
            'without_transfer' => true,
            'currency_id' => 1,
            'price' => 100,
            'extra' => 15,
            'discount' => 0,
            'rate_tax' => 0,
            'paid' => 0,
        ]);

        (new StaffOperations)->saveOperation(
            $request,
            $lifecycle,
            $notifications,
            new TicketMailTransportGuard,
        );

        $this->assertDatabaseHas('operation_extras', [
            'tenant_id' => $this->tenantId,
            'extra_id' => $this->extraId,
            'price' => 15,
            'quantity' => 10,
            'amount_total' => 150,
        ]);
        $this->assertDatabaseHas('operations', [
            'booking_id' => '26010001',
            'custom_hotel_name' => 'Hotel for reporting',
            'without_transfer' => true,
            'time_pickup' => null,
            'price_adult' => 10,
            'price_child' => 5,
            'price_infant' => 0,
            'amount_extra' => 150,
            'subtotal' => 240,
            'amount_total' => 240,
        ]);
    }

    public function test_hotel_name_is_required_even_when_booking_has_no_transfer(): void
    {
        $request = Request::create('/staff/operation/save', 'POST', [
            'trip_date' => '2026-12-10',
            'trip_time' => '10:00',
            'adults' => 1,
            'children' => 0,
            'info' => 0,
            'company_id' => DB::table('companies')->value('id'),
            'without_transfer' => true,
            'currency_id' => 1,
            'price' => 100,
            'discount' => 0,
            'rate_tax' => 0,
        ]);

        try {
            (new StaffOperations)->saveOperation(
                $request,
                Mockery::mock(BookingLifecycleService::class),
                Mockery::mock(BookingNotificationDispatcher::class),
                new TicketMailTransportGuard,
            );

            self::fail('A hotel name should be required when transfer is disabled.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $errors = $exception->errors();
            self::assertArrayHasKey('hotel_name', $errors);
            self::assertArrayNotHasKey('pick_time', $errors);
            self::assertArrayNotHasKey('method_payment', $errors);
        }
    }

    public function test_payment_schema_setup_failure_returns_an_actionable_booking_error(): void
    {
        $request = Request::create('/staff/operation/save', 'POST', [
            'trip_date' => '2026-12-10',
            'trip_time' => '10:00',
            'pick_time' => '09:00',
            'adults' => 1,
            'children' => 0,
            'info' => 0,
            'company_id' => DB::table('companies')->value('id'),
            'hotel_name' => 'Hotel for payment',
            'without_transfer' => false,
            'currency_id' => 1,
            'price' => 10,
            'discount' => 0,
            'rate_tax' => 0,
            'tenders' => [
                ['payment_method' => 'cash', 'currency_id' => 1, 'amount' => 10],
            ],
        ]);

        $response = (new StaffOperations)->saveOperation(
            $request,
            Mockery::mock(BookingLifecycleService::class),
            Mockery::mock(BookingNotificationDispatcher::class),
            new TicketMailTransportGuard,
        );

        self::assertSame(
            'لم يكتمل حفظ الحجز أو تسجيل الدفعة؛ تحديث محاسبة العملات غير مثبت. يرجى إبلاغ مسؤول النظام لتثبيت التحديث وإعداد الحسابات، ثم إعادة المحاولة.',
            $response->getSession()->get('error'),
        );
        $this->assertDatabaseHas('operations', [
            'booking_id' => '26010001',
            'amount_total' => 0,
            'amount_paid' => 0,
            'status_payment' => 'pending',
        ]);
    }

    public function test_unconfigured_payment_accounts_return_an_actionable_booking_error(): void
    {
        $request = Request::create('/staff/operation/save', 'POST', [
            'trip_date' => '2026-12-10',
            'trip_time' => '10:00',
            'adults' => 1,
            'children' => 0,
            'info' => 0,
            'company_id' => DB::table('companies')->value('id'),
            'hotel_name' => 'Hotel for payment',
            'without_transfer' => true,
            'currency_id' => 1,
            'price' => 10,
            'discount' => 0,
            'rate_tax' => 0,
            'tenders' => [
                ['payment_method' => 'cash', 'currency_id' => 1, 'amount' => 10],
            ],
        ]);
        $paymentAccounting = Mockery::mock(\App\Services\SplitCurrencyPaymentAccountingService::class);
        $paymentAccounting->shouldReceive('collectStaffBatch')
            ->once()
            ->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(
                503,
                'Payment accounting accounts are not configured for this tenant.',
            ));

        $response = (new StaffOperations)->saveOperation(
            $request,
            Mockery::mock(BookingLifecycleService::class),
            Mockery::mock(BookingNotificationDispatcher::class),
            new TicketMailTransportGuard,
            $paymentAccounting,
        );

        self::assertSame(
            'لم يكتمل حفظ الحجز أو تسجيل الدفعة؛ إعداد حسابات الدفع غير مكتمل. يرجى من مسؤول النظام فتح «إعداد طرق الدفع» وربط طريقة الدفع والعملة بالحساب المناسب وإكمال الحسابات الأساسية، ثم إعادة المحاولة.',
            $response->getSession()->get('error'),
        );
    }
}
