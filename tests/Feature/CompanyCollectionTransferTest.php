<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\OperationAssignmentController;
use App\Models\User;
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
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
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
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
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
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->unsignedBigInteger('source_account_id')->nullable();
            $table->unsignedBigInteger('destination_account_id')->nullable();
            $table->string('reference_number', 120)->nullable();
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
            $table->string('code')->unique();
            $table->string('symbol')->nullable();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->decimal('amount_refunded', 10, 2)->default(0);
            $table->string('status', 30)->default('pending');
        });
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('payment_id');
            $table->decimal('amount', 10, 2);
            $table->string('status', 30)->default('pending');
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
            $table->unsignedBigInteger('region_id')->nullable();
            $table->string('name');
            $table->string('ownership_type');
            $table->unsignedBigInteger('revenue_account_id')->nullable();
        });
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id')->nullable();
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
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->string('custom_hotel_name')->nullable();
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
            'payment_refunds', 'payments', 'operations', 'boats', 'vehicles', 'staff_region_assignments', 'operation_assignments',
            'trips_hotels', 'hotels', 'trips', 'currencies', 'audit_log', 'settings',
            'employee_custody_deposits', 'company_collection_deposits', 'journal_lines',
            'journal_entries', 'accounts', 'regions', 'customers', 'companies', 'users', 'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_general_collection_debits_selected_cashbox_credits_1201_and_is_idempotent(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '100.00', '25.00');
        $revenueCredits = DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.tenant_id', $tenantId)
            ->where('accounts.acc_no', '4101')
            ->sum('journal_lines.credit');
        $comOpeningBalance = DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', 'COM-'.$companyId)
            ->value('opening_balance');
        $comLineCount = DB::table('journal_lines')
            ->where('account_id', DB::table('accounts')->where('acc_no', 'COM-'.$companyId)->value('id'))
            ->count();
        $payload = $this->transferPayload($companyId, $regionName, '30.25');

        $this->actingAs($admin, 'admin')
            ->post(route('accounting.company-statements.transfer'), $payload)
            ->assertRedirect(route('accounting.company-statements', ['company_id' => $companyId]));
        $this->post(route('accounting.company-statements.transfer'), $payload)
            ->assertRedirect(route('accounting.company-statements', ['company_id' => $companyId]));

        $deposit = DB::table('company_collection_deposits')->where('request_key', $payload['request_key'])->first();
        $this->assertSame('30.25', (string) $deposit->amount);
        $this->assertSame(2, DB::table('company_collection_deposits')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'like', 'COMPANY-COLLECTION-%')->count());

        $entryId = (int) $deposit->journal_entry_id;
        $lines = DB::table('journal_lines')->where('entry_id', $entryId)->get();
        $this->assertCount(2, $lines);
        $this->assertSame('30.25', (string) $lines->sum('debit'));
        $this->assertSame('30.25', (string) $lines->sum('credit'));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $entryId)->value('status'));
        TenantContext::initialize($tenantId);
        $receivableId = (int) DB::table('accounts')->where('acc_no', '1201')->value('id');
        $cashboxId = (int) DB::table('accounts')->where('acc_no', '1101')->value('id');
        $this->assertSame(1, $lines->where('account_id', $cashboxId)->where('debit', '30.25')->count());
        $this->assertSame(1, $lines->where('account_id', $receivableId)->where('credit', '30.25')->count());
        $this->assertSame(0, $lines->where('account_id', DB::table('accounts')->where('acc_no', 'COM-'.$companyId)->value('id'))->count());
        $balance = app(\App\Services\CompanyCollectionBalanceService::class)->forCompany($companyId);
        $this->assertSame('100.00', $balance['opening_balance']);
        $this->assertSame('55.25', $balance['previous_collections']);
        $this->assertSame('44.75', $balance['remaining_balance']);
        $this->assertSame(1, DB::table('audit_log')->where('action', 'تسجيل تحصيل عام من شركة')->count());
        $this->get(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertOk()
            ->assertSee('44.75')
            ->assertSee('55.25')
            ->assertSee('REF-1')
            ->assertSee('1101');
        $this->assertSame((string) $revenueCredits, (string) DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.tenant_id', $tenantId)
            ->where('accounts.acc_no', '4101')
            ->sum('journal_lines.credit'));
        $this->assertSame((string) $comOpeningBalance, (string) DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', 'COM-'.$companyId)
            ->value('opening_balance'));
        $this->assertSame($comLineCount, DB::table('journal_lines')
            ->where('account_id', DB::table('accounts')->where('acc_no', 'COM-'.$companyId)->value('id'))
            ->count());
        foreach (['update', 'delete'] as $action) {
            $admin->givePermissionTo(Permission::findOrCreate(
                SystemPermissions::name('journal', $action),
                'web',
            ));
        }
        $this->actingAs($admin, 'admin')
            ->postJson('/api/journal/'.$entryId.'/unpost')
            ->assertUnprocessable();
        $this->deleteJson('/api/journal/'.$entryId)->assertBadRequest();
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $entryId)->value('status'));
    }

    public function test_overdraw_and_unmarked_cashbox_leave_no_partial_records(): void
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

        DB::table('accounts')->where('acc_no', '1101')->update(['is_cashbox' => false]);
        $payload['amount'] = '5.00';
        $payload['request_key'] = (string) \Illuminate\Support\Str::uuid();
        $this->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $payload)
            ->assertSessionHasErrors('destination_account_id');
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
        $payload = $this->transferPayload($companyId, $regionName, '5.00');
        $payload['company_id'] = $otherCompanyId;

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

    public function test_cancelled_unposted_refunded_and_non_egp_bookings_are_excluded(): void
    {
        [, $tenantId, $companyId] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '20.00');
        $usdId = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);

        $this->addBookingWithLedger($tenantId, $companyId, '30.00', 'cancelled', 'cancelled');
        $this->addBookingWithLedger($tenantId, $companyId, '40.00', 'confirmed', 'complete', 'posted', false);
        $this->addBookingWithLedger($tenantId, $companyId, '50.00', 'confirmed', 'complete', 'draft');
        $this->addBookingWithLedger($tenantId, $companyId, '60.00', 'confirmed', 'complete', 'posted', true, 'refunded');
        $partialRefundId = $this->addBookingWithLedger($tenantId, $companyId, '70.00', 'confirmed');
        $paymentId = DB::table('payments')->insertGetId([
            'tenant_id' => $tenantId,
            'operation_id' => $partialRefundId,
            'amount_refunded' => '10.00',
            'status' => 'partially_refunded',
        ]);
        DB::table('payment_refunds')->insert([
            'tenant_id' => $tenantId,
            'payment_id' => $paymentId,
            'amount' => '10.00',
            'status' => 'pending',
        ]);
        $this->addBookingWithLedger($tenantId, $companyId, '80.00', 'confirmed', 'complete', 'posted', true, 'unpaid', $usdId);

        TenantContext::initialize($tenantId);
        $summary = app(\App\Services\CompanyCollectionBalanceService::class)->forCompany($companyId);

        $this->assertSame('20.00', $summary['opening_balance']);
        $this->assertSame(1, $summary['exclusions']['cancelled']);
        $this->assertSame(2, $summary['exclusions']['unposted']);
        $this->assertSame(2, $summary['exclusions']['refunded_or_refund_pending']);
        $this->assertSame(0, $summary['exclusions']['unsupported_currency']);
    }

    public function test_posted_pending_and_partial_foreign_bookings_are_grouped_by_currency(): void
    {
        [, $tenantId, $companyId] = $this->createAdminAndCompany();
        DB::table('currencies')->insert(['code' => 'EGP', 'symbol' => 'ج.م']);
        $eurId = DB::table('currencies')->insertGetId(['code' => 'EUR', 'symbol' => '€']);
        $usdId = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);
        foreach ([['acc_no' => '1201', 'name' => 'العملاء', 'type' => 'أصول'], ['acc_no' => '4101', 'name' => 'إيرادات', 'type' => 'إيرادات']] as $account) {
            DB::table('accounts')->insert([
                'tenant_id' => $tenantId,
                'acc_no' => $account['acc_no'],
                'name' => $account['name'],
                'type' => $account['type'],
                'opening_balance' => 0,
                'budget' => 0,
                'is_cashbox' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $receivableId = (int) DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '1201')
            ->value('id');
        $revenueId = (int) DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('acc_no', '4101')
            ->value('id');

        foreach ([[
            'booking_id' => 'EUR-PENDING',
            'currency_id' => $eurId,
            'booking_status' => 'pending',
            'status_payment' => 'unpaid',
            'amount_total' => '10.00',
            'amount_paid' => '0.00',
            'amount_remaining' => '10.00',
            'totalamount' => '500.00',
        ], [
            'booking_id' => 'USD-PARTIAL',
            'currency_id' => $usdId,
            'booking_status' => 'confirmed',
            'status_payment' => 'partial',
            'amount_total' => '20.00',
            'amount_paid' => '5.00',
            'amount_remaining' => '15.00',
            'totalamount' => '1040.00',
        ]] as $booking) {
            $operationId = DB::table('operations')->insertGetId([
                'tenant_id' => $tenantId,
                'booking_id' => $booking['booking_id'],
                'id_company' => $companyId,
                'id_currency' => $booking['currency_id'],
                'trip_date' => '2026-11-30',
                'status' => 'complete',
                'booking_status' => $booking['booking_status'],
                'status_payment' => $booking['status_payment'],
                'amount_total' => $booking['amount_total'],
                'amount_paid' => $booking['amount_paid'],
                'amount_remaining' => $booking['amount_remaining'],
                'totalamount' => $booking['totalamount'],
                'adults' => 1,
                'children' => 0,
                'infants' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $entryId = DB::table('journal_entries')->insertGetId([
                'tenant_id' => $tenantId,
                'movement_no' => 'OPS-'.$operationId,
                'entry_date' => '2026-11-30',
                'description' => 'Foreign booking',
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
                    'account_id' => $receivableId,
                    'debit' => $booking['totalamount'],
                    'credit' => 0,
                ],
                [
                    'tenant_id' => $tenantId,
                    'entry_id' => $entryId,
                    'account_id' => $revenueId,
                    'debit' => 0,
                    'credit' => $booking['totalamount'],
                ],
            ]);
            DB::table('operations')->where('id', $operationId)->update(['accounting_entry_id' => $entryId]);
        }

        TenantContext::initialize($tenantId);
        $summary = app(\App\Services\CompanyCollectionBalanceService::class)->forCompany($companyId);
        $balances = collect($summary['currency_balances'])->keyBy('currency_code');

        $this->assertSame('500.00', $balances['EUR']['egp_equivalent']);
        $this->assertSame('780.00', $balances['USD']['egp_equivalent']);
        $this->assertSame('1280.00', $summary['opening_balance']);
        $this->assertSame(2, $summary['eligible_bookings']);
    }

    public function test_non_egp_posting_cannot_be_collected_as_egp(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '0.00');
        $usdId = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);
        $this->addBookingWithLedger($tenantId, $companyId, '80.00', 'confirmed', 'complete', 'posted', true, 'unpaid', $usdId);

        $this->actingAs($admin, 'admin')
            ->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $this->transferPayload($companyId, $regionName, '1.00'))
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, DB::table('company_collection_deposits')->count());
    }

    public function test_distinct_requests_recheck_balance_and_cannot_overcollect(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '10.00');
        $first = $this->transferPayload($companyId, $regionName, '6.00');
        $this->actingAs($admin, 'admin')
            ->post(route('accounting.company-statements.transfer'), $first)
            ->assertRedirect(route('accounting.company-statements', ['company_id' => $companyId]));

        $second = $this->transferPayload($companyId, $regionName, '6.00');
        $this->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $second)
            ->assertSessionHasErrors('amount');

        $this->assertSame(1, DB::table('company_collection_deposits')->where('request_key', $first['request_key'])->count());
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', 'like', 'COMPANY-COLLECTION-%')->count());
        TenantContext::initialize($tenantId);
        $this->assertSame('4.00', app(\App\Services\CompanyCollectionBalanceService::class)
            ->forCompany($companyId)['remaining_balance']);
    }

    public function test_unattributed_1201_credit_blocks_collection_instead_of_guessing(): void
    {
        [$admin, $tenantId, $companyId, $regionName] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '10.00');
        $receivableId = (int) DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1201')->value('id');
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => 'UNATTRIBUTED-CREDIT',
            'entry_date' => '2026-11-30',
            'region' => 'General',
            'status' => 'posted',
            'entry_type' => 'تسوية',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            ['tenant_id' => $tenantId, 'entry_id' => $entryId, 'account_id' => $receivableId, 'debit' => 0, 'credit' => '1.00'],
            ['tenant_id' => $tenantId, 'entry_id' => $entryId, 'account_id' => $receivableId, 'debit' => '1.00', 'credit' => 0],
        ]);

        $this->actingAs($admin, 'admin')
            ->from(route('accounting.company-statements', ['company_id' => $companyId]))
            ->post(route('accounting.company-statements.transfer'), $this->transferPayload($companyId, $regionName, '1.00'))
            ->assertSessionHasErrors('amount');
        $this->assertSame(0, DB::table('company_collection_deposits')->where('source_account_id', $receivableId)->count());
    }

    public function test_foreign_currency_collection_credit_is_attributed_to_collection(): void
    {
        [$admin, $tenantId, $companyId] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '10.00');
        $usdId = DB::table('currencies')->insertGetId(['code' => 'USD', 'symbol' => '$']);
        $receivableId = (int) DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1201')->value('id');
        $cashboxId = (int) DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1101')->value('id');
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => 'FOREIGN-COMPANY-COLLECTION',
            'entry_date' => '2026-11-30',
            'region' => 'Settlement region',
            'status' => 'posted',
            'entry_type' => 'تسوية',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            ['tenant_id' => $tenantId, 'entry_id' => $entryId, 'account_id' => $cashboxId, 'debit' => '5.00', 'credit' => 0],
            ['tenant_id' => $tenantId, 'entry_id' => $entryId, 'account_id' => $receivableId, 'debit' => 0, 'credit' => '5.00'],
        ]);
        DB::table('company_collection_deposits')->insert([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'amount' => '1.00',
            'deposit_date' => '2026-11-30',
            'region' => 'Settlement region',
            'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'journal_entry_id' => $entryId,
            'currency_id' => $usdId,
            'source_account_id' => $receivableId,
            'destination_account_id' => $cashboxId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        TenantContext::initialize($tenantId);
        $balance = app(\App\Services\CompanyCollectionBalanceService::class)->forCompany($companyId);

        $this->assertFalse($balance['reconciliation_blocked']);
        $this->assertSame('0.00', $balance['unattributed_1201_credits']);
        $this->assertSame('5.00', $balance['previous_collections']);
    }

    public function test_company_collection_exposes_standard_four_currencies(): void
    {
        [$admin, $tenantId, $companyId] = $this->createAdminAndCompany();
        $this->seedReceivableBalance($tenantId, $companyId, '10.00');
        foreach ([
            'EGP' => 'ج.م',
            'EUR' => '€',
            'GBP' => '£',
            'USD' => '$',
        ] as $code => $symbol) {
            if (! DB::table('currencies')->where('code', $code)->exists()) {
                DB::table('currencies')->insert(['code' => $code, 'symbol' => $symbol]);
            }
        }

        TenantContext::initialize($tenantId);
        $this->actingAs($admin, 'admin')
            ->get(route('accounting.company-statements', ['company_id' => $companyId]))
            ->assertOk()
            ->assertViewHas('collectionCurrencies', function ($currencies): bool {
                return $currencies->pluck('code')->sort()->values()->all()
                    === collect(['EGP', 'EUR', 'GBP', 'USD'])->sort()->values()->all();
            })
            ->assertSee('EGP')
            ->assertSee('EUR')
            ->assertSee('GBP')
            ->assertSee('USD');
    }

    public function test_new_egp_company_operation_posting_uses_booking_creators_custody_for_paid_amount(): void
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Posting tenant', 'status' => true]);
        $staff = $this->createUser($tenantId, 'staff', false);
        $postingStaff = $this->createUser($tenantId, 'staff', false);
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
        DB::table('staff_region_assignments')->insert([
            'user_id' => $postingStaff->id,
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
            'region_id' => $regionId,
            'name' => 'Internal boat',
            'ownership_type' => 'internal',
        ]);
        $operationId = DB::table('operations')->insertGetId([
            'tenant_id' => $tenantId,
            'booking_id' => 'EGP-COMPANY-1',
            'id_trip' => $tripId,
            'id_company' => $companyId,
            'trip_hotel_id' => null,
            'custom_hotel_name' => 'Manual company hotel',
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
        $this->actingAs($postingStaff, 'staff');
        Auth::shouldUse('staff');
        $response = (new OperationAssignmentController())->postToAccounting(
            Request::create('/operation-assignments/post-to-accounting', 'POST', [
                'operation_ids' => [$operationId],
                'region' => 'Posting region',
            ]),
            app(OperationRevenueAccountService::class),
            app(EmployeeCustodyService::class),
        );
        $this->assertSame(302, $response->getStatusCode());

        $entryId = (int) DB::table('operations')->where('id', $operationId)->value('accounting_entry_id');
        $creatorCustodyId = (int) DB::table('accounts')->where('acc_no', 'EMP-'.$staff->id)->value('id');
        $lines = DB::table('journal_lines')->where('entry_id', $entryId)->get();
        $this->assertSame(1, $lines->where('account_id', $creatorCustodyId)->count());
        $this->assertEquals(40.00, (float) $lines->firstWhere('account_id', $creatorCustodyId)->debit);
        $this->assertSame(0, DB::table('accounts')->where('acc_no', 'COM-'.$companyId)->count());
        $this->assertSame(0, DB::table('accounts')->where('acc_no', 'EMP-'.$postingStaff->id)->count());
        $this->assertSame(0, $lines->where('account_id', DB::table('accounts')->where('name', 'الصندوق')->value('id'))->count());
        $this->assertEquals(100.00, (float) $lines->sum('debit'));
        $this->assertEquals(100.00, (float) $lines->sum('credit'));
        $this->assertEquals(60.00, (float) $lines->firstWhere(
            'account_id',
            DB::table('accounts')->where('acc_no', '1201')->value('id'),
        )->debit);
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

    public function test_schema_reconciliation_adopts_legacy_table_without_losing_rows_and_is_repeatable(): void
    {
        [, $tenantId, $companyId] = $this->createAdminAndCompany();
        Schema::drop('company_collection_deposits');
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
        });
        DB::table('company_collection_deposits')->insert([
            'tenant_id' => $tenantId,
            'company_id' => $companyId,
            'amount' => '12.34',
            'deposit_date' => '2026-11-30',
            'region' => 'Legacy',
            'request_key' => 'legacy-row',
            'notes' => 'Preserved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn(['is_cashbox', 'is_active']);
        });

        $createMigration = require base_path('database/migrations/2026_11_30_000001_create_company_collection_deposits_table.php');
        $additiveMigration = require base_path('database/migrations/2026_11_30_000003_add_company_collection_and_account_designations.php');
        $createMigration->up();
        $additiveMigration->up();
        $additiveMigration->up();

        $preserved = DB::table('company_collection_deposits')->first();
        $this->assertSame('12.34', (string) $preserved->amount);
        $this->assertSame('Preserved', $preserved->notes);
        $this->assertTrue(Schema::hasColumn('company_collection_deposits', 'currency_id'));
        $this->assertTrue(Schema::hasColumn('company_collection_deposits', 'source_account_id'));
        $this->assertTrue(Schema::hasColumn('company_collection_deposits', 'destination_account_id'));
        $this->assertTrue(Schema::hasColumn('company_collection_deposits', 'reference_number'));
        $this->assertFalse((bool) DB::table('accounts')->where('acc_no', '1101')->value('is_cashbox'));
        $this->assertTrue((bool) DB::table('accounts')->where('acc_no', '1101')->value('is_active'));
        $this->assertSame(1, DB::table('company_collection_deposits')->count());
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
            'is_cashbox' => true,
            'is_active' => true,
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
        $receivableId = DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1201')->value('id');
        if (! $receivableId) {
            $receivableId = DB::table('accounts')->insertGetId([
                'tenant_id' => $tenantId,
                'acc_no' => '1201',
                'name' => 'العملاء (المدينون)',
                'type' => 'أصول',
                'opening_balance' => 0,
                'budget' => 0,
                'is_cashbox' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $cashboxId = (int) DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1101')->value('id');
        $revenueId = DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '4101')->value('id');
        if (! $revenueId) {
            $revenueId = DB::table('accounts')->insertGetId([
                'tenant_id' => $tenantId,
                'acc_no' => '4101',
                'name' => 'Booking revenue',
                'type' => 'إيرادات',
                'opening_balance' => 0,
                'budget' => 0,
                'is_cashbox' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        if (! DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', 'COM-'.$companyId)->exists()) {
            DB::table('accounts')->insert([
                'tenant_id' => $tenantId,
                'acc_no' => 'COM-'.$companyId,
                'name' => 'Historical company account',
                'type' => 'أصول',
                'opening_balance' => '23.00',
                'budget' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $currencyId = DB::table('currencies')->where('code', 'EGP')->value('id');
        if (! $currencyId) {
            $currencyId = DB::table('currencies')->insertGetId(['code' => 'EGP', 'symbol' => 'ج.م']);
        }
        $operationId = DB::table('operations')->insertGetId([
            'tenant_id' => $tenantId,
            'booking_id' => 'SOURCE-'.$companyId,
            'id_company' => $companyId,
            'id_currency' => $currencyId,
            'trip_date' => '2026-11-30',
            'status' => 'complete',
            'booking_status' => 'confirmed',
            'status_payment' => 'unpaid',
            'amount_total' => $debit,
            'amount_paid' => 0,
            'amount_remaining' => $debit,
            'totalamount' => $debit,
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => 'OPS-'.$operationId,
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
                'account_id' => $receivableId,
                'debit' => $debit,
                'credit' => 0,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $revenueId,
                'debit' => 0,
                'credit' => $debit,
            ],
        ]);
        DB::table('operations')->where('id', $operationId)->update(['accounting_entry_id' => $entryId]);

        if ((int) round((float) $credit * 100) > 0) {
            $creditAmount = number_format((int) round((float) $credit * 100) / 100, 2, '.', '');
            $collectionEntryId = DB::table('journal_entries')->insertGetId([
                'tenant_id' => $tenantId,
                'movement_no' => 'LEGACY-COMPANY-COLLECTION-'.$companyId,
                'entry_date' => '2026-11-30',
                'region' => 'Settlement region',
                'status' => 'posted',
                'entry_type' => 'تسوية',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('journal_lines')->insert([
                [
                    'tenant_id' => $tenantId,
                    'entry_id' => $collectionEntryId,
                    'account_id' => $cashboxId,
                    'debit' => $creditAmount,
                    'credit' => 0,
                ],
                [
                    'tenant_id' => $tenantId,
                    'entry_id' => $collectionEntryId,
                    'account_id' => $receivableId,
                    'debit' => 0,
                    'credit' => $creditAmount,
                ],
            ]);
            DB::table('company_collection_deposits')->insert([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'amount' => $creditAmount,
                'deposit_date' => '2026-11-30',
                'region' => 'Settlement region',
                'request_key' => (string) \Illuminate\Support\Str::uuid(),
                'journal_entry_id' => $collectionEntryId,
                'currency_id' => $currencyId,
                'source_account_id' => $receivableId,
                'destination_account_id' => $cashboxId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function addBookingWithLedger(
        int $tenantId,
        int $companyId,
        string $amount,
        string $bookingStatus = 'confirmed',
        string $operationStatus = 'complete',
        string $entryStatus = 'posted',
        bool $postJournal = true,
        string $paymentStatus = 'unpaid',
        ?int $currencyId = null,
    ): int {
        $currencyId ??= (int) DB::table('currencies')->where('code', 'EGP')->value('id');
        $receivableId = (int) DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1201')->value('id');
        $revenueId = (int) DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '4101')->value('id');
        $operationId = DB::table('operations')->insertGetId([
            'tenant_id' => $tenantId,
            'booking_id' => 'ADDITIONAL-'.\Illuminate\Support\Str::uuid(),
            'id_company' => $companyId,
            'id_currency' => $currencyId,
            'trip_date' => '2026-11-30',
            'status' => $operationStatus,
            'booking_status' => $bookingStatus,
            'status_payment' => $paymentStatus,
            'amount_total' => $amount,
            'amount_paid' => 0,
            'amount_remaining' => 0,
            'totalamount' => $amount,
            'adults' => 1,
            'children' => 0,
            'infants' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (! $postJournal) {
            return (int) $operationId;
        }

        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => 'OPS-'.$operationId,
            'entry_date' => '2026-11-30',
            'region' => 'Settlement region',
            'status' => $entryStatus,
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            ['tenant_id' => $tenantId, 'entry_id' => $entryId, 'account_id' => $receivableId, 'debit' => $amount, 'credit' => 0],
            ['tenant_id' => $tenantId, 'entry_id' => $entryId, 'account_id' => $revenueId, 'debit' => 0, 'credit' => $amount],
        ]);
        DB::table('operations')->where('id', $operationId)->update(['accounting_entry_id' => $entryId]);

        return (int) $operationId;
    }

    private function transferPayload(int $companyId, string $region, string $amount): array
    {
        $tenantId = (int) DB::table('companies')->where('id', $companyId)->value('tenant_id');
        $userId = (int) DB::table('users')->where('tenant_id', $tenantId)->where('role', 'admin')->value('id');

        return [
            'company_id' => $companyId,
            'company_token' => hash_hmac('sha256', "{$tenantId}:{$userId}:{$companyId}", (string) config('app.key')),
            'amount' => $amount,
            'destination_account_id' => DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '1101')->value('id'),
            'deposit_date' => '2026-11-30',
            'reference_number' => 'REF-1',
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
