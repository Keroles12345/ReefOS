<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Http\Middleware\RequireSingleCompanyLegacyApi;
use App\Services\PaymentService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class WebsiteApiTest extends TestCase
{
    private const LEGACY_COMPANY_SCOPES = [
        'trips:read',
        'companies:read',
        'bookings:create',
        'bookings:read',
        'bookings:manage',
        'payments:create',
        'payments:refund',
    ];

    private string $apiKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->apiKey = 'mx_live_'.str_repeat('b', 64);

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->string('api_key_prefix', 24)->nullable();
            $table->string('api_key_hash', 64)->nullable();
            $table->date('api_key_expires_at')->nullable();
            $table->timestamp('api_key_last_used_at')->nullable();
            $table->json('api_key_scopes')->nullable();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->unsignedBigInteger('region_id')->nullable();
            $table->time('time_trip')->nullable();
            $table->text('description')->nullable();
            $table->json('includes')->nullable();
            $table->json('excludes')->nullable();
            $table->json('faqs')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('trip_images', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('trip_id');
            $table->string('path');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('hotel_id');
            $table->time('pickup_time')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('status')->default(true);
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->string('symbol')->nullable();
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
        });
        Schema::create('prices_company', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('id_company');
            $table->unsignedBigInteger('id_trip');
            $table->unsignedBigInteger('id_currency');
            $table->decimal('price_adult', 10, 2)->default(0);
            $table->decimal('price_child', 10, 2)->default(0);
            $table->decimal('price_infant', 10, 2)->default(0);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('username');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->boolean('is_super_admin')->default(false);
            $table->timestamps();
        });
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('booking_id');
            $table->unsignedBigInteger('id_trip');
            $table->unsignedBigInteger('id_company');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->unsignedBigInteger('id_currency');
            $table->date('trip_date');
            $table->time('trip_time')->nullable();
            $table->time('time_pickup')->nullable();
            $table->integer('adults')->default(0);
            $table->integer('children')->default(0);
            $table->integer('infants')->default(0);
            $table->decimal('price_adult', 10, 2)->default(0);
            $table->decimal('price_child', 10, 2)->default(0);
            $table->decimal('price_infant', 10, 2)->default(0);
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('amount_total', 10, 2)->default(0);
            $table->decimal('totalamount', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_remaining', 10, 2)->default(0);
            $table->string('status_payment')->default('pending');
            $table->string('status')->default('pending');
            $table->string('booking_status')->default('pending');
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('by_created');
            $table->unsignedBigInteger('accounting_entry_id')->nullable();
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->timestamps();
        });
        Schema::create('tenant_currency_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 15, 6);
        });
        Schema::create('payment_method_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('payment_method');
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('account_id');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('payment_account_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('customer_advances_account_id');
            $table->unsignedBigInteger('sales_returns_account_id');
            $table->unsignedBigInteger('fx_gain_account_id');
            $table->unsignedBigInteger('fx_loss_account_id');
        });
        Schema::create('payment_batches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->char('idempotency_key_hash', 64);
            $table->char('request_hash', 64);
            $table->string('status')->default('processing');
            $table->json('response_body')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key_hash']);
        });
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('user')->nullable();
            $table->string('action');
            $table->text('details');
            $table->timestamp('at');
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no');
            $table->date('entry_date');
            $table->string('description');
            $table->string('region');
            $table->string('status');
            $table->string('entry_type');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('currency_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
        });
        Schema::create('tenant_api_idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->char('key_hash', 64);
            $table->char('request_hash', 64);
            $table->json('response_body')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->unsignedBigInteger('operation_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'key_hash']);
        });
        Schema::create('operation_status_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->string('actor_type')->default('system');
            $table->string('actor_identifier')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamps();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->string('provider');
            $table->string('payment_method')->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->decimal('amount', 10, 2);
            $table->decimal('amount_refunded', 10, 2)->default(0);
            $table->string('currency_code', 10);
            $table->decimal('booking_amount', 15, 2)->nullable();
            $table->decimal('booking_amount_rounding_residual', 15, 8)->nullable();
            $table->decimal('base_amount', 15, 2)->nullable();
            $table->decimal('applied_base_amount', 15, 2)->nullable();
            $table->decimal('unapplied_base_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->string('status')->default('pending');
            $table->string('transaction_reference')->nullable();
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider');
            $table->string('event_id');
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
        });
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('payment_id');
            $table->char('idempotency_key_hash', 64);
            $table->decimal('amount', 10, 2);
            $table->decimal('base_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->string('status')->default('pending');
            $table->string('transaction_reference')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key_hash']);
        });
        Schema::create('booking_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->string('event_type');
            $table->string('recipient');
            $table->timestamps();
            $table->unique(['tenant_id', 'operation_id', 'event_type', 'recipient']);
        });

        Storage::fake('public');
        Notification::fake();
    }

    protected function tearDown(): void
    {
        foreach ([
            'booking_notification_deliveries', 'payment_refunds', 'payment_webhook_events', 'payments',
            'operation_status_history', 'tenant_api_idempotency_keys', 'operations', 'customers', 'users', 'prices_company', 'currencies', 'companies',
            'trips_hotels', 'hotels', 'trip_images', 'trips', 'regions', 'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_api_key_scopes_trip_catalog_and_accepts_a_priced_booking(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Sea Tours',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
        ]);
        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Other Tours',
            'status' => true,
        ]);
        $regionId = DB::table('regions')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Hurghada',
            'is_active' => true,
        ]);
        $tripId = DB::table('trips')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Island trip',
            'region_id' => $regionId,
            'time_trip' => '08:00:00',
            'description' => 'A day on the island',
            'includes' => json_encode(['Lunch']),
            'excludes' => json_encode(['Hotel']),
            'faqs' => json_encode([['question' => 'When?', 'answer' => 'In the morning.']]),
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherTripId = DB::table('trips')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Other tenant trip',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $imagePath = "trips/{$tenantId}/island.webp";
        Storage::disk('public')->put($imagePath, 'webp');
        DB::table('trip_images')->insert([
            'tenant_id' => $tenantId,
            'trip_id' => $tripId,
            'path' => $imagePath,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Local Operator',
            'status' => true,
        ]);
        $currencyId = DB::table('currencies')->insertGetId([
            'name' => 'Egyptian Pound',
            'code' => 'EGP',
            'symbol' => 'E£',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        DB::table('prices_company')->insert([
            'tenant_id' => $tenantId,
            'id_company' => $companyId,
            'id_trip' => $tripId,
            'id_currency' => $currencyId,
            'price_adult' => 100,
            'price_child' => 50,
            'price_infant' => 0,
        ]);
        $userId = DB::table('users')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Company Admin',
            'username' => 'company-admin',
            'email' => 'admin@example.test',
            'password' => 'hashed',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/trips')
            ->assertUnauthorized();

        $this->withToken($this->apiKey)
            ->getJson('/api/v1/trips')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Island trip')
            ->assertJsonPath('data.0.includes.0', 'Lunch')
            ->assertJsonPath('data.0.faqs.0.answer', 'In the morning.')
            ->assertJsonPath('data.0.primary_image', Storage::disk('public')->url($imagePath))
            ->assertJsonPath('data.0.images.0', Storage::disk('public')->url($imagePath))
            ->assertJsonPath('data.0.prices.0.company_id', $companyId);
        $this->withToken($this->apiKey)
            ->getJson('/api/v1/companies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $companyId);
        $this->assertNotNull(DB::table('tenants')->where('id', $tenantId)->value('api_key_last_used_at'));
        $this->withToken($this->apiKey)->getJson('/api/v1/trips/'.$otherTripId)->assertNotFound();

        $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', [
                'trip_id' => $tripId,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'trip_date' => today()->toDateString(),
                'customer' => ['name' => 'Website Customer', 'phone' => '01000000000'],
                'adults' => 2,
                'children' => 1,
                'infants' => 0,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount', '250.00')
            ->assertJsonPath('data.currency', 'EGP');

        $this->assertDatabaseHas('operations', [
            'tenant_id' => $tenantId,
            'id_trip' => $tripId,
            'id_company' => $companyId,
            'by_created' => $userId,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('customers', [
            'tenant_id' => $tenantId,
            'name' => 'Website Customer',
        ]);
    }

    public function test_expired_api_key_is_rejected(): void
    {
        DB::table('tenants')->insert([
            'name' => 'Expired API Tenant',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_expires_at' => today()->subDay()->toDateString(),
        ]);

        $this->withToken($this->apiKey)
            ->getJson('/api/v1/trips')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'انتهت صلاحية مفتاح API.');
    }

    public function test_api_documentation_routes_are_public_and_serve_the_openapi_contract(): void
    {
        $this->get('/api/documentation')
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8');
        $this->assertFileExists(public_path('api-documentation.html'));
        $this->assertStringContainsString('SwaggerUIBundle', file_get_contents(public_path('api-documentation.html')));

        $this->get('/api/openapi.yaml')
            ->assertOk()
            ->assertHeader('content-type', 'application/yaml; charset=UTF-8');
        $this->assertFileExists(public_path('openapi.yaml'));
        $openApi = file_get_contents(public_path('openapi.yaml'));
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'api.')) {
                continue;
            }

            $path = preg_replace('/^api\//', '', $route->uri());
            $this->assertStringContainsString("  /{$path}:", $openApi);
            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $this->assertStringContainsString(strtolower($method).':', $openApi);
            }
        }
    }

    public function test_idempotency_replays_original_booking_and_rejects_reused_key_with_different_payload(): void
    {
        $fixture = $this->seedBookingFixture();
        $payload = $this->bookingPayload($fixture);
        $headers = ['Idempotency-Key' => 'website-order-0001'];

        $first = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $original = $first->json();

        $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $payload, $headers)
            ->assertCreated()
            ->assertHeader('Idempotent-Replay', 'true')
            ->assertExactJson($original);

        $this->assertSame(1, DB::table('operations')->count());
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame(1, DB::table('tenant_api_idempotency_keys')->count());
        $this->assertSame(1, DB::table('booking_notification_deliveries')->where('event_type', 'created')->count());

        $payload['adults'] = 3;
        $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $payload, $headers)
            ->assertStatus(409);
        $this->assertSame(1, DB::table('operations')->count());
    }

    public function test_legacy_booking_idempotency_replay_is_rejected_after_company_binding_changes(): void
    {
        $fixture = $this->seedBookingFixture();
        $payload = $this->bookingPayload($fixture);
        $headers = ['Idempotency-Key' => 'website-order-binding-01'];

        $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', $payload, $headers)
            ->assertCreated();

        DB::table('companies')->where('id', $fixture['companyId'])->delete();
        DB::table('companies')->insert([
            'tenant_id' => $fixture['tenantId'],
            'name' => 'Replacement company',
            'status' => true,
        ]);

        $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', $payload, $headers)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_scope_mismatch');
    }

    public function test_api_scopes_limit_catalog_and_booking_access(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Trips Only',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_scopes' => json_encode(['trips:read']),
        ]);
        DB::table('companies')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Trips Only Company',
            'status' => true,
        ]);
        DB::table('regions')->insert(['tenant_id' => $tenantId, 'name' => 'North', 'is_active' => true]);
        $this->withToken($this->apiKey)->getJson('/api/v1/companies')
            ->assertForbidden()
            ->assertJsonPath('required_scope', 'companies:read');
        $this->withToken($this->apiKey)->getJson('/api/v1/trips')
            ->assertOk();
    }

    public function test_booking_lifecycle_records_valid_transitions_and_rejects_invalid_transitions(): void
    {
        $fixture = $this->seedBookingFixture(['bookings:create', 'bookings:read', 'bookings:manage']);
        $response = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated();
        $bookingId = $response->json('data.booking_id');

        $this->withToken($this->apiKey)->patchJson('/api/v1/bookings/'.$bookingId.'/status', [
            'status' => 'confirmed',
            'reason' => 'Reviewed by operator.',
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->withToken($this->apiKey)->getJson('/api/v1/bookings/'.$bookingId)
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->withToken($this->apiKey)->patchJson('/api/v1/bookings/'.$bookingId.'/status', [
            'status' => 'confirmed',
        ])->assertUnprocessable();
        $this->withToken($this->apiKey)->patchJson('/api/v1/bookings/'.$bookingId.'/status', [
            'status' => 'paid',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('operation_status_history', [
            'tenant_id' => $fixture['tenant_id'],
            'operation_id' => DB::table('operations')->where('booking_id', $bookingId)->value('id'),
            'from_status' => 'pending',
            'to_status' => 'confirmed',
            'changed_by' => null,
            'actor_type' => 'api_key',
            'actor_identifier' => null,
        ]);
    }

    public function test_api_key_scopes_reject_access_after_revocation_and_expiry(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Revoked API Tenant',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_expires_at' => today()->addDay()->toDateString(),
            'api_key_scopes' => json_encode(['trips:read']),
        ]);
        DB::table('companies')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Revoked API Company',
            'status' => true,
        ]);

        $this->withToken($this->apiKey)->getJson('/api/v1/trips')->assertOk();
        DB::table('tenants')->where('id', $tenantId)->update([
            'api_key_prefix' => null,
            'api_key_hash' => null,
        ]);
        $this->withToken($this->apiKey)->getJson('/api/v1/trips')->assertUnauthorized();
    }

    public function test_signed_payment_webhook_is_idempotent_and_updates_booking_and_refund_history(): void
    {
        $fixture = $this->seedBookingFixture(['bookings:create', 'bookings:manage']);
        $booking = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');
        $operationId = DB::table('operations')->where('booking_id', $booking)->value('id');
        DB::table('payments')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'operation_id' => $operationId,
            'provider' => 'generic',
            'payment_method' => 'visa',
            'currency_id' => $fixture['currencyId'],
            'account_id' => $fixture['asset_account_id'],
            'amount' => 200,
            'amount_refunded' => 0,
            'currency_code' => 'EGP',
            'status' => 'pending',
            'transaction_reference' => 'provider-txn-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config()->set('services.marinax_payments.webhook_secrets.generic', 'test-webhook-secret');

        $success = [
            'event_id' => 'evt-success-1',
            'type' => 'payment.succeeded',
            'transaction_reference' => 'provider-txn-1',
            'amount' => 200,
        ];
        $this->sendSignedWebhook($success)->assertOk()->assertJsonPath('duplicate', false);
        $this->sendSignedWebhook($success)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame('paid', DB::table('operations')->where('id', $operationId)->value('booking_status'));
        $this->assertSame('paid', DB::table('operations')->where('id', $operationId)->value('status_payment'));
        $this->assertDatabaseHas('operation_status_history', [
            'operation_id' => $operationId,
            'from_status' => 'pending',
            'to_status' => 'confirmed',
            'actor_type' => 'payment_provider',
        ]);
        $this->assertDatabaseHas('operation_status_history', [
            'operation_id' => $operationId,
            'from_status' => 'confirmed',
            'to_status' => 'paid',
            'actor_type' => 'payment_provider',
        ]);

        $refund = [
            'event_id' => 'evt-refund-1',
            'type' => 'payment.refunded',
            'transaction_reference' => 'provider-txn-1',
            'amount' => 200,
        ];
        $this->sendSignedWebhook($refund)->assertOk()->assertJsonPath('duplicate', false);
        $this->assertSame('refunded', DB::table('operations')->where('id', $operationId)->value('booking_status'));
        $this->assertDatabaseHas('payments', [
            'transaction_reference' => 'provider-txn-1',
            'status' => 'refunded',
            'amount_refunded' => 200,
        ]);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => DB::table('payments')->where('transaction_reference', 'provider-txn-1')->value('id'),
            'status' => 'succeeded',
            'amount' => 200,
        ]);
        $this->assertSame(2, DB::table('payment_webhook_events')->count());
    }

    public function test_successful_gateway_overpayment_is_recorded_as_unapplied_customer_advance(): void
    {
        $fixture = $this->seedBookingFixture(['bookings:create', 'bookings:manage']);
        $booking = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');
        $operationId = DB::table('operations')->where('booking_id', $booking)->value('id');
        DB::table('payments')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'operation_id' => $operationId,
            'provider' => 'generic',
            'payment_method' => 'visa',
            'currency_id' => $fixture['currencyId'],
            'account_id' => $fixture['asset_account_id'],
            'amount' => 300,
            'amount_refunded' => 0,
            'currency_code' => 'EGP',
            'status' => 'pending',
            'transaction_reference' => 'provider-overpayment-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        config()->set('services.marinax_payments.webhook_secrets.generic', 'test-webhook-secret');

        $this->sendSignedWebhook([
            'event_id' => 'evt-overpayment-1',
            'type' => 'payment.succeeded',
            'transaction_reference' => 'provider-overpayment-1',
            'amount' => 300,
        ])->assertOk()->assertJsonPath('duplicate', false);

        $payment = DB::table('payments')->where('transaction_reference', 'provider-overpayment-1')->first();
        $this->assertSame(200.0, (float) $payment->booking_amount);
        $this->assertSame(200.0, (float) $payment->applied_base_amount);
        $this->assertSame(100.0, (float) $payment->unapplied_base_amount);
        $this->assertSame(200.0, (float) DB::table('operations')->where('id', $operationId)->value('amount_paid'));
        $this->assertSame(0.0, (float) DB::table('operations')->where('id', $operationId)->value('amount_remaining'));
        $this->assertEquals(
            (float) DB::table('journal_lines')->where('entry_id', $payment->journal_entry_id)->sum('debit'),
            (float) DB::table('journal_lines')->where('entry_id', $payment->journal_entry_id)->sum('credit'),
        );

        TenantContext::initialize($fixture['tenant_id']);
        try {
            $operation = \App\Models\operations::query()->findOrFail($operationId);
            $debits = app(\App\Services\SplitCurrencyPaymentAccountingService::class)
                ->revenueRecognitionDebits($operation, $fixture['asset_account_id']);
            $this->assertSame(200.0, $debits['advance_amount']);
            $this->assertSame(0.0, $debits['receivables_amount']);
        } finally {
            TenantContext::clear();
        }

        $revenueEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $fixture['tenant_id'],
            'movement_no' => 'REV-OVERPAYMENT-1',
            'entry_date' => today()->toDateString(),
            'description' => 'Revenue recognition fixture',
            'region' => 'Red Sea',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('operations')->where('id', $operationId)->update([
            'accounting_entry_id' => $revenueEntryId,
        ]);
        config()->set('services.marinax_payments.webhook_secrets.generic', 'test-webhook-secret');
        $this->sendSignedWebhook([
            'event_id' => 'evt-overpayment-refund-1',
            'type' => 'payment.refunded',
            'transaction_reference' => 'provider-overpayment-1',
            'amount' => 100,
        ])->assertOk()->assertJsonPath('duplicate', false);

        $refundEntryId = DB::table('payment_refunds')
            ->where('payment_id', $payment->id)
            ->value('journal_entry_id');
        $settings = DB::table('payment_account_settings')
            ->where('tenant_id', $fixture['tenant_id'])
            ->first();
        $this->assertSame(
            66.67,
            (float) DB::table('journal_lines')->where('entry_id', $refundEntryId)
                ->where('account_id', $settings->sales_returns_account_id)->sum('debit'),
        );
        $this->assertSame(
            33.33,
            (float) DB::table('journal_lines')->where('entry_id', $refundEntryId)
                ->where('account_id', $settings->customer_advances_account_id)->sum('debit'),
        );
        $this->assertEquals(
            (float) DB::table('journal_lines')->where('entry_id', $refundEntryId)->sum('debit'),
            (float) DB::table('journal_lines')->where('entry_id', $refundEntryId)->sum('credit'),
        );
    }

    public function test_gateway_capture_after_staff_collection_is_kept_as_unapplied_advance(): void
    {
        $fixture = $this->seedBookingFixture(['bookings:create', 'bookings:manage']);
        $booking = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');
        $operationId = DB::table('operations')->where('booking_id', $booking)->value('id');
        DB::table('payments')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'operation_id' => $operationId,
            'provider' => 'generic',
            'payment_method' => 'visa',
            'currency_id' => $fixture['currencyId'],
            'account_id' => $fixture['asset_account_id'],
            'amount' => 100,
            'currency_code' => 'EGP',
            'status' => 'pending',
            'transaction_reference' => 'provider-race-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        TenantContext::initialize($fixture['tenant_id']);
        try {
            $operation = \App\Models\operations::query()->findOrFail($operationId);
            app(\App\Services\SplitCurrencyPaymentAccountingService::class)->collectStaffBatch(
                $operation,
                [[
                    'payment_method' => 'visa',
                    'currency_id' => $fixture['currencyId'],
                    'amount' => 200,
                ]],
                (string) \Illuminate\Support\Str::uuid(),
            );
        } finally {
            TenantContext::clear();
        }

        config()->set('services.marinax_payments.webhook_secrets.generic', 'test-webhook-secret');
        $this->sendSignedWebhook([
            'event_id' => 'evt-race-1',
            'type' => 'payment.succeeded',
            'transaction_reference' => 'provider-race-1',
            'amount' => 100,
        ])->assertOk()->assertJsonPath('duplicate', false);

        $payment = DB::table('payments')->where('transaction_reference', 'provider-race-1')->first();
        $this->assertSame(0.0, (float) $payment->booking_amount);
        $this->assertSame(0.0, (float) $payment->applied_base_amount);
        $this->assertSame(100.0, (float) $payment->unapplied_base_amount);
        $this->assertSame(200.0, (float) DB::table('operations')->where('id', $operationId)->value('amount_paid'));
        $this->assertSame(0.0, (float) DB::table('operations')->where('id', $operationId)->value('amount_remaining'));
    }

    public function test_currency_specific_payment_account_takes_precedence_over_legacy_method_mapping(): void
    {
        $fixture = $this->seedBookingFixture();
        $eurId = DB::table('currencies')->insertGetId([
            'name' => 'Euro',
            'code' => 'EUR',
            'symbol' => '€',
            'exchange_rate' => 58,
            'is_default' => false,
            'is_active' => true,
        ]);
        if (! Schema::hasColumn('accounts', 'is_cashbox')) {
            Schema::table('accounts', function (Blueprint $table): void {
                $table->boolean('is_cashbox')->default(false);
            });
        }
        DB::table('accounts')->where('id', $fixture['asset_account_id'])->update([
            'is_cashbox' => true,
        ]);
        $eurAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $fixture['tenant_id'],
            'acc_no' => '1107',
            'name' => 'EUR card clearing',
            'type' => 'أصول',
            'is_active' => true,
            'is_cashbox' => true,
            'currency_id' => $eurId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payment_method_accounts')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'payment_method' => 'visa',
            'currency_id' => $eurId,
            'account_id' => $eurAccountId,
            'is_active' => true,
        ]);
        if (! Schema::hasTable('account_payment_methods')) {
            Schema::create('account_payment_methods', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->string('method_key');
                $table->unsignedBigInteger('financial_account_id');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
        DB::table('account_payment_methods')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'method_key' => 'visa',
            'financial_account_id' => $fixture['asset_account_id'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        TenantContext::initialize($fixture['tenant_id']);
        try {
            $mapping = app(\App\Services\SplitCurrencyPaymentAccountingService::class)
                ->mapping('visa', $eurId);

            $this->assertSame($eurAccountId, (int) $mapping->account_id);
            $this->assertSame($eurAccountId, (int) $mapping->account->id);

            DB::table('accounts')->where('id', $eurAccountId)->update(['is_cashbox' => false]);
            try {
                app(\App\Services\SplitCurrencyPaymentAccountingService::class)
                    ->mapping('visa', $eurId);
                $this->fail('An invalid exact mapping must not fall through to the legacy mapping.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertSame(
                    'Payment accounts must be active tenant-owned cashbox assets in the tender currency.',
                    $exception->errors()['account_id'][0],
                );
            }
        } finally {
            TenantContext::clear();
        }
    }

    public function test_legacy_payment_mapping_is_used_only_when_account_currency_matches(): void
    {
        $fixture = $this->seedBookingFixture();
        $eurId = DB::table('currencies')->insertGetId([
            'name' => 'Euro',
            'code' => 'EUR',
            'symbol' => '€',
            'exchange_rate' => 58,
            'is_default' => false,
            'is_active' => true,
        ]);
        if (! Schema::hasColumn('accounts', 'is_cashbox')) {
            Schema::table('accounts', function (Blueprint $table): void {
                $table->boolean('is_cashbox')->default(false);
            });
        }
        DB::table('accounts')->where('id', $fixture['asset_account_id'])->update([
            'is_cashbox' => true,
        ]);
        if (! Schema::hasTable('account_payment_methods')) {
            Schema::create('account_payment_methods', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->string('method_key');
                $table->unsignedBigInteger('financial_account_id');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
        DB::table('account_payment_methods')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'method_key' => 'visa',
            'financial_account_id' => $fixture['asset_account_id'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payment_method_accounts')->where('tenant_id', $fixture['tenant_id'])->delete();

        TenantContext::initialize($fixture['tenant_id']);
        try {
            $service = app(\App\Services\SplitCurrencyPaymentAccountingService::class);
            $mapping = $service->mapping('visa', $fixture['currencyId']);
            $this->assertSame($fixture['asset_account_id'], (int) $mapping->account_id);

            try {
                $service->mapping('visa', $eurId);
                $this->fail('A legacy account in another currency must not be used.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertSame(
                    'Account currency does not match the required currency.',
                    $exception->errors()['account_id'][0],
                );
            }
        } finally {
            TenantContext::clear();
        }
    }

    public function test_staff_overpayment_error_explains_converted_total_remaining_and_excess(): void
    {
        $fixture = $this->seedBookingFixture();
        $booking = $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');

        TenantContext::initialize($fixture['tenant_id']);
        try {
            $operation = \App\Models\operations::query()
                ->where('booking_id', $booking)
                ->firstOrFail();

            try {
                app(\App\Services\SplitCurrencyPaymentAccountingService::class)->collectStaffBatch(
                    $operation,
                    [[
                        'payment_method' => 'visa',
                        'currency_id' => $fixture['currencyId'],
                        'amount' => 250,
                    ]],
                    (string) \Illuminate\Support\Str::uuid(),
                );
                $this->fail('An overpayment must be rejected.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $message = $exception->errors()['tenders'][0];
                $this->assertStringContainsString('250.00 EGP', $message);
                $this->assertStringContainsString('200.00 EGP', $message);
                $this->assertStringContainsString('50.00 EGP', $message);
                $this->assertStringContainsString('reduce one or more tender amounts', $message);
            }

            $this->assertSame(
                0,
                DB::table('payment_batches')
                    ->where('tenant_id', $fixture['tenant_id'])
                    ->where('operation_id', $operation->id)
                    ->count(),
            );
        } finally {
            TenantContext::clear();
        }
    }

    public function test_payment_webhook_rejects_bad_signatures_and_reused_event_ids_with_changed_payload(): void
    {
        config()->set('services.marinax_payments.webhook_secrets.generic', 'test-webhook-secret');
        $payload = [
            'event_id' => 'evt-missing-payment',
            'type' => 'payment.failed',
            'transaction_reference' => 'no-such-reference',
            'amount' => 1,
        ];
        $this->postJson('/api/webhooks/payments/generic', $payload, ['X-Payment-Signature' => 'invalid'])
            ->assertUnauthorized();

        $fixture = $this->seedBookingFixture();
        $booking = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');
        $operationId = DB::table('operations')->where('booking_id', $booking)->value('id');
        DB::table('payments')->insert([
            'tenant_id' => $fixture['tenant_id'],
            'operation_id' => $operationId,
            'provider' => 'generic',
            'payment_method' => 'visa',
            'currency_id' => $fixture['currencyId'],
            'account_id' => $fixture['asset_account_id'],
            'amount' => 1,
            'currency_code' => 'EGP',
            'status' => 'pending',
            'transaction_reference' => 'provider-txn-2',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $payload['transaction_reference'] = 'provider-txn-2';
        $this->sendSignedWebhook($payload)->assertOk();
        $payload['amount'] = 2;
        $this->sendSignedWebhook($payload)->assertStatus(409);
    }

    public function test_payment_intent_is_not_claimed_or_created_without_a_provider(): void
    {
        $fixture = $this->seedBookingFixture(['bookings:create', 'payments:create']);
        $booking = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');

        $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings/'.$booking.'/payments', ['amount' => 100], ['Idempotency-Key' => 'payment-req-001'])
            ->assertStatus(503);
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_refund_reservations_are_idempotent_and_prevent_over_refunding(): void
    {
        config()->set('services.marinax_payments.provider', 'generic');
        $fixture = $this->seedBookingFixture(['bookings:create', 'payments:refund']);
        $booking = $this->withToken($this->apiKey)->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated()
            ->json('data.booking_id');
        $operationId = DB::table('operations')->where('booking_id', $booking)->value('id');
        $journalEntryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $fixture['tenant_id'],
            'movement_no' => 'PAY-TEST',
            'entry_date' => today()->toDateString(),
            'description' => 'Payment fixture',
            'region' => 'Red Sea',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $fixture['tenant_id'],
            'operation_id' => $operationId,
            'provider' => 'generic',
            'payment_method' => 'visa',
            'currency_id' => $fixture['currencyId'],
            'account_id' => $fixture['asset_account_id'],
            'amount' => 100,
            'currency_code' => 'EGP',
            'booking_amount' => 100,
            'base_amount' => 100,
            'applied_base_amount' => 100,
            'unapplied_base_amount' => 0,
            'exchange_rate' => 1,
            'journal_entry_id' => $journalEntryId,
            'status' => 'succeeded',
            'transaction_reference' => 'refund-txn-1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $gateway = new class implements PaymentGateway
        {
            public int $refundCalls = 0;

            public function createIntent(string $idempotencyKey, int $amountMinor, string $currency, array $metadata): array
            {
                return ['transaction_reference' => 'intent-1', 'redirect_url' => null];
            }

            public function refund(string $transactionReference, string $idempotencyKey, int $amountMinor): void
            {
                $this->refundCalls++;
            }
        };
        app()->instance(PaymentGateway::class, $gateway);

        $this->withToken($this->apiKey)->postJson('/api/v1/payments/'.$paymentId.'/refund', ['amount' => 60], ['Idempotency-Key' => 'refund-req-001'])
            ->assertAccepted();
        $this->withToken($this->apiKey)->postJson('/api/v1/payments/'.$paymentId.'/refund', ['amount' => 60], ['Idempotency-Key' => 'refund-req-001'])
            ->assertAccepted();
        $this->withToken($this->apiKey)->postJson('/api/v1/payments/'.$paymentId.'/refund', ['amount' => 50], ['Idempotency-Key' => 'refund-req-001'])
            ->assertUnprocessable();
        $this->withToken($this->apiKey)->postJson('/api/v1/payments/'.$paymentId.'/refund', ['amount' => 50], ['Idempotency-Key' => 'refund-req-002'])
            ->assertUnprocessable();

        $this->assertSame(2, $gateway->refundCalls);
        $this->assertSame(1, DB::table('payment_refunds')->count());

        $otherApiKey = 'mx_live_'.str_repeat('c', 64);
        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Other tenant',
            'status' => true,
            'api_key_prefix' => substr($otherApiKey, 0, 24),
            'api_key_hash' => hash('sha256', $otherApiKey),
        ]);
        $otherOperation = (array) DB::table('operations')->where('id', $operationId)->first();
        unset($otherOperation['id']);
        $otherOperation['tenant_id'] = $otherTenantId;
        $otherOperation['booking_id'] = 'FOREIGN-BOOKING';
        $otherOperationId = DB::table('operations')->insertGetId($otherOperation);
        $otherPaymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $otherTenantId,
            'operation_id' => $otherOperationId,
            'provider' => 'generic',
            'amount' => 100,
            'currency_code' => 'EGP',
            'status' => 'succeeded',
            'transaction_reference' => 'foreign-refund-txn',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->withToken($this->apiKey)
            ->postJson('/api/v1/payments/'.$otherPaymentId.'/refund', ['amount' => 50], ['Idempotency-Key' => 'refund-foreign-001'])
            ->assertNotFound();
    }

    private function sendSignedWebhook(array $payload)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $body, 'test-webhook-secret');

        return $this->call(
            'POST',
            '/api/webhooks/payments/generic',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_PAYMENT_SIGNATURE' => $signature,
            ],
            $body,
        );
    }

    private function seedBookingFixture(?array $scopes = null): array
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Booking Fixture',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_scopes' => $scopes ? json_encode($scopes) : null,
        ]);
        $regionId = DB::table('regions')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Red Sea',
            'is_active' => true,
        ]);
        $tripId = DB::table('trips')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Fixture trip',
            'region_id' => $regionId,
            'time_trip' => '08:00:00',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Fixture company',
            'status' => true,
        ]);
        $currencyId = DB::table('currencies')->insertGetId([
            'name' => 'Egyptian Pound',
            'code' => 'EGP',
            'symbol' => 'E£',
            'exchange_rate' => 1,
            'is_default' => true,
            'is_active' => true,
        ]);
        DB::table('prices_company')->insert([
            'tenant_id' => $tenantId,
            'id_company' => $companyId,
            'id_trip' => $tripId,
            'id_currency' => $currencyId,
            'price_adult' => 100,
            'price_child' => 50,
            'price_infant' => 0,
        ]);
        $assetAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '1010',
            'name' => 'Visa clearing',
            'type' => 'أصول',
            'is_active' => true,
            'currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $advanceAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '2100',
            'name' => 'Customer advances',
            'type' => 'خصوم',
            'is_active' => true,
            'currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $salesReturnAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '4100',
            'name' => 'Sales returns',
            'type' => 'إيرادات',
            'is_active' => true,
            'currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fxGainAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '4200',
            'name' => 'FX gains',
            'type' => 'إيرادات',
            'is_active' => true,
            'currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fxLossAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => '5100',
            'name' => 'FX losses',
            'type' => 'مصروفات',
            'is_active' => true,
            'currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('payment_method_accounts')->insert([
            'tenant_id' => $tenantId,
            'payment_method' => 'visa',
            'currency_id' => $currencyId,
            'account_id' => $assetAccountId,
            'is_active' => true,
        ]);
        DB::table('payment_account_settings')->insert([
            'tenant_id' => $tenantId,
            'customer_advances_account_id' => $advanceAccountId,
            'sales_returns_account_id' => $salesReturnAccountId,
            'fx_gain_account_id' => $fxGainAccountId,
            'fx_loss_account_id' => $fxLossAccountId,
        ]);

        DB::table('users')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Fixture Admin',
            'username' => 'fixture-admin',
            'email' => 'fixture@example.test',
            'password' => 'hashed',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return compact('tenantId', 'tripId', 'companyId', 'currencyId', 'assetAccountId')
            + ['tenant_id' => $tenantId, 'asset_account_id' => $assetAccountId];
    }

    private function bookingPayload(array $fixture): array
    {
        return [
            'trip_id' => $fixture['tripId'],
            'company_id' => $fixture['companyId'],
            'currency_id' => $fixture['currencyId'],
            'trip_date' => today()->toDateString(),
            'customer' => ['name' => 'Idempotent Customer', 'phone' => '01000000000'],
            'adults' => 2,
            'children' => 0,
            'infants' => 0,
        ];
    }

    public function test_tenant_api_rate_limit_is_enforced(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Rate Limited Tenant',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
        ]);
        DB::table('companies')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Rate Limited Company',
            'status' => true,
        ]);
        Log::spy();

        for ($request = 0; $request < 60; $request++) {
            $this->withToken($this->apiKey)->getJson('/api/v1/trips')->assertOk();
        }

        $this->withToken($this->apiKey)
            ->getJson('/api/v1/trips')
            ->assertTooManyRequests();
    }

    public function test_booking_api_rate_limit_allows_ten_requests_then_rejects_the_next(): void
    {
        $this->seedBookingFixture(self::LEGACY_COMPANY_SCOPES);

        for ($request = 0; $request < 10; $request++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
                ->withToken($this->apiKey)
                ->postJson('/api/v1/bookings', [])
                ->assertUnprocessable();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.78'])
            ->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', [])
            ->assertUnprocessable();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', [])
            ->assertTooManyRequests();
    }

    public function test_legacy_api_rejects_tenants_without_one_unambiguous_company(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Ambiguous API Tenant',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_scopes' => json_encode(self::LEGACY_COMPANY_SCOPES),
        ]);
        DB::table('companies')->insert([
            [
                'tenant_id' => $tenantId,
                'name' => 'Active company',
                'status' => true,
            ],
            [
                'tenant_id' => $tenantId,
                'name' => 'Inactive historical company',
                'status' => false,
            ],
        ]);

        $this->assertCompanySensitiveLegacyRoutesDenied();
    }

    public function test_legacy_api_rejects_company_specific_access_when_tenant_has_no_company(): void
    {
        DB::table('tenants')->insert([
            'name' => 'Unassigned API Tenant',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_scopes' => json_encode(self::LEGACY_COMPANY_SCOPES),
        ]);

        $this->assertCompanySensitiveLegacyRoutesDenied();
    }

    public function test_legacy_api_rejects_an_inactive_single_company(): void
    {
        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Inactive Company API Tenant',
            'status' => true,
            'api_key_prefix' => substr($this->apiKey, 0, 24),
            'api_key_hash' => hash('sha256', $this->apiKey),
            'api_key_scopes' => json_encode(self::LEGACY_COMPANY_SCOPES),
        ]);
        DB::table('companies')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Inactive company',
            'status' => false,
        ]);

        $this->assertCompanySensitiveLegacyRoutesDenied();
    }

    public function test_legacy_company_guard_logs_when_tenant_context_is_missing(): void
    {
        TenantContext::clear();
        Log::spy();

        $response = app(RequireSingleCompanyLegacyApi::class)->handle(
            Request::create('/api/v1/trips', 'GET'),
            fn (): Response => response()->noContent(),
        );

        $this->assertSame(403, $response->getStatusCode());
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Legacy tenant API request rejected because company binding is unavailable'
                && $context['tenant_id'] === null
                && $context['reason'] === 'tenant_context_missing');
    }

    public function test_in_flight_legacy_request_keeps_its_company_binding_after_deactivation(): void
    {
        $fixture = $this->seedBookingFixture(self::LEGACY_COMPANY_SCOPES);
        TenantContext::initialize($fixture['tenantId']);

        try {
            $response = app(RequireSingleCompanyLegacyApi::class)->handle(
                Request::create('/api/v1/trips', 'GET'),
                function (Request $request) use ($fixture): Response {
                    DB::table('companies')
                        ->where('id', $fixture['companyId'])
                        ->update(['status' => false]);

                    return response()->json([
                        'company_id' => $request->attributes->get('legacy_api_company_id'),
                    ]);
                },
            );
        } finally {
            TenantContext::clear();
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($fixture['companyId'], json_decode($response->getContent(), true)['company_id']);
        $this->withToken($this->apiKey)
            ->getJson('/api/v1/trips')
            ->assertForbidden()
            ->assertJsonPath('code', 'legacy_api_company_binding_required');
    }

    public function test_booking_rejects_a_company_owned_by_another_tenant_without_writes(): void
    {
        $fixture = $this->seedBookingFixture(self::LEGACY_COMPANY_SCOPES);
        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Another tenant',
            'status' => true,
        ]);
        $otherCompanyId = DB::table('companies')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Another tenant company',
            'status' => true,
        ]);
        $payload = $this->bookingPayload($fixture);
        $payload['company_id'] = $otherCompanyId;

        $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', $payload)
            ->assertUnprocessable();

        $this->assertSame(0, DB::table('operations')->count());
        $this->assertSame(0, DB::table('customers')->count());
    }

    public function test_legacy_company_rebinding_hides_old_catalog_bookings_and_payments(): void
    {
        $fixture = $this->seedBookingFixture(self::LEGACY_COMPANY_SCOPES);
        $bookingResponse = $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated();
        $bookingId = $bookingResponse->json('data.booking_id');
        $operationId = DB::table('operations')->where('booking_id', $bookingId)->value('id');
        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $fixture['tenantId'],
            'operation_id' => $operationId,
            'provider' => 'test',
            'amount' => 25,
            'currency_code' => 'EGP',
            'status' => 'succeeded',
            'transaction_reference' => 'rebound-payment-reference',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('companies')->where('id', $fixture['companyId'])->delete();
        $replacementCompanyId = DB::table('companies')->insertGetId([
            'tenant_id' => $fixture['tenantId'],
            'name' => 'Replacement company',
            'status' => true,
        ]);
        config(['services.marinax_payments.provider' => 'test']);

        $this->withToken($this->apiKey)
            ->getJson('/api/v1/companies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $replacementCompanyId);
        $this->withToken($this->apiKey)
            ->getJson('/api/v1/trips')
            ->assertOk()
            ->assertJsonCount(0, 'data.0.prices');
        $this->withToken($this->apiKey)
            ->getJson('/api/v1/trips/'.$fixture['tripId'])
            ->assertOk()
            ->assertJsonCount(0, 'data.prices');
        $this->withToken($this->apiKey)->getJson('/api/v1/bookings/'.$bookingId)->assertNotFound();
        $this->withToken($this->apiKey)
            ->patchJson('/api/v1/bookings/'.$bookingId.'/status', ['status' => 'confirmed'])
            ->assertNotFound();
        $this->withToken($this->apiKey)
            ->withHeader('Idempotency-Key', 'rebound-payment-create-01')
            ->postJson('/api/v1/bookings/'.$bookingId.'/payments', ['amount' => 10])
            ->assertNotFound();
        $this->withToken($this->apiKey)
            ->withHeader('Idempotency-Key', 'rebound-refund-create-01')
            ->postJson('/api/v1/payments/'.$paymentId.'/refund', ['amount' => 10])
            ->assertNotFound();
    }

    public function test_payment_service_rejects_bookings_and_refunds_outside_the_bound_company(): void
    {
        $fixture = $this->seedBookingFixture();
        $bookingResponse = $this->withToken($this->apiKey)
            ->postJson('/api/v1/bookings', $this->bookingPayload($fixture))
            ->assertCreated();
        $operationId = DB::table('operations')
            ->where('booking_id', $bookingResponse->json('data.booking_id'))
            ->value('id');
        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $fixture['tenantId'],
            'operation_id' => $operationId,
            'provider' => 'test',
            'amount' => 25,
            'currency_code' => 'EGP',
            'status' => 'succeeded',
            'transaction_reference' => 'test-payment-reference',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherCompanyId = DB::table('companies')->insertGetId([
            'tenant_id' => $fixture['tenantId'],
            'name' => 'Other real company',
            'status' => true,
        ]);

        config(['services.marinax_payments.provider' => 'test']);
        TenantContext::initialize($fixture['tenantId']);

        try {
            try {
                app(PaymentService::class)->createIntent(
                    $bookingResponse->json('data.booking_id'),
                    10,
                    'test-payment-idempotency-01',
                    $otherCompanyId,
                );
                $this->fail('Payment creation should reject a booking outside the bound company.');
            } catch (ModelNotFoundException) {
                $this->assertSame(1, DB::table('payments')->count());
            }

            try {
                app(PaymentService::class)->refund(
                    $paymentId,
                    10,
                    'test-refund-idempotency-01',
                    $otherCompanyId,
                );
                $this->fail('Refund creation should reject a payment outside the bound company.');
            } catch (ModelNotFoundException) {
                $this->assertSame(0, DB::table('payment_refunds')->count());
            }
        } finally {
            TenantContext::clear();
        }
    }

    private function assertCompanySensitiveLegacyRoutesDenied(): void
    {
        $requests = [
            fn () => $this->withToken($this->apiKey)->getJson('/api/v1/companies'),
            fn () => $this->withToken($this->apiKey)->getJson('/api/v1/trips'),
            fn () => $this->withToken($this->apiKey)->getJson('/api/v1/trips/999'),
            fn () => $this->withToken($this->apiKey)->postJson('/api/v1/bookings', []),
            fn () => $this->withToken($this->apiKey)->getJson('/api/v1/bookings/unknown'),
            fn () => $this->withToken($this->apiKey)->patchJson('/api/v1/bookings/unknown/status', ['status' => 'confirmed']),
            fn () => $this->withToken($this->apiKey)
                ->postJson('/api/v1/bookings/unknown/payments', ['amount' => 1], ['Idempotency-Key' => 'company-payment-01']),
            fn () => $this->withToken($this->apiKey)
                ->postJson('/api/v1/payments/999/refund', ['amount' => 1], ['Idempotency-Key' => 'company-refund-01']),
        ];

        foreach ($requests as $request) {
            $request()
                ->assertForbidden()
                ->assertJsonPath('code', 'legacy_api_company_binding_required');
        }
    }
}
