<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\OperationAssignmentController;
use App\Models\User;
use App\Services\CompanyReceivableAccountService;
use App\Services\EmployeeCustodyService;
use App\Services\OperationRevenueAccountService;
use App\Support\SystemPermissions;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CompanyCollectionTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPermissionTables();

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
            $table->unsignedBigInteger('tenant_id')->nullable();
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
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('movement_no');
            $table->date('entry_date');
            $table->text('description')->nullable();
            $table->string('region');
            $table->string('status');
            $table->string('entry_type');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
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
            $table->unsignedBigInteger('received_by')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'request_key']);
            $table->unique('journal_entry_id');
        });
        Schema::create('employee_custody_deposits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('key')->nullable();
            $table->text('value')->nullable();
        });
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('user')->nullable();
            $table->string('action')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('at')->nullable();
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('symbol')->nullable();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id')->nullable();
            $table->string('name')->nullable();
            $table->boolean('status')->default(true);
        });
        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id')->nullable();
            $table->string('name')->nullable();
            $table->boolean('status')->default(true);
        });
        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('hotel_id');
            $table->boolean('status')->default(true);
        });
        Schema::create('operation_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('operation_id');
            $table->string('type');
            $table->unsignedBigInteger('resource_id');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->date('assign_date');
            $table->timestamps();
        });
        Schema::create('staff_region_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('region_id');
            $table->timestamps();
        });
        Schema::create('boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('ownership_type');
            $table->unsignedBigInteger('revenue_account_id')->nullable();
        });
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name')->nullable();
            $table->string('ownership_type')->nullable();
            $table->unsignedBigInteger('revenue_account_id')->nullable();
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('booking_id');
            $table->unsignedBigInteger('id_trip')->nullable();
            $table->unsignedBigInteger('id_company')->nullable();
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->unsignedBigInteger('id_currency')->nullable();
            $table->unsignedBigInteger('by_created')->nullable();
            $table->date('trip_date');
            $table->string('status');
            $table->string('booking_status')->nullable();
            $table->unsignedBigInteger('accounting_entry_id')->nullable();
            $table->decimal('amount_total', 15, 2);
            $table->decimal('amount_paid', 15, 2);
            $table->decimal('amount_remaining', 15, 2)->default(0);
            $table->decimal('totalamount', 15, 2);
            $table->integer('adults')->default(1);
            $table->integer('children')->default(0);
            $table->integer('infants')->default(0);
            $table->string('status_payment')->nullable();
            $table->timestamps();
        });

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        Auth::shouldUse('web');
        foreach ([
            'operations', 'boats', 'vehicles', 'staff_region_assignments', 'operation_assignments',
            'trips_hotels', 'hotels', 'trips', 'currencies', 'audit_log', 'settings',
            'employee_custody_deposits', 'company_collection_deposits', 'journal_lines',
            'journal_entries', 'accounts', 'regions', 'companies', 'users', 'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_partial_transfer_posts_balanced_cashbox_journal_and_is_idempotent(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '100.00', '25.00');
        $payload = $this->transferPayload($companyId, $regionName, '30.25');

        $this->actingAs($admin, 'admin')
            ->post(route('accounting.company-statements.transfer'), $payload)
            ->assertRedirect(route('accounting.company-statements', ['company_id' => $companyId]));
        $this->post(route('accounting.company-statements.transfer'), $payload)
            ->assertRedirect(route('accounting.company-statements', ['company_id' => $companyId]));

        $deposit = DB::table('company_collection_deposits')->first();
        $this->assertSame('30.25', (string) $deposit->amount);
        $this->assertSame(1, DB::table('company_collection_deposits')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'like', 'COMPANY-COLLECTION-%')->count());

        $entryId = (int) $deposit->journal_entry_id;
        $lines = DB::table('journal_lines')->where('entry_id', $entryId)->get();
        $this->assertCount(2, $lines);
        $this->assertSame('30.25', (string) $lines->sum('debit'));
        $this->assertSame('30.25', (string) $lines->sum('credit'));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $entryId)->value('status'));
        TenantContext::initialize($tenantId);
        $this->assertSame('44.75', app(CompanyReceivableAccountService::class)->balanceForCompany($companyId));
        $this->assertSame(1, DB::table('audit_log')->where('action', 'توريد تحصيلات شركة للصندوق')->count());
    }

    public function test_overdraw_and_inactive_region_leave_no_partial_records(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '20.00');
        $payload = $this->transferPayload($companyId, $regionName, '20.01');
        $beforeEntries = DB::table('journal_entries')->count();

        $this->actingAs($admin, 'admin')
            ->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $payload)
            ->assertRedirect(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertSessionHasErrors('amount');
        $this->assertSame(0, DB::table('company_collection_deposits')->count());
        $this->assertSame($beforeEntries, DB::table('journal_entries')->count());

        DB::table('regions')->where('name', $regionName)->update(['is_active' => false]);
        $payload['amount'] = '5.00';
        $payload['request_key'] = (string) \Illuminate\Support\Str::uuid();
        $this->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $payload)
            ->assertSessionHasErrors('region');
        $this->assertSame(0, DB::table('company_collection_deposits')->count());
    }

    public function test_transfer_enforces_permission_and_tenant_company_ownership(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $otherTenant = DB::table('tenants')->insertGetId(['name' => 'Foreign tenant', 'status' => true]);
        $otherCompanyId = DB::table('companies')->insertGetId([
            'tenant_id' => $otherTenant,
            'name' => 'Foreign company',
            'status' => true,
        ]);
        $this->seedReceivableBalance($tenantId, $companyId, '50.00');
        $payload = $this->transferPayload($otherCompanyId, $regionName, '5.00');

        $this->actingAs($admin, 'admin')
            ->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $payload)
            ->assertSessionHasErrors('company_id');
        $this->assertSame(0, DB::table('company_collection_deposits')->count());

        $readOnly = $this->createUser($tenantId, 'admin', true);
        $readOnly->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('companies', 'view'),
            'web',
        ));
        $this->actingAs($readOnly, 'admin')
            ->post(route('accounting.company-statements.transfer'), $this->transferPayload($companyId, $regionName, '5.00'))
            ->assertForbidden();
    }

    public function test_new_egp_company_operation_posting_uses_company_receivable_not_cash_or_employee_custody(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Posting tenant', 'status' => true]);
        $staff = $this->createUser($tenantId, 'staff', false);
        $regionId = DB::table('regions')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Posting region',
            'is_active' => true,
        ]);
        DB::table('staff_region_assignments')->insert([
            'user_id' => $staff->id,
            'region_id' => $regionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'EGP client',
            'status' => true,
        ]);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1201',
            'name' => 'العملاء (المدينون)',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $currencyId = DB::table('currencies')->insertGetId(['code' => 'EGP', 'symbol' => 'ج.م']);
        $tripId = DB::table('trips')->insertGetId([
            'tenant_id' => $tenantId,
            'region_id' => $regionId,
            'name' => 'Company trip',
            'status' => true,
        ]);
        $hotelId = DB::table('hotels')->insertGetId([
            'tenant_id' => $tenantId,
            'region_id' => $regionId,
            'name' => 'Company hotel',
            'status' => true,
        ]);
        $tripHotelId = DB::table('trips_hotels')->insertGetId([
            'tenant_id' => $tenantId,
            'trip_id' => $tripId,
            'hotel_id' => $hotelId,
            'status' => true,
        ]);
        $boatId = DB::table('boats')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Internal boat',
            'ownership_type' => 'internal',
        ]);
        $operationId = DB::table('operations')->insertGetId([
            'tenant_id' => $tenantId,
            'booking_id' => 'EGP-COMPANY-1',
            'id_trip' => $tripId,
            'id_company' => $companyId,
            'trip_hotel_id' => $tripHotelId,
            'id_currency' => $currencyId,
            'by_created' => $staff->id,
            'trip_date' => '2026-11-30',
            'status' => 'complete',
            'amount_total' => '100.00',
            'amount_paid' => '40.00',
            'amount_remaining' => '60.00',
            'totalamount' => '100.00',
        ]);
        DB::table('operation_assignments')->insert([
            'tenant_id' => $tenantId,
            'operation_id' => $operationId,
            'type' => 'boat',
            'resource_id' => $boatId,
            'assign_date' => '2026-11-30',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        TenantContext::initialize($tenantId);
        $this->actingAs($staff, 'staff');
        Auth::shouldUse('staff');
        $response = (new OperationAssignmentController())->postToAccounting(
            Request::create('/operation-assignments/post-to-accounting', 'POST', [
                'operation_ids' => [$operationId],
                'region' => 'Posting region',
            ]),
            app(OperationRevenueAccountService::class),
            app(EmployeeCustodyService::class),
            app(CompanyReceivableAccountService::class),
        );
        $this->assertSame(302, $response->getStatusCode());

        $entryId = (int) DB::table('operations')->where('id', $operationId)->value('accounting_entry_id');
        $companyAccountId = (int) DB::table('accounts')->where('acc_no', 'COM-'.$companyId)->value('id');
        $lines = DB::table('journal_lines')->where('entry_id', $entryId)->get();
        $this->assertSame(1, $lines->where('account_id', $companyAccountId)->count());
        $this->assertEquals(40.00, (float) $lines->firstWhere('account_id', $companyAccountId)->debit);
        $this->assertSame(0, $lines->where('account_id', DB::table('accounts')->where('name', 'الصندوق')->value('id'))->count());
        $this->assertSame(0, DB::table('accounts')->where('acc_no', 'EMP-'.$staff->id)->count());
        $this->assertEquals(100.00, (float) $lines->sum('debit'));
        $this->assertEquals(100.00, (float) $lines->sum('credit'));
        $this->assertEquals(60.00, (float) $lines->firstWhere(
            'account_id',
            DB::table('accounts')->where('acc_no', '1201')->value('id'),
        )->debit);
        $this->assertSame('40.00', app(CompanyReceivableAccountService::class)->balanceForCompany($companyId));
    }

    public function test_accounting_backup_includes_company_deposit_rows(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Backup tenant', 'status' => true]);
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Backup company',
            'status' => true,
        ]);
        DB::table('company_collection_deposits')->insert([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'amount' => '12.34',
            'deposit_date' => '2026-11-30',
            'region' => 'Archive',
            'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantContext::initialize($tenantId);

        $method = new \ReflectionMethod(AccountingController::class, 'storeBackup');
        $method->invoke(new AccountingController(), 'manual-company.json');
        $snapshot = json_decode(Storage::disk('local')->get('backups/tenants/'.$tenantId.'/manual-company.json'), true);

        $this->assertCount(1, $snapshot['tables']['company_collection_deposits']);
        $this->assertSame('12.34', (string) $snapshot['tables']['company_collection_deposits'][0]['amount']);
    }

    private function createAdminAndCompany(): array
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Settlement tenant', 'status' => true]);
        $admin = $this->createUser($tenantId, 'admin', true);
        foreach (['view', 'create'] as $action) {
            $admin->givePermissionTo(Permission::findOrCreate(
                SystemPermissions::name('companies', $action),
                'web',
            ));
        }
        $companyId = DB::table('companies')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Settlement company',
            'status' => true,
        ]);
        $regionName = 'Settlement region';
        DB::table('regions')->insert([
            'tenant_id' => $tenantId,
            'name' => $regionName,
            'is_active' => true,
        ]);
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'acc_no' => '1101',
            'name' => 'الصندوق',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$admin, $tenantId, $companyId, $regionName];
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

    private function seedReceivableBalance(int $tenantId, int $companyId, string $debit, string $credit = '0.00'): void
    {
        $accountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => 'COM-'.$companyId,
            'name' => 'Company receivable',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => 'SOURCE-'.$companyId,
            'entry_date' => '2026-11-30',
            'region' => 'Settlement region',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => 0,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $accountId,
                'debit' => 0,
                'credit' => $credit,
            ],
        ]);
    }

    private function transferPayload(int $companyId, string $region, string $amount): array
    {
        return [
            'company_id' => $companyId,
            'amount' => $amount,
            'deposit_date' => '2026-11-30',
            'region' => $region,
            'notes' => 'Feature test transfer',
            'request_key' => (string) \Illuminate\Support\Str::uuid(),
        ];
    }

    private function setUpPermissionTables(): void
    {
        Schema::create('permissions', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->index(['model_id', 'model_type']);
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->index(['model_id', 'model_type']);
            $table->primary(['role_id', 'model_id', 'model_type']);
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });
    }
}
