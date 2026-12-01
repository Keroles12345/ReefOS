<?php

namespace Tests\Feature;

use App\Http\Controllers\Staff\StaffOperations;
use App\Http\Middleware\InitializeTenantContext;
use App\Models\Ticket;
use App\Support\TenantContext;
use BaconQrCode\Renderer\Image\Svg;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublicTicketTenantIsolationTest extends TestCase
{
    private const FIRST_TOKEN = 'public-ticket-token-one';

    private const SECOND_TOKEN = 'public-ticket-token-two';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('booking_id')->nullable();
            $table->unsignedBigInteger('id_currency')->nullable();
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->string('custom_hotel_name')->nullable();
            $table->string('trip_date')->nullable();
            $table->string('trip_time')->nullable();
            $table->string('time_pickup')->nullable();
            $table->unsignedInteger('adults')->default(1);
            $table->unsignedInteger('children')->default(0);
            $table->unsignedInteger('infants')->default(0);
            $table->decimal('amount_total', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_remaining', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('symbol')->nullable();
        });

        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });

        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('hotel_id');
            $table->string('pickup_time')->nullable();
        });

        DB::table('currencies')->insert([
            'id' => 1,
            'code' => 'EGP',
            'symbol' => 'EGP',
        ]);
        DB::table('hotels')->insert([
            'id' => 1,
            'tenant_id' => 1,
            'name' => 'Coral Bay Hotel',
        ]);
        DB::table('trips_hotels')->insert([
            'id' => 11,
            'tenant_id' => 1,
            'hotel_id' => 1,
            'pickup_time' => '08:00',
        ]);

        Schema::create('tickets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->string('ticket_code');
            $table->string('token')->unique();
            $table->string('status')->default('active');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
        });

        DB::table('operations')->insert([
            [
                'id' => 101,
                'tenant_id' => 1,
                'booking_id' => '26000101',
                'id_currency' => 1,
                'trip_hotel_id' => 11,
                'custom_hotel_name' => null,
                'trip_date' => '2026-12-01',
                'trip_time' => '09:30',
                'time_pickup' => '08:15',
                'adults' => 2,
                'children' => 0,
                'infants' => 0,
                'amount_total' => 120,
                'amount_paid' => 50,
                'amount_remaining' => 70,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 202,
                'tenant_id' => 2,
                'booking_id' => '26000202',
                'id_currency' => 1,
                'trip_hotel_id' => null,
                'custom_hotel_name' => null,
                'trip_date' => '2026-12-02',
                'trip_time' => '10:30',
                'time_pickup' => null,
                'adults' => 3,
                'children' => 1,
                'infants' => 0,
                'amount_total' => 240,
                'amount_paid' => 240,
                'amount_remaining' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('tickets')->insert([
            [
                'id' => 1,
                'tenant_id' => 1,
                'operation_id' => 101,
                'ticket_code' => 'TICKET-ONE',
                'token' => self::FIRST_TOKEN,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'tenant_id' => 2,
                'operation_id' => 202,
                'ticket_code' => 'TICKET-TWO',
                'token' => self::SECOND_TOKEN,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('operations');
        Schema::dropIfExists('trips_hotels');
        Schema::dropIfExists('hotels');
        Schema::dropIfExists('currencies');

        parent::tearDown();
    }

    public function test_valid_token_shows_ticket_in_its_tenant_and_generates_a_token_qr_link(): void
    {
        $response = $this->get(route('operation.ticket', self::FIRST_TOKEN));

        $response->assertOk()
            ->assertSee('Booking: 26000101')
            ->assertSee('Transfer')
            ->assertSee('Yes')
            ->assertSee('Coral Bay Hotel')
            ->assertSee('08:15 AM')
            ->assertSee('50.00 EGP')
            ->assertSee('70.00 EGP')
            ->assertSee('2026-12-01')
            ->assertDontSee('TICKET-ONE')
            ->assertDontSee('26000202')
            ->assertDontSee('TICKET-TWO');

        $qrCode = $this->qrCodeFromResponse($response->getContent());
        $this->assertSame($this->expectedQrCode(self::FIRST_TOKEN), $qrCode);
        $this->assertFalse(TenantContext::isInitialized());
    }

    public function test_unknown_token_returns_not_found(): void
    {
        $this->get('/ticket/not-a-ticket-token')->assertNotFound();
    }

    public function test_numeric_ticket_id_is_not_a_supported_public_link(): void
    {
        $this->get('/ticket/1')->assertNotFound();
    }

    public function test_ticket_without_pickup_location_displays_no_transfer(): void
    {
        $this->get(route('operation.ticket', self::SECOND_TOKEN))
            ->assertOk()
            ->assertSee('Booking: 26000202')
            ->assertSee('Transfer')
            ->assertSee('No')
            ->assertDontSee('Pickup location');
    }

    public function test_different_initialized_tenant_is_rejected_and_preserved(): void
    {
        $this->withoutMiddleware(InitializeTenantContext::class);
        TenantContext::initialize(1);

        $this->get(route('operation.ticket', self::SECOND_TOKEN))->assertNotFound();

        $this->assertTrue(TenantContext::isInitialized());
        $this->assertSame(1, TenantContext::id());
    }

    public function test_public_ticket_middleware_clears_an_uninitialized_prior_context(): void
    {
        $this->withoutMiddleware(InitializeTenantContext::class);
        TenantContext::clear();

        $this->get(route('operation.ticket', self::FIRST_TOKEN))->assertOk();

        $this->assertFalse(TenantContext::isInitialized());
        $this->assertNull(TenantContext::id());
    }

    public function test_public_ticket_middleware_restores_a_matching_initialized_context(): void
    {
        $this->withoutMiddleware(InitializeTenantContext::class);
        TenantContext::initialize(1);

        $this->get(route('operation.ticket', self::FIRST_TOKEN))->assertOk();

        $this->assertTrue(TenantContext::isInitialized());
        $this->assertSame(1, TenantContext::id());
    }

    public function test_printed_ticket_uses_booking_number_and_shows_payment_and_pickup_details(): void
    {
        TenantContext::initialize(1);
        $ticket = Ticket::query()->where('token', self::FIRST_TOKEN)->firstOrFail();
        $ticket->loadMissing(['operation.currency', 'operation.tripHotel.hotel']);

        $html = view('staff.Operations.ticket-pdf', [
            'ticket' => $ticket,
            'qrCode' => $this->expectedQrCode(self::FIRST_TOKEN),
            'companyName' => 'Sun Travel',
        ])->render();

        $this->assertStringContainsString('26000101', $html);
        $this->assertStringNotContainsString('TICKET-ONE', $html);
        $this->assertStringContainsString('50.00 EGP', $html);
        $this->assertStringContainsString('70.00 EGP', $html);
        $this->assertStringContainsString('Transfer:</strong> Yes', $html);
        $this->assertStringContainsString('Coral Bay Hotel', $html);
        $this->assertStringContainsString('08:15 AM', $html);
    }

    public function test_printed_ticket_without_pickup_shows_no_transfer_and_hides_pickup_details(): void
    {
        TenantContext::initialize(2);
        $ticket = Ticket::query()->where('token', self::SECOND_TOKEN)->firstOrFail();
        $ticket->loadMissing(['operation.currency', 'operation.tripHotel.hotel']);

        $html = view('staff.Operations.ticket-pdf', [
            'ticket' => $ticket,
            'qrCode' => $this->expectedQrCode(self::SECOND_TOKEN),
            'companyName' => 'Sun Travel',
        ])->render();

        $this->assertStringContainsString('26000202', $html);
        $this->assertStringNotContainsString('TICKET-TWO', $html);
        $this->assertStringContainsString('Transfer:</strong> No', $html);
        $this->assertStringNotContainsString('Pickup time:</strong>', $html);
    }

    public function test_pdf_qr_link_uses_the_ticket_token(): void
    {
        TenantContext::initialize(1);
        $ticket = Ticket::query()->where('token', self::FIRST_TOKEN)->firstOrFail();

        $pdf = \Mockery::mock(DomPdf::class);
        $pdf->shouldReceive('download')
            ->once()
            ->with('26000101.pdf')
            ->andReturn(response('26000101.pdf'));

        Pdf::shouldReceive('loadView')
            ->once()
            ->withArgs(function (string $view, array $data): bool {
                $this->assertSame('staff.Operations.ticket-pdf', $view);
                $this->assertSame($this->expectedQrCode(self::FIRST_TOKEN), $data['qrCode']);
                $this->assertSame('26000101', $data['ticket']->operation->booking_id);

                return true;
            })
            ->andReturn($pdf);

        $response = (new StaffOperations)->ticketPdf($ticket);

        $this->assertSame('26000101.pdf', $response->getContent());
    }

    private function qrCodeFromResponse(string $content): string
    {
        $this->assertMatchesRegularExpression(
            '/data:image\\/svg\\+xml;base64,([^"]+)/',
            $content,
        );
        preg_match('/data:image\\/svg\\+xml;base64,([^"]+)/', $content, $matches);

        return $matches[1];
    }

    private function expectedQrCode(string $token): string
    {
        $renderer = new Svg;
        $renderer->setWidth(200);
        $renderer->setHeight(200);

        return base64_encode(
            (new Writer($renderer))->writeString(route('operation.ticket', $token)),
        );
    }
}
