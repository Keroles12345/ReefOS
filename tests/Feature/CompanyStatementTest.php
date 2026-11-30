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

class CompanyStatementTest extends TestCase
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
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('email')->nullable();
            $table->boolean('status')->default(true);
        });
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('symbol')->nullable();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('status');
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
        });
        Schema::create('company_collection_deposits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('company_id');
            $table->decimal('amount', 15, 2);
            $table->date('deposit_date');
            $table->string('region');
            $table->string('request_key');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_id');
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('id_company');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('id_trip')->nullable();
            $table->unsignedBigInteger('id_currency')->nullable();
            $table->date('trip_date');
            $table->integer('adults')->default(0);
            $table->integer('children')->default(0);
            $table->integer('infants')->default(0);
            $table->decimal('amount_total', 10, 2)->default(0);
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_remaining', 10, 2)->default(0);
            $table->decimal('totalamount', 12, 2)->default(0);
            $table->string('booking_status')->default('pending');
            $table->string('status_payment')->default('pending');
            $table->string('status')->default('pending');
        });

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_bookings_without_a_valid_currency_are_not_combined_into_currency_totals(): void
    {
        [$admin, $tenantId] = $this->createAdmin();
        $companyId = $this->createCompany($tenantId, 'Company with unassigned currency');
        $currencyId = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);
        $this->createOperation($tenantId, $companyId, null, null, $currencyId, 'USD-1', '100.00', '40.00', '60.00');
        $this->createOperation($tenantId, $companyId, null, null, null, 'NO-CURRENCY', '75.00', '10.00', '65.00');

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertOk()
            ->assertViewHas('currencySummaries', function ($summaries): bool {
                return $summaries->count() === 1
                    && $summaries->first()->currency_code === 'USD'
                    && (string) $summaries->first()->amount_total === '100.00';
            })
            ->assertViewHas('unassignedCurrencyBookings', 1)
            ->assertSee('Bookings without a currency')
            ->assertSee('NO-CURRENCY');
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach ([
            'operations',
            'company_collection_deposits',
            'journal_lines',
            'journal_entries',
            'accounts',
            'regions',
            'currencies',
            'trips',
            'customers',
            'companies',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_statement_aggregates_original_currency_amounts_exactly_and_exposes_only_contract_details(): void
    {
        [$admin, $tenantId] = $this->createAdmin();
        $companyId = $this->createCompany($tenantId, 'Current company');
        $usd = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);
        $eur = DB::table('currencies')->insertGetId(['code' => 'EUR', 'symbol' => '€']);
        $customerId = DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Statement customer',
            'phone' => 'private-phone',
            'email' => 'private@example.test',
        ]);
        $tripId = DB::table('trips')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Island trip']);
        $this->createOperation($tenantId, $companyId, $customerId, $tripId, $usd, 'USD-1', '123456.78', '100.25', '234.56');
        $this->createOperation($tenantId, $companyId, $customerId, $tripId, $eur, 'EUR-1', '90.15', '20.05', '70.10');

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertOk()
            ->assertViewIs('admin.pages.company_statements')
            ->assertViewHas('currencySummaries', function ($summaries): bool {
                $rows = $summaries->map(fn ($row): array => (array) $row)->all();

                return $rows === [
                    [
                        'currency_code' => 'EUR',
                        'currency_symbol' => '€',
                        'bookings' => 1,
                        'amount_total' => '90.15',
                        'amount_paid' => '20.05',
                        'amount_remaining' => '70.10',
                    ],
                    [
                        'currency_code' => 'USD',
                        'currency_symbol' => '$',
                        'bookings' => 1,
                        'amount_total' => '123456.78',
                        'amount_paid' => '100.25',
                        'amount_remaining' => '234.56',
                    ],
                ];
            })
            ->assertViewHas('bookingDetails', function ($details): bool {
                $row = $details->items()[0];

                return $details->total() === 2
                    && $details->perPage() === 25
                    && $row->booking_id === 'EUR-1'
                    && $row->customer_name === 'Statement customer'
                    && $row->trip_name === 'Island trip'
                    && $row->currency_code === 'EUR'
                    && (string) $row->amount_total === '90.15'
                    && (string) $row->amount_paid === '20.05'
                    && (string) $row->amount_remaining === '70.10'
                    && $row->operation_status === 'cancelled';
            })
            ->assertDontSee('private-phone')
            ->assertDontSee('private@example.test');
    }

    public function test_statement_paginates_all_statuses_and_lists_archived_company(): void
    {
        [$admin, $tenantId] = $this->createAdmin();
        $companyId = $this->createCompany($tenantId, 'Archived company', false);
        $currencyId = DB::table('currencies')->insertGetId(['code' => 'CAD', 'symbol' => '$']);
        for ($i = 1; $i <= 27; $i++) {
            $this->createOperation(
                $tenantId,
                $companyId,
                null,
                null,
                $currencyId,
                'PAGE-'.$i,
                '1.00',
                '0.00',
                '1.00',
                $i % 2 === 0 ? 'cancelled' : 'confirmed',
            );
        }

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements', ['company_id' => $companyId, 'page' => 2]))
            ->assertOk()
            ->assertViewHas('companies', fn ($companies): bool => $companies->contains('id', $companyId))
            ->assertViewHas('selectedCompany', fn ($company): bool => (int) $company->id === $companyId)
            ->assertViewHas('bookingDetails', function ($details): bool {
                return $details->total() === 27
                    && $details->perPage() === 25
                    && $details->currentPage() === 2
                    && count($details->items()) === 2
                    && collect($details->items())->every(
                        fn ($row): bool => in_array($row->booking_status, ['confirmed', 'cancelled'], true)
                    );
            });

        $firstPage = $this->get(
            route('accounting.company-statements', ['company_id' => $companyId]),
            ['Accept' => 'application/json'],
        )->assertOk()->assertJsonPath('hasMore', true);

        $nextPageUrl = $firstPage->json('nextPageUrl');
        $this->assertIsString($nextPageUrl);

        $secondPage = $this->get($nextPageUrl, ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('hasMore', false)
            ->assertJsonPath('nextPageUrl', null)
            ->assertJsonPath('summary', 'Showing 26 to 27 of 27 bookings');

        $this->assertStringContainsString('PAGE-2</td>', $secondPage->json('html'));
        $this->assertStringNotContainsString('PAGE-27</td>', $secondPage->json('html'));
    }

    public function test_statement_rejects_another_tenants_company_and_scopes_companies_and_linked_resources(): void
    {
        [$admin, $tenantId] = $this->createAdmin();
        $otherTenantId = DB::table('tenants')->insertGetId(['name' => 'Other tenant', 'status' => true]);
        $companyId = $this->createCompany($tenantId, 'Visible company');
        $otherCompanyId = $this->createCompany($otherTenantId, 'Private company');
        $currencyId = DB::table('currencies')->insertGetId(['code' => 'GBP', 'symbol' => '£']);
        $foreignCustomerId = DB::table('customers')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Private customer',
            'phone' => 'private-phone',
            'email' => 'private@example.test',
        ]);
        $foreignTripId = DB::table('trips')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Private trip',
        ]);
        $this->createOperation($tenantId, $companyId, $foreignCustomerId, $foreignTripId, $currencyId, 'LOCAL', '10.00', '2.00', '8.00');
        $this->createOperation($otherTenantId, $otherCompanyId, null, null, $currencyId, 'FOREIGN', '999.00', '0.00', '999.00');

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements', ['company_id' => $otherCompanyId]))
            ->assertNotFound();

        $this->get(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertOk()
            ->assertViewHas('companies', fn ($companies): bool => $companies->pluck('name')->all() === ['Visible company'])
            ->assertViewHas('bookingDetails', function ($details): bool {
                $row = $details->items()[0];

                return $details->total() === 1
                    && $row->booking_id === 'LOCAL'
                    && $row->customer_name === null
                    && $row->trip_name === null
                    && $details->getCollection()->pluck('booking_id')->doesntContain('FOREIGN');
            })
            ->assertDontSee('Private customer')
            ->assertDontSee('Private trip');
    }

    public function test_statement_requires_admin_and_companies_view_permission(): void
    {
        $this->get(route('accounting.company-statements'))->assertRedirect(route('Admin.login'));

        [$admin] = $this->createAdmin(false);
        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements'))
            ->assertForbidden();

        $accountant = $this->createUser((int) $admin->tenant_id, 'accountant', true);
        $accountant->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('companies', 'view'),
            'web',
        ));
        $this->actingAs($accountant, 'admin')
            ->get(route('accounting.company-statements'))
            ->assertForbidden();
    }

    public function test_no_selection_skips_operation_queries_and_request_is_read_only(): void
    {
        [$admin, $tenantId] = $this->createAdmin();
        $companyId = $this->createCompany($tenantId, 'Read-only company');
        $currencyId = DB::table('currencies')->insertGetId(['code' => 'AUD', 'symbol' => '$']);
        $this->createOperation($tenantId, $companyId, null, null, $currencyId, 'UNCHANGED', '15.00', '5.00', '10.00');
        $before = [
            'companies' => DB::table('companies')->count(),
            'operations' => DB::table('operations')->count(),
        ];
        $operationSelects = 0;
        DB::listen(function ($query) use (&$operationSelects): void {
            if (preg_match('/^\s*select\b.*\boperations\b/i', $query->sql)) {
                $operationSelects++;
            }
        });

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements'))
            ->assertOk()
            ->assertViewHas('selectedCompany', null)
            ->assertViewHas('currencySummaries', fn ($summaries): bool => $summaries->isEmpty())
            ->assertViewHas('bookingDetails', null);

        $this->assertSame(0, $operationSelects);
        $this->assertSame($before, [
            'companies' => DB::table('companies')->count(),
            'operations' => DB::table('operations')->count(),
        ]);
    }

    public function test_missing_transfer_table_keeps_statement_available_and_disables_transfer(): void
    {
        [$admin, $tenantId] = $this->createAdmin();
        $admin->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('companies', 'create'),
            'web',
        ));
        $companyId = $this->createCompany($tenantId, 'Migration pending company');
        Schema::drop('company_collection_deposits');

        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertOk()
            ->assertViewHas('transferFeatureAvailable', false)
            ->assertSee('Company cashbox transfers are currently unavailable.')
            ->assertDontSee(route('accounting.company-statements.transfer'));

        $this->post(route('accounting.company-statements.transfer'))->assertStatus(503);
        $this->assertSame(0, DB::table('operations')->count());
    }

    public function test_company_and_page_inputs_are_validated(): void
    {
        [$admin] = $this->createAdmin();
        $this->actingAs($admin, 'admin')
            ->from(route('accounting.company-statements'))
            ->get(route('accounting.company-statements', ['company_id' => 'not-an-id']))
            ->assertRedirect(route('accounting.company-statements'))
            ->assertSessionHasErrors('company_id');

        $this->get(route('accounting.company-statements', ['page' => 0]))
            ->assertRedirect(route('accounting.company-statements'))
            ->assertSessionHasErrors('page');
    }

    private function createAdmin(bool $grantPermission = true): array
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Statement tenant', 'status' => true]);
        $admin = $this->createUser($tenantId, 'admin', true);
        if ($grantPermission) {
            $admin->givePermissionTo(Permission::findOrCreate(
                SystemPermissions::name('companies', 'view'),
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

    private function createCompany(int $tenantId, string $name, bool $active = true): int
    {
        return DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => $name,
            'status' => $active,
        ]);
    }

    private function createOperation(
        int $tenantId,
        int $companyId,
        ?int $customerId,
        ?int $tripId,
        ?int $currencyId,
        string $bookingId,
        string $total,
        string $paid,
        string $remaining,
        string $status = 'cancelled',
    ): void {
        DB::table('operations')->insert([
            'tenant_id' => $tenantId,
            'id_company' => $companyId,
            'customer_id' => $customerId,
            'id_trip' => $tripId,
            'id_currency' => $currencyId,
            'booking_id' => $bookingId,
            'trip_date' => '2025-01-01',
            'adults' => 2,
            'children' => 1,
            'infants' => 0,
            'amount_total' => $total,
            'amount_paid' => $paid,
            'amount_remaining' => $remaining,
            'totalamount' => '999999.99',
            'booking_status' => $status,
            'status_payment' => $status === 'cancelled' ? 'refunded' : 'paid',
            'status' => $status,
        ]);
    }
}
