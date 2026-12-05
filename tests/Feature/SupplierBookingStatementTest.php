<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SupplierBookingStatementController;
use App\Http\Controllers\Admin\SupplierBalanceController;
use App\Models\User;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class SupplierBookingStatementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();

        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('name');
            $table->boolean('status');
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->boolean('is_active');
            $table->boolean('is_cashbox');
            $table->boolean('is_supplier_account');
            $table->boolean('is_supplier_payables_parent');
            $table->unsignedBigInteger('parent_account_id')->nullable();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active');
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('accounting_entry_id')->nullable();
            $table->unsignedBigInteger('id_trip');
            $table->string('booking_id');
            $table->date('trip_date');
            $table->unsignedInteger('adults')->default(0);
            $table->unsignedInteger('children')->default(0);
            $table->unsignedInteger('infants')->default(0);
            $table->string('status')->default('complete');
        });
        Schema::create('boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('ownership_type');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('ownership_type');
            $table->string('name');
            $table->string('code')->nullable();
        });
        Schema::create('operation_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->string('type');
            $table->unsignedBigInteger('resource_id');
            $table->date('assign_date');
            $table->string('status')->default('active');
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no');
            $table->date('entry_date');
            $table->string('status');
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
        });
        Schema::create('supplier_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->string('transaction_type');
            $table->unsignedBigInteger('reversal_of_id')->nullable();
            $table->unsignedBigInteger('counterpart_account_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('source_operation_id')->nullable();
            $table->unsignedBigInteger('source_assignment_id')->nullable();
            $table->unsignedBigInteger('operation_journal_entry_id')->nullable();
            $table->string('operation_reference')->nullable();
            $table->string('resource_type')->nullable();
            $table->string('resource_name_snapshot')->nullable();
            $table->string('resource_code_snapshot')->nullable();
            $table->string('cost_mode')->nullable();
            $table->unsignedInteger('participant_count')->nullable();
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('total_cost', 15, 2)->nullable();
        });
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach (['supplier_transactions', 'journal_lines', 'journal_entries', 'operation_assignments', 'vehicles', 'boats', 'operations', 'trips', 'regions', 'users', 'accounts', 'suppliers'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_payment_history_is_not_rendered_when_supplier_payment_panel_is_unavailable(): void
    {
        TenantContext::initialize(1);
        DB::table('suppliers')->insert([
            'id' => 1,
            'tenant_id' => 1,
            'account_id' => null,
            'name' => 'Supplier One',
            'status' => true,
        ]);
        $user = (object) [
            'role' => 'admin',
            'username' => 'admin',
            'email' => 'admin@example.test',
            'name' => 'Admin',
            'tenant' => null,
            'permissions' => collect(),
        ];
        $request = Request::create('/operation-resources/suppliers/booking-statements', 'GET', ['supplier_id' => 1]);
        $request->setUserResolver(static fn () => $user);
        $this->app['request']->query->replace($request->query->all());

        $view = app(SupplierBookingStatementController::class)->index($request, app(SupplierAccountingService::class));
        $html = $view->render();

        $this->assertFalse($view->getData()['paymentPanelReady']);
        $this->assertStringNotContainsString('supplier-payment-history-title', $html);
    }

    public function test_report_includes_only_posted_operation_costs_not_reversed_or_cross_tenant_rows(): void
    {
        TenantContext::initialize(1);
        DB::table('suppliers')->insert([
            ['id' => 1, 'tenant_id' => 1, 'account_id' => 1, 'name' => 'Supplier One', 'status' => true],
        ]);
        DB::table('accounts')->insert([
            [
                'id' => 1,
                'tenant_id' => 1,
                'acc_no' => '2101-01',
                'name' => 'Supplier One',
                'type' => 'خصوم',
                'is_active' => true,
                'is_cashbox' => false,
                'is_supplier_account' => true,
                'is_supplier_payables_parent' => false,
                'parent_account_id' => null,
            ],
            [
                'id' => 2,
                'tenant_id' => 1,
                'acc_no' => '2101',
                'name' => 'الموردون (الدائنون)',
                'type' => 'خصوم',
                'is_active' => true,
                'is_cashbox' => false,
                'is_supplier_account' => false,
                'is_supplier_payables_parent' => false,
                'parent_account_id' => null,
            ],
        ]);
        DB::table('accounts')->where('id', 1)->update(['parent_account_id' => 2]);
        DB::table('trips')->insert([
            ['id' => 1, 'tenant_id' => 1, 'name' => 'Trip One'],
            ['id' => 2, 'tenant_id' => 2, 'name' => 'Foreign Trip'],
        ]);
        DB::table('operations')->insert([
            ['id' => 1, 'tenant_id' => 1, 'accounting_entry_id' => 10, 'id_trip' => 1, 'booking_id' => 'B-1', 'trip_date' => '2026-12-01', 'adults' => 2, 'children' => 1, 'infants' => 0],
            ['id' => 2, 'tenant_id' => 2, 'accounting_entry_id' => 11, 'id_trip' => 2, 'booking_id' => 'B-2', 'trip_date' => '2026-12-02', 'adults' => 1, 'children' => 0, 'infants' => 0],
        ]);
        DB::table('journal_entries')->insert([
            ['id' => 10, 'tenant_id' => 1, 'movement_no' => 'OPS-1', 'entry_date' => '2026-12-01', 'status' => 'posted'],
            ['id' => 20, 'tenant_id' => 1, 'movement_no' => 'COST-1', 'entry_date' => '2026-12-01', 'status' => 'posted'],
            ['id' => 21, 'tenant_id' => 1, 'movement_no' => 'COST-2', 'entry_date' => '2026-12-01', 'status' => 'draft'],
            ['id' => 22, 'tenant_id' => 1, 'movement_no' => 'COST-3', 'entry_date' => '2026-12-01', 'status' => 'posted'],
            ['id' => 23, 'tenant_id' => 1, 'movement_no' => 'REV-3', 'entry_date' => '2026-12-02', 'status' => 'posted'],
            ['id' => 24, 'tenant_id' => 1, 'movement_no' => 'PAY-1', 'entry_date' => '2026-12-02', 'status' => 'posted'],
            ['id' => 11, 'tenant_id' => 2, 'movement_no' => 'OPS-2', 'entry_date' => '2026-12-02', 'status' => 'posted'],
            ['id' => 30, 'tenant_id' => 2, 'movement_no' => 'COST-4', 'entry_date' => '2026-12-02', 'status' => 'posted'],
        ]);
        DB::table('journal_lines')->insert([
            ['tenant_id' => 1, 'entry_id' => 20, 'account_id' => 1, 'debit' => 0, 'credit' => 50],
            ['tenant_id' => 1, 'entry_id' => 22, 'account_id' => 1, 'debit' => 0, 'credit' => 30],
            ['tenant_id' => 1, 'entry_id' => 23, 'account_id' => 1, 'debit' => 30, 'credit' => 0],
            ['tenant_id' => 1, 'entry_id' => 24, 'account_id' => 1, 'debit' => 10, 'credit' => 0],
        ]);
        DB::table('supplier_transactions')->insert([
            $this->costRow(1, 1, 20, 'liability', 1, 100, 10, 50),
            $this->costRow(2, 1, 21, 'liability', 1, 101, 10, 80),
            $this->costRow(3, 1, 22, 'liability', 1, 102, 10, 30),
            array_replace(
                $this->costRow(4, 1, 23, 'reversal', null, null, null, null),
                ['reversal_of_id' => 3],
            ),
            $this->costRow(5, 2, 30, 'liability', 2, 103, 11, 90),
        ]);

        $request = Request::create('/operation-resources/suppliers/booking-statements', 'GET', [
            'supplier_id' => 1,
            'assigned_page' => 2,
            'cost_page' => 1,
        ]);
        $this->app['request']->query->replace($request->query->all());
        $view = app(SupplierBookingStatementController::class)->index($request, app(SupplierAccountingService::class));
        $data = $view->getData();

        $this->assertSame('admin.pages.supplier-booking-statements', $view->name());
        $this->assertSame(1, $data['bookingCount']);
        $this->assertSame(1, $data['costEntryCount']);
        $this->assertSame(50.0, $data['totalBookingCosts']);
        $this->assertSame('B-1', $data['bookingCosts']->first()->booking_id);
        $this->assertSame(2, $data['assignedBookings']->currentPage());
        $this->assertSame(1, $data['bookingCosts']->currentPage());
        $this->assertTrue($data['operationCostsAvailable']);
        $this->assertTrue($data['paymentPanelReady']);
        $this->assertSame(40.0, $data['currentPayable']);
    }

    public function test_assigned_bookings_are_visible_without_operation_cost_migration_or_journal_entries(): void
    {
        TenantContext::initialize(1);
        DB::table('suppliers')->insert([
            ['id' => 1, 'tenant_id' => 1, 'account_id' => 1, 'name' => 'Supplier One', 'status' => true],
        ]);
        DB::table('accounts')->insert([
            [
                'id' => 1, 'tenant_id' => 1, 'acc_no' => '2101-01', 'name' => 'Supplier One',
                'type' => 'خصوم', 'is_active' => true, 'is_cashbox' => false,
                'is_supplier_account' => true, 'is_supplier_payables_parent' => false,
                'parent_account_id' => 2,
            ],
            [
                'id' => 2, 'tenant_id' => 1, 'acc_no' => '2101',
                'name' => 'الموردون (الدائنون)', 'type' => 'خصوم', 'is_active' => true,
                'is_cashbox' => false, 'is_supplier_account' => false,
                'is_supplier_payables_parent' => false, 'parent_account_id' => null,
            ],
        ]);
        DB::table('trips')->insert([
            ['id' => 1, 'tenant_id' => 1, 'name' => 'Trip One'],
            ['id' => 2, 'tenant_id' => 2, 'name' => 'Foreign Trip'],
        ]);
        DB::table('operations')->insert([
            [
                'id' => 1,
                'tenant_id' => 1,
                'accounting_entry_id' => null,
                'id_trip' => 1,
                'booking_id' => 'B-UNPOSTED',
                'trip_date' => '2026-12-01',
            ],
            [
                'id' => 2,
                'tenant_id' => 2,
                'accounting_entry_id' => null,
                'id_trip' => 2,
                'booking_id' => 'B-FOREIGN',
                'trip_date' => '2026-12-02',
            ],
        ]);
        DB::table('boats')->insert([
            ['id' => 1, 'tenant_id' => 1, 'supplier_id' => 1, 'ownership_type' => 'external', 'name' => 'Boat One', 'code' => 'BT-1', 'is_active' => true],
            ['id' => 2, 'tenant_id' => 2, 'supplier_id' => 1, 'ownership_type' => 'external', 'name' => 'Foreign Boat', 'code' => 'BT-2', 'is_active' => true],
        ]);
        DB::table('operation_assignments')->insert([
            ['id' => 1, 'tenant_id' => 1, 'operation_id' => 1, 'type' => 'boat', 'resource_id' => 1, 'assign_date' => '2026-12-01', 'status' => 'active'],
            ['id' => 2, 'tenant_id' => 2, 'operation_id' => 2, 'type' => 'boat', 'resource_id' => 2, 'assign_date' => '2026-12-02', 'status' => 'active'],
        ]);
        Schema::table('supplier_transactions', function (Blueprint $table): void {
            $table->dropColumn('cost_mode');
        });

        $user = (object) [
            'role' => 'admin',
            'username' => 'admin',
            'email' => 'admin@example.test',
            'name' => 'Admin',
            'tenant' => null,
            'permissions' => collect(),
        ];
        $request = Request::create('/operation-resources/suppliers/booking-statements', 'GET', ['supplier_id' => 1]);
        $request->setUserResolver(static fn () => $user);
        $this->app['request']->query->replace($request->query->all());
        $view = app(SupplierBookingStatementController::class)->index($request, app(SupplierAccountingService::class));
        $data = $view->getData();
        $html = $view->render();

        $this->assertFalse($data['operationCostsAvailable']);
        $this->assertSame(1, $data['assignedBookingCount']);
        $this->assertSame('B-UNPOSTED', $data['assignedBookings']->first()->booking_id);
        $this->assertSame('Boat One', $data['assignedBookings']->first()->resource_name);
        $this->assertSame(
            ['B-UNPOSTED'],
            $data['assignedBookings']->pluck('booking_id')->all(),
        );
        $this->assertTrue($data['paymentPanelReady']);
        $this->assertFalse($data['operationCostsAvailable']);
        $this->assertSame(0.0, $data['currentPayable']);
        $this->assertSame(0.0, $data['totalPostedSupplierCredits']);
        $this->assertSame(0.0, $data['totalPostedSupplierDebits']);
        $this->assertStringContainsString('إجمالي المستحقات المرحلة', $html);
        $this->assertStringContainsString('المتبقي للمورد', $html);
        $this->assertNotEmpty($data['paymentRequestKey']);
    }

    public function test_payment_history_is_tenant_and_supplier_scoped_posted_and_shows_reversals_and_signed_advance(): void
    {
        TenantContext::initialize(1);
        DB::table('suppliers')->insert([
            ['id' => 1, 'tenant_id' => 1, 'account_id' => 1, 'name' => 'Supplier One', 'status' => true],
            ['id' => 2, 'tenant_id' => 1, 'account_id' => 5, 'name' => 'Supplier Two', 'status' => true],
            ['id' => 3, 'tenant_id' => 2, 'account_id' => 6, 'name' => 'Foreign Supplier', 'status' => true],
        ]);
        DB::table('accounts')->insert([
            ['id' => 1, 'tenant_id' => 1, 'acc_no' => '2101-01', 'name' => 'Supplier One', 'type' => 'خصوم', 'is_active' => true, 'is_cashbox' => false, 'is_supplier_account' => true, 'is_supplier_payables_parent' => false, 'parent_account_id' => 10],
            ['id' => 2, 'tenant_id' => 1, 'acc_no' => '1101', 'name' => 'Main cashbox', 'type' => 'أصول', 'is_active' => true, 'is_cashbox' => true, 'is_supplier_account' => false, 'is_supplier_payables_parent' => false, 'parent_account_id' => null],
            ['id' => 3, 'tenant_id' => 1, 'acc_no' => '1102', 'name' => 'Inactive cashbox', 'type' => 'أصول', 'is_active' => false, 'is_cashbox' => true, 'is_supplier_account' => false, 'is_supplier_payables_parent' => false, 'parent_account_id' => null],
            ['id' => 4, 'tenant_id' => 2, 'acc_no' => '1101', 'name' => 'Foreign cashbox', 'type' => 'أصول', 'is_active' => true, 'is_cashbox' => true, 'is_supplier_account' => false, 'is_supplier_payables_parent' => false, 'parent_account_id' => null],
            ['id' => 5, 'tenant_id' => 1, 'acc_no' => '2101-02', 'name' => 'Supplier Two', 'type' => 'خصوم', 'is_active' => true, 'is_cashbox' => false, 'is_supplier_account' => true, 'is_supplier_payables_parent' => false, 'parent_account_id' => 10],
            ['id' => 6, 'tenant_id' => 2, 'acc_no' => '2101-01', 'name' => 'Foreign Supplier', 'type' => 'خصوم', 'is_active' => true, 'is_cashbox' => false, 'is_supplier_account' => true, 'is_supplier_payables_parent' => false, 'parent_account_id' => 11],
            ['id' => 10, 'tenant_id' => 1, 'acc_no' => '2101', 'name' => 'الموردون (الدائنون)', 'type' => 'خصوم', 'is_active' => true, 'is_cashbox' => false, 'is_supplier_account' => false, 'is_supplier_payables_parent' => false, 'parent_account_id' => null],
            ['id' => 11, 'tenant_id' => 2, 'acc_no' => '2101', 'name' => 'الموردون (الدائنون)', 'type' => 'خصوم', 'is_active' => true, 'is_cashbox' => false, 'is_supplier_account' => false, 'is_supplier_payables_parent' => false, 'parent_account_id' => null],
        ]);
        DB::table('regions')->insert([
            ['tenant_id' => 1, 'name' => 'Active region', 'is_active' => true],
            ['tenant_id' => 1, 'name' => 'Inactive region', 'is_active' => false],
            ['tenant_id' => 2, 'name' => 'Foreign region', 'is_active' => true],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'tenant_id' => 1, 'name' => 'Tenant User'],
            ['id' => 2, 'tenant_id' => 2, 'name' => 'Foreign User'],
        ]);
        DB::table('journal_entries')->insert([
            ['id' => 100, 'tenant_id' => 1, 'movement_no' => 'PAY-ORIGINAL', 'entry_date' => '2026-12-01', 'status' => 'posted'],
            ['id' => 101, 'tenant_id' => 1, 'movement_no' => 'PAY-ADVANCE', 'entry_date' => '2026-12-02', 'status' => 'posted'],
            ['id' => 102, 'tenant_id' => 1, 'movement_no' => 'PAY-DRAFT', 'entry_date' => '2026-12-03', 'status' => 'draft'],
            ['id' => 103, 'tenant_id' => 1, 'movement_no' => 'PAY-REVERSAL', 'entry_date' => '2026-12-04', 'status' => 'posted'],
            ['id' => 104, 'tenant_id' => 1, 'movement_no' => 'PAY-OTHER-SUPPLIER', 'entry_date' => '2026-12-05', 'status' => 'posted'],
            ['id' => 105, 'tenant_id' => 2, 'movement_no' => 'PAY-FOREIGN', 'entry_date' => '2026-12-06', 'status' => 'posted'],
        ]);
        DB::table('journal_lines')->insert([
            ['tenant_id' => 1, 'entry_id' => 100, 'account_id' => 1, 'debit' => 100, 'credit' => 0],
            ['tenant_id' => 1, 'entry_id' => 100, 'account_id' => 2, 'debit' => 0, 'credit' => 100],
            ['tenant_id' => 1, 'entry_id' => 101, 'account_id' => 1, 'debit' => 25, 'credit' => 0],
            ['tenant_id' => 1, 'entry_id' => 101, 'account_id' => 2, 'debit' => 0, 'credit' => 25],
            ['tenant_id' => 1, 'entry_id' => 102, 'account_id' => 1, 'debit' => 500, 'credit' => 0],
            ['tenant_id' => 1, 'entry_id' => 103, 'account_id' => 1, 'debit' => 0, 'credit' => 100],
            ['tenant_id' => 1, 'entry_id' => 103, 'account_id' => 2, 'debit' => 100, 'credit' => 0],
            ['tenant_id' => 1, 'entry_id' => 104, 'account_id' => 5, 'debit' => 40, 'credit' => 0],
            ['tenant_id' => 2, 'entry_id' => 105, 'account_id' => 6, 'debit' => 75, 'credit' => 0],
        ]);
        DB::table('supplier_transactions')->insert([
            ['id' => 1, 'tenant_id' => 1, 'supplier_id' => 1, 'journal_entry_id' => 100, 'transaction_type' => 'payment', 'reversal_of_id' => null, 'counterpart_account_id' => 2, 'created_by' => 1, 'reference_number' => 'R-100', 'notes' => 'Original payment'],
            ['id' => 2, 'tenant_id' => 1, 'supplier_id' => 1, 'journal_entry_id' => 101, 'transaction_type' => 'payment', 'reversal_of_id' => null, 'counterpart_account_id' => 2, 'created_by' => 1, 'reference_number' => 'R-101', 'notes' => 'Advance payment'],
            ['id' => 3, 'tenant_id' => 1, 'supplier_id' => 1, 'journal_entry_id' => 102, 'transaction_type' => 'payment', 'reversal_of_id' => null, 'counterpart_account_id' => 2, 'created_by' => 1, 'reference_number' => null, 'notes' => null],
            ['id' => 4, 'tenant_id' => 1, 'supplier_id' => 1, 'journal_entry_id' => 103, 'transaction_type' => 'reversal', 'reversal_of_id' => 1, 'counterpart_account_id' => 2, 'created_by' => 1, 'reference_number' => null, 'notes' => null],
            ['id' => 5, 'tenant_id' => 1, 'supplier_id' => 2, 'journal_entry_id' => 104, 'transaction_type' => 'payment', 'reversal_of_id' => null, 'counterpart_account_id' => 2, 'created_by' => 1, 'reference_number' => null, 'notes' => null],
            ['id' => 6, 'tenant_id' => 2, 'supplier_id' => 1, 'journal_entry_id' => 105, 'transaction_type' => 'payment', 'reversal_of_id' => null, 'counterpart_account_id' => 4, 'created_by' => 2, 'reference_number' => null, 'notes' => null],
        ]);

        $request = Request::create('/operation-resources/suppliers/booking-statements', 'GET', [
            'supplier_id' => 1,
            'assigned_page' => 1,
        ]);
        $user = new User;
        $user->forceFill([
            'tenant_id' => 1,
            'role' => 'admin',
            'is_super_admin' => true,
        ]);
        $user->setRelation('tenant', null);
        $this->actingAs($user);
        $this->app['view']->share('errors', new ViewErrorBag);
        $request->setUserResolver(static fn () => $user);
        $this->app['request']->query->replace($request->query->all());
        $view = app(SupplierBookingStatementController::class)->index($request, app(SupplierAccountingService::class));
        $data = $view->getData();
        $html = $view->render();
        $history = $data['paymentHistory']->getCollection()->keyBy('movement_no');

        $this->assertStringContainsString(
            'action="'.route('accounting.suppliers.transactions.store', [1, 'payment']).'"',
            $html,
        );
        $paymentPanelPosition = strpos($html, 'supplier-general-payments-title');
        $accountSummaryPosition = strpos($html, 'ملخص حساب المورد');
        $assignedBookingsPosition = strpos($html, 'الحجوزات المسندة إلى موارد المورد');
        $this->assertNotFalse($paymentPanelPosition);
        $this->assertNotFalse($accountSummaryPosition);
        $this->assertNotFalse($assignedBookingsPosition);
        $this->assertTrue($paymentPanelPosition < $accountSummaryPosition);
        $this->assertTrue($paymentPanelPosition < $assignedBookingsPosition);
        $this->assertTrue($data['paymentPanelReady']);
        $this->assertNull($data['paymentReadinessMessage']);
        $this->assertSame(-25.0, $data['currentPayable']);
        $this->assertSame(100.0, $data['totalPostedSupplierCredits']);
        $this->assertSame(125.0, $data['totalPostedSupplierDebits']);
        $this->assertCount(1, $data['paymentAccounts']);
        $this->assertSame('1101', $data['paymentAccounts']->first()->acc_no);
        $this->assertSame(['Active region'], $data['paymentRegions']->all());
        $this->assertCount(2, $history);
        $this->assertSame(100.0, $history['PAY-ORIGINAL']->amount);
        $this->assertTrue($history['PAY-ORIGINAL']->is_reversed);
        $this->assertSame(25.0, $history['PAY-ADVANCE']->amount);
        $this->assertFalse($history['PAY-ADVANCE']->is_reversed);
        $this->assertSame('1101', $history['PAY-ADVANCE']->counterpart_account_number);
        $this->assertSame('Tenant User', $history['PAY-ADVANCE']->created_by_name);
        $this->assertSame('R-101', $history['PAY-ADVANCE']->reference_number);
        $this->assertSame('Advance payment', $history['PAY-ADVANCE']->notes);
        $this->assertSame(1, $data['paymentHistory']->currentPage());
        $this->assertSame(1, $data['assignedBookings']->currentPage());

        $secondPageRequest = Request::create('/operation-resources/suppliers/booking-statements', 'GET', [
            'supplier_id' => 1,
            'assigned_page' => 1,
            'payment_page' => 2,
        ]);
        $this->app['request']->query->replace($secondPageRequest->query->all());
        $secondPage = app(SupplierBookingStatementController::class)->index(
            $secondPageRequest,
            app(SupplierAccountingService::class),
        )->getData();
        $this->assertSame(2, $secondPage['paymentHistory']->currentPage());
        $this->assertSame(1, $secondPage['assignedBookings']->currentPage());
    }

    public function test_supplier_balances_dashboard_shows_migration_guidance_when_accounting_schema_is_missing(): void
    {
        TenantContext::initialize(1);
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn('is_supplier_account');
        });
        $request = Request::create('/operation-resources/suppliers/balances', 'GET');

        $view = app(SupplierBalanceController::class)->index(
            $request,
            app(SupplierAccountingService::class),
        );

        $this->assertSame('admin.pages.supplier-balances', $view->name());
        $this->assertStringContainsString('2026_12_01_000001_add_supplier_accounting.php', $view->getData()['readinessMessage']);
        $this->assertSame([], $view->getData()['rows']->all());
    }

    private function costRow(
        int $id,
        int $tenantId,
        int $journalEntryId,
        string $type,
        ?int $operationId,
        ?int $assignmentId,
        ?int $operationEntryId,
        ?float $totalCost,
    ): array {
        return [
            'id' => $id,
            'tenant_id' => $tenantId,
            'supplier_id' => 1,
            'journal_entry_id' => $journalEntryId,
            'transaction_type' => $type,
            'reversal_of_id' => null,
            'source_operation_id' => $operationId,
            'source_assignment_id' => $assignmentId,
            'operation_journal_entry_id' => $operationEntryId,
            'operation_reference' => $operationId ? 'OPS-'.$operationId : null,
            'resource_type' => $operationId ? 'boat' : null,
            'resource_name_snapshot' => $operationId ? 'Boat One' : null,
            'resource_code_snapshot' => $operationId ? 'B-1' : null,
            'cost_mode' => $operationId ? 'fixed' : null,
            'participant_count' => $operationId ? 3 : null,
            'unit_cost' => $totalCost,
            'total_cost' => $totalCost,
        ];
    }
}
