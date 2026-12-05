<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\Admin\OperationResourcesController;
use App\Http\Controllers\DailyOpsController;
use App\Http\Controllers\OperationAssignmentController;
use App\Models\User;
use App\Services\EmployeeCustodyService;
use App\Services\OperationRevenueAccountService;
use App\Services\OperationSupplierCostService;
use App\Services\SupplierAccountingService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OperationSupplierCostPostingTest extends TestCase
{
    private int $tenantId;

    private int $regionId;

    private int $staffId;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
        $this->createSchema();

        $this->tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Operation cost test',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantContext::initialize($this->tenantId);

        $this->regionId = DB::table('regions')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'North',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->staffId = User::query()->create([
            'name' => 'Posting Staff',
            'username' => 'operation-cost-staff',
            'email' => 'operation-cost-staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
            'tenant_id' => $this->tenantId,
        ])->id;
        $staff = User::query()->findOrFail($this->staffId);
        $staff->regions()->attach($this->regionId);
        Auth::guard('staff')->setUser($staff);
        Auth::guard('web')->setUser($staff);

        $this->createAccount('2101', 'الموردون (الدائنون)', 'خصوم', [
            'is_supplier_payables_parent' => true,
        ]);
        $this->createAccount('1201', 'العملاء (المدينون)', 'أصول');
        DB::table('currencies')->insert([
            'tenant_id' => $this->tenantId,
            'code' => 'EGP',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        TenantContext::clear();

        foreach ([
            'audit_log',
            'supplier_transactions',
            'journal_lines',
            'journal_entries',
            'operation_assignments',
            'driver_boats',
            'vehicles',
            'vehicle_types',
            'boats',
            'operations',
            'trips_hotels',
            'hotels',
            'trips',
            'staff_region_assignments',
            'settings',
            'currencies',
            'regions',
            'accounts',
            'suppliers',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_revenue_is_split_over_unique_boats_with_remainder_and_vehicles_get_no_revenue(): void
    {
        $operationId = $this->createOperation(100.01);
        $boatOne = $this->createBoat('Boat One', 'B-1');
        $boatTwo = $this->createBoat('Boat Two', 'B-2');
        $vehicle = $this->createVehicle('Transfer vehicle', 'V-1');

        $this->assign($operationId, 'boat', $boatOne);
        $this->assign($operationId, 'boat', $boatOne); // Duplicate assignment rows do not create a second revenue share.
        $this->assign($operationId, 'boat', $boatTwo);
        $this->assign($operationId, 'vehicle', $vehicle);

        $this->postOperations([$operationId]);

        $entryId = DB::table('journal_entries')->where('movement_no', 'OPS-'.$operationId)->value('id');
        $credits = DB::table('journal_lines')
            ->where('entry_id', $entryId)
            ->where('credit', '>', 0)
            ->orderBy('account_id')
            ->pluck('credit')
            ->map(fn ($amount): int => (int) round((float) $amount * 100))
            ->all();

        self::assertSame([5001, 5000], $credits);
        $journalTotals = DB::table('journal_lines')
            ->where('entry_id', $entryId)
            ->selectRaw('SUM(debit) as debit_total, SUM(credit) as credit_total')
            ->first();
        self::assertSame(100.01, round((float) $journalTotals->debit_total, 2));
        self::assertSame(100.01, round((float) $journalTotals->credit_total, 2));
        self::assertSame(0, DB::table('supplier_transactions')->count());
    }

    public function test_vehicle_only_operation_posts_revenue_to_its_vehicle_account_and_supplier_cost(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Vehicle-only provider']);
        $operationId = $this->createOperation(100);
        $vehicleId = $this->createVehicle('External vehicle only', 'V-ONLY', 'external', $supplier->id, 12.5);
        $assignmentId = $this->assign($operationId, 'vehicle', $vehicleId);

        $this->postOperations([$operationId]);

        $operationEntryId = $this->operationEntryId($operationId);
        $vehicleRevenueAccountId = (int) DB::table('vehicles')
            ->where('id', $vehicleId)
            ->value('revenue_account_id');
        self::assertGreaterThan(0, $vehicleRevenueAccountId);
        self::assertSame($operationEntryId, (int) DB::table('operations')
            ->where('id', $operationId)
            ->value('accounting_entry_id'));
        self::assertDatabaseHas('journal_lines', [
            'entry_id' => $operationEntryId,
            'account_id' => $vehicleRevenueAccountId,
            'debit' => 0,
            'credit' => 100,
        ]);
        $operationTotals = DB::table('journal_lines')
            ->where('entry_id', $operationEntryId)
            ->selectRaw('SUM(debit) as debit_total, SUM(credit) as credit_total')
            ->first();
        self::assertSame(100.0, round((float) $operationTotals->debit_total, 2));
        self::assertSame(100.0, round((float) $operationTotals->credit_total, 2));
        self::assertSame(1, DB::table('supplier_transactions')
            ->where('source_operation_id', $operationId)
            ->where('source_assignment_id', $assignmentId)
            ->where('resource_type', 'vehicle')
            ->where('total_cost', 12.5)
            ->count());
        self::assertSame(1, DB::table('journal_entries')
            ->where('movement_no', 'OPS-'.$operationId)
            ->where('status', 'posted')
            ->count());
        $liabilityJournalId = DB::table('supplier_transactions')
            ->where('source_assignment_id', $assignmentId)
            ->value('journal_entry_id');
        $liabilityTotals = DB::table('journal_lines')
            ->where('entry_id', $liabilityJournalId)
            ->selectRaw('SUM(debit) as debit_total, SUM(credit) as credit_total')
            ->first();
        self::assertSame(12.5, round((float) $liabilityTotals->debit_total, 2));
        self::assertSame(12.5, round((float) $liabilityTotals->credit_total, 2));
    }

    public function test_vehicle_only_revenue_is_split_over_unique_vehicles_with_remainder(): void
    {
        $operationId = $this->createOperation(100.01);
        $firstVehicleId = $this->createVehicle('First vehicle', 'V-FIRST');
        $secondVehicleId = $this->createVehicle('Second vehicle', 'V-SECOND');
        $this->assign($operationId, 'vehicle', $firstVehicleId);
        $this->assign($operationId, 'vehicle', $firstVehicleId);
        $this->assign($operationId, 'vehicle', $secondVehicleId);

        $this->postOperations([$operationId]);

        $entryId = $this->operationEntryId($operationId);
        $firstRevenueAccountId = (int) DB::table('vehicles')
            ->where('id', $firstVehicleId)
            ->value('revenue_account_id');
        $secondRevenueAccountId = (int) DB::table('vehicles')
            ->where('id', $secondVehicleId)
            ->value('revenue_account_id');
        self::assertSame(2, DB::table('journal_lines')
            ->where('entry_id', $entryId)
            ->where('credit', '>', 0)
            ->count());
        self::assertDatabaseHas('journal_lines', [
            'entry_id' => $entryId,
            'account_id' => $firstRevenueAccountId,
            'debit' => 0,
            'credit' => 50.01,
        ]);
        self::assertDatabaseHas('journal_lines', [
            'entry_id' => $entryId,
            'account_id' => $secondRevenueAccountId,
            'debit' => 0,
            'credit' => 50.00,
        ]);
        $journalTotals = DB::table('journal_lines')
            ->where('entry_id', $entryId)
            ->selectRaw('SUM(debit) as debit_total, SUM(credit) as credit_total')
            ->first();
        self::assertSame(100.01, round((float) $journalTotals->debit_total, 2));
        self::assertSame(100.01, round((float) $journalTotals->credit_total, 2));
    }

    public function test_vehicle_posting_rejects_cross_region_and_foreign_tenant_assignments(): void
    {
        $operationId = $this->createOperation(100);
        $vehicleId = $this->createVehicle('Regional vehicle', 'V-REGION');
        $this->assign($operationId, 'vehicle', $vehicleId);
        $otherRegionId = DB::table('regions')->insertGetId([
            'tenant_id' => $this->tenantId,
            'name' => 'Other region',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('vehicles')->where('id', $vehicleId)->update(['region_id' => $otherRegionId]);
        try {
            $this->postOperations([$operationId]);
            self::fail('A vehicle outside the operation region must not be posted.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('operation_ids', $exception->errors());
        }

        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertNull(DB::table('operations')->where('id', $operationId)->value('accounting_entry_id'));

        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Foreign tenant',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('vehicles')->where('id', $vehicleId)->update([
            'region_id' => $this->regionId,
            'tenant_id' => $otherTenantId,
        ]);
        try {
            $this->postOperations([$operationId]);
            self::fail('A vehicle belonging to another tenant must not be posted.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('operation_ids', $exception->errors());
        }

        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('supplier_transactions')->count());
        self::assertNull(DB::table('operations')->where('id', $operationId)->value('accounting_entry_id'));
    }

    public function test_fixed_and_per_participant_costs_include_infants_and_skip_internal_resources(): void
    {
        $supplierAccounting = app(SupplierAccountingService::class);
        $boatSupplier = $supplierAccounting->createSupplier(['name' => 'Boat provider']);
        $vehicleSupplier = $supplierAccounting->createSupplier(['name' => 'Vehicle provider']);
        $operationId = $this->createOperation(100, adults: 2, children: 1, infants: 2);
        $this->createAccount('5201', 'Existing operating expense', 'مصروفات');

        $externalBoat = $this->createBoat('External boat', 'EXT-B', 'external', $boatSupplier->id, 10, 'fixed');
        $externalVehicle = $this->createVehicle('External van', 'EXT-V', 'external', $vehicleSupplier->id, 2.5, 'per_participant');
        $internalBoat = $this->createBoat('Internal boat', 'INT-B');
        $boatAssignmentId = $this->assign($operationId, 'boat', $externalBoat);
        $vehicleAssignmentId = $this->assign($operationId, 'vehicle', $externalVehicle);
        $this->assign($operationId, 'boat', $internalBoat);

        self::assertSame(0, DB::table('accounts')->whereIn('name', [
            'مصروف تشغيل المراكب الخارجية',
            'مصروف تشغيل السيارات الخارجية',
        ])->count());
        $this->postOperations([$operationId]);

        $transactions = DB::table('supplier_transactions')
            ->orderBy('resource_type')
            ->get();
        self::assertCount(2, $transactions);
        $boatCost = $transactions->firstWhere('resource_type', 'boat');
        $vehicleCost = $transactions->firstWhere('resource_type', 'vehicle');

        self::assertSame('fixed', $boatCost->cost_mode);
        self::assertSame($boatAssignmentId, (int) $boatCost->source_assignment_id);
        self::assertSame($externalBoat, (int) $boatCost->resource_id);
        self::assertSame(5, (int) $boatCost->participant_count);
        self::assertSame(10.0, (float) $boatCost->unit_cost);
        self::assertSame(10.0, (float) $boatCost->total_cost);
        self::assertSame('External boat', $boatCost->resource_name_snapshot);
        self::assertSame('EXT-B', $boatCost->resource_code_snapshot);
        self::assertSame('external', $boatCost->resource_ownership_snapshot);
        self::assertSame('Boat provider', $boatCost->supplier_name_snapshot);
        self::assertSame((int) $this->operationEntryId($operationId), (int) $boatCost->operation_journal_entry_id);
        $boatLiabilityJournal = DB::table('journal_entries')->where('id', $boatCost->journal_entry_id)->first();
        self::assertSame('2026-03-10', $boatLiabilityJournal->entry_date);
        self::assertSame('North', $boatLiabilityJournal->region);
        self::assertSame('تكلفة عملية للمورد (مركب): Boat provider — OPS-'.$operationId, $boatLiabilityJournal->description);

        self::assertSame('per_participant', $vehicleCost->cost_mode);
        self::assertSame($vehicleAssignmentId, (int) $vehicleCost->source_assignment_id);
        self::assertSame($externalVehicle, (int) $vehicleCost->resource_id);
        self::assertSame(5, (int) $vehicleCost->participant_count);
        self::assertSame(2.5, (float) $vehicleCost->unit_cost);
        self::assertSame(12.5, (float) $vehicleCost->total_cost);
        self::assertSame('Vehicle provider', $vehicleCost->supplier_name_snapshot);
        self::assertSame($operationId, (int) $vehicleCost->source_operation_id);
        self::assertSame((int) $this->operationEntryId($operationId), (int) $vehicleCost->operation_journal_entry_id);
        self::assertSame('OPS-'.$operationId, $vehicleCost->operation_reference);
        self::assertSame('تكلفة عملية للمورد (عربية): Vehicle provider — OPS-'.$operationId, DB::table('journal_entries')
            ->where('id', $vehicleCost->journal_entry_id)
            ->value('description'));
        $boatExpenseAccount = DB::table('accounts')->where('name', 'مصروف تشغيل المراكب الخارجية')->first();
        $vehicleExpenseAccount = DB::table('accounts')->where('name', 'مصروف تشغيل السيارات الخارجية')->first();
        self::assertSame('5202', $boatExpenseAccount->acc_no);
        self::assertSame('5203', $vehicleExpenseAccount->acc_no);
        self::assertSame((int) $boatExpenseAccount->id, (int) $boatCost->expense_account_id);
        self::assertSame((int) $vehicleExpenseAccount->id, (int) $vehicleCost->expense_account_id);
        self::assertNotSame((int) $boatCost->expense_account_id, (int) $vehicleCost->expense_account_id);
        self::assertSame(2, DB::table('supplier_transactions')->where('transaction_type', 'liability')->count());
    }

    public function test_per_participant_cost_uses_the_full_passenger_count_for_each_external_vehicle(): void
    {
        $supplierAccounting = app(SupplierAccountingService::class);
        $firstSupplier = $supplierAccounting->createSupplier(['name' => 'First vehicle provider']);
        $secondSupplier = $supplierAccounting->createSupplier(['name' => 'Second vehicle provider']);
        $operationId = $this->createOperation(100, adults: 2, children: 1, infants: 2);
        $firstVehicleId = $this->createVehicle('First external minibus', 'PER-PERSON-1', 'external', $firstSupplier->id, 2.5, 'per_participant');
        $secondVehicleId = $this->createVehicle('Second external minibus', 'PER-PERSON-2', 'external', $secondSupplier->id, 2.5, 'per_participant');
        $firstAssignmentId = $this->assign($operationId, 'vehicle', $firstVehicleId);
        $secondAssignmentId = $this->assign($operationId, 'vehicle', $secondVehicleId);

        $this->postOperations([$operationId]);

        $costs = DB::table('supplier_transactions')
            ->where('source_operation_id', $operationId)
            ->orderBy('source_assignment_id')
            ->get();
        self::assertCount(2, $costs);
        self::assertSame([$firstAssignmentId, $secondAssignmentId], $costs->pluck('source_assignment_id')->map(fn ($id): int => (int) $id)->all());
        foreach ($costs as $cost) {
            self::assertSame(5, (int) $cost->participant_count);
            self::assertSame(2.5, (float) $cost->unit_cost);
            self::assertSame(12.5, (float) $cost->total_cost);
        }
    }

    public function test_per_participant_cost_uses_the_full_passenger_count_for_each_external_boat(): void
    {
        $supplierAccounting = app(SupplierAccountingService::class);
        $firstSupplier = $supplierAccounting->createSupplier(['name' => 'First boat provider']);
        $secondSupplier = $supplierAccounting->createSupplier(['name' => 'Second boat provider']);
        $operationId = $this->createOperation(100, adults: 2, children: 1, infants: 2);
        $firstBoatId = $this->createBoat('First external boat', 'PER-PERSON-BOAT-1', 'external', $firstSupplier->id, 3, 'per_participant');
        $secondBoatId = $this->createBoat('Second external boat', 'PER-PERSON-BOAT-2', 'external', $secondSupplier->id, 3, 'per_participant');
        $firstAssignmentId = $this->assign($operationId, 'boat', $firstBoatId);
        $secondAssignmentId = $this->assign($operationId, 'boat', $secondBoatId);

        $this->postOperations([$operationId]);

        $costs = DB::table('supplier_transactions')
            ->where('source_operation_id', $operationId)
            ->orderBy('source_assignment_id')
            ->get();
        self::assertCount(2, $costs);
        self::assertSame([$firstAssignmentId, $secondAssignmentId], $costs->pluck('source_assignment_id')->map(fn ($id): int => (int) $id)->all());
        foreach ($costs as $cost) {
            self::assertSame('boat', $cost->resource_type);
            self::assertSame('per_participant', $cost->cost_mode);
            self::assertSame(5, (int) $cost->participant_count);
            self::assertSame(3.0, (float) $cost->unit_cost);
            self::assertSame(15.0, (float) $cost->total_cost);
        }
    }

    public function test_version_two_backup_preserves_and_restores_operation_cost_snapshots_and_links(): void
    {
        Storage::fake('local');
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Backup boat provider']);
        $operationId = $this->createOperation(100, adults: 2, children: 1, infants: 2);
        $boatId = $this->createBoat('Backup external boat', 'BACKUP-BOAT', 'external', $supplier->id, 12.5);
        $assignmentId = $this->assign($operationId, 'boat', $boatId);
        $this->postOperations([$operationId]);

        $controller = new AccountingController;
        $backupName = $controller->createBackup()->getData(true)['name'];
        $backupPath = 'backups/tenants/'.$this->tenantId.'/'.$backupName;
        $snapshot = json_decode(Storage::disk('local')->get($backupPath), true, 512, JSON_THROW_ON_ERROR);
        $backupTransaction = collect($snapshot['tables']['supplier_transactions'])->first();

        self::assertSame('smartaccounting-mysql-v2', $snapshot['format']);
        self::assertContains([
            'id' => $operationId,
            'tenant_id' => $this->tenantId,
            'accounting_entry_id' => $this->operationEntryId($operationId),
        ], $snapshot['operation_links']);
        self::assertSame($assignmentId, (int) $backupTransaction['source_assignment_id']);
        self::assertSame($operationId, (int) $backupTransaction['source_operation_id']);
        self::assertSame('Backup boat provider', $backupTransaction['supplier_name_snapshot']);
        self::assertSame('Backup external boat', $backupTransaction['resource_name_snapshot']);
        self::assertSame(5, (int) $backupTransaction['participant_count']);
        self::assertSame('OPS-'.$operationId, $backupTransaction['operation_reference']);

        DB::table('supplier_transactions')->where('id', $backupTransaction['id'])->delete();
        DB::table('journal_lines')->where('entry_id', $backupTransaction['journal_entry_id'])->delete();
        DB::table('journal_entries')->where('id', $backupTransaction['journal_entry_id'])->delete();

        $controller->restoreBackup($backupName);

        $restored = DB::table('supplier_transactions')->where('id', $backupTransaction['id'])->first();
        self::assertNotNull($restored);
        self::assertSame($assignmentId, (int) $restored->source_assignment_id);
        self::assertSame('Backup external boat', $restored->resource_name_snapshot);
        self::assertSame($this->operationEntryId($operationId), (int) DB::table('operations')
            ->where('id', $operationId)
            ->value('accounting_entry_id'));
        self::assertSame('posted', DB::table('journal_entries')
            ->where('id', $restored->journal_entry_id)
            ->value('status'));
    }

    public function test_version_two_restore_rejects_operation_costs_using_a_non_expense_account(): void
    {
        Storage::fake('local');
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Validated expense provider']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Validated external boat', 'VALIDATED-BOAT', 'external', $supplier->id, 15);
        $this->assign($operationId, 'boat', $boatId);
        $this->postOperations([$operationId]);
        $expenseAccountId = (int) DB::table('supplier_transactions')->value('expense_account_id');

        $controller = new AccountingController;
        $backupName = $controller->createBackup()->getData(true)['name'];
        $backupPath = 'backups/tenants/'.$this->tenantId.'/'.$backupName;
        $snapshot = json_decode(Storage::disk('local')->get($backupPath), true, 512, JSON_THROW_ON_ERROR);
        foreach ($snapshot['tables']['accounts'] as &$account) {
            if ((int) $account['id'] === $expenseAccountId) {
                $account['type'] = 'أصول';
            }
        }
        unset($account);
        Storage::disk('local')->put($backupPath, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        try {
            $controller->restoreBackup($backupName);
            self::fail('Restore must reject an operation supplier liability against an asset account.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('file', $exception->errors());
        }

        self::assertCount(1, Storage::disk('local')->files('backups/tenants/'.$this->tenantId));
        self::assertSame(1, DB::table('supplier_transactions')->count());
        self::assertSame('مصروفات', DB::table('accounts')->where('id', $expenseAccountId)->value('type'));
    }

    public function test_legacy_backup_can_restore_without_losing_unchanged_operation_links(): void
    {
        Storage::fake('local');
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Internal legacy boat', 'LEGACY-INTERNAL');
        $this->assign($operationId, 'boat', $boatId);
        $this->postOperations([$operationId]);
        self::assertSame(0, DB::table('supplier_transactions')->count());

        $controller = new AccountingController;
        $backupName = $controller->createBackup()->getData(true)['name'];
        $backupPath = 'backups/tenants/'.$this->tenantId.'/'.$backupName;
        $snapshot = json_decode(Storage::disk('local')->get($backupPath), true, 512, JSON_THROW_ON_ERROR);
        $snapshot['format'] = 'smartaccounting-mysql-v1';
        unset($snapshot['operation_links']);
        Storage::disk('local')->put($backupPath, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $controller->restoreBackup($backupName);

        self::assertSame($this->operationEntryId($operationId), (int) DB::table('operations')
            ->where('id', $operationId)
            ->value('accounting_entry_id'));
        self::assertSame('posted', DB::table('journal_entries')
            ->where('id', $this->operationEntryId($operationId))
            ->value('status'));
        self::assertSame(0, DB::table('supplier_transactions')->count());
    }

    public function test_batch_rolls_back_all_operation_and_supplier_entries_when_a_later_cost_is_invalid(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Valid supplier']);
        $firstOperationId = $this->createOperation(100);
        $secondOperationId = $this->createOperation(100);
        $validBoat = $this->createBoat('Valid external boat', 'VALID', 'external', $supplier->id, 10);
        $foreignSupplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => $this->tenantId + 1,
            'name' => 'Foreign supplier',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $invalidBoat = $this->createBoat('Foreign supplier boat', 'FOREIGN', 'external', $foreignSupplierId, 10);
        $this->assign($firstOperationId, 'boat', $validBoat);
        $this->assign($secondOperationId, 'boat', $invalidBoat);

        try {
            $this->postOperations([$firstOperationId, $secondOperationId]);
            self::fail('A foreign-tenant supplier must abort the complete batch.');
        } catch (ValidationException) {
            // Expected: transaction scope includes earlier operations in the batch.
        }

        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('supplier_transactions')->count());
        self::assertNull(DB::table('operations')->where('id', $firstOperationId)->value('accounting_entry_id'));
        self::assertNull(DB::table('operations')->where('id', $secondOperationId)->value('accounting_entry_id'));
    }

    public function test_duplicate_posting_does_not_create_duplicate_liabilities(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Repeat supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Repeat boat', 'REPEAT', 'external', $supplier->id, 7.25);
        $this->assign($operationId, 'boat', $boatId);

        $this->postOperations([$operationId]);
        $firstTransactionIds = DB::table('supplier_transactions')->pluck('id')->all();
        try {
            $this->postOperations([$operationId]);
            self::fail('An already posted operation must not be posted again.');
        } catch (ValidationException) {
            // Existing operation-entry guard rejects the retry before creating any rows.
        }

        self::assertSame(1, DB::table('supplier_transactions')->count());
        self::assertSame($firstTransactionIds, DB::table('supplier_transactions')->pluck('id')->all());
        self::assertSame(2, DB::table('journal_entries')->count()); // Operation journal plus supplier liability journal.
    }

    public function test_foreign_tenant_resource_cannot_be_used_for_operation_revenue(): void
    {
        $operationId = $this->createOperation(100);
        $foreignBoatId = DB::table('boats')->insertGetId([
            'tenant_id' => $this->tenantId + 1,
            'region_id' => $this->regionId,
            'name' => 'Foreign boat',
            'code' => 'OTHER-TENANT',
            'ownership_type' => 'internal',
            'supplier_price' => null,
            'supplier_cost_basis' => 'fixed',
            'is_active' => true,
            'revenue_account_id' => null,
        ]);
        $this->assign($operationId, 'boat', $foreignBoatId);

        try {
            $this->postOperations([$operationId]);
            self::fail('A boat belonging to another tenant must not be accepted.');
        } catch (ValidationException) {
            // The tenant-scoped resource join leaves no valid boat for the operation.
        }

        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertNull(DB::table('operations')->where('id', $operationId)->value('accounting_entry_id'));
    }

    public function test_saving_an_assignment_does_not_post_supplier_costs(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Assignment-only supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Assigned external boat', 'ASSIGNED', 'external', $supplier->id, 10);

        $response = app(DailyOpsController::class)->save(
            Request::create('/daily-ops/boats/save', 'POST', [
                'date' => '2026-03-10',
                'assignments' => [[
                    'operation_id' => $operationId,
                    'type' => 'boat',
                    'resource_id' => $boatId,
                    'driver_id' => null,
                ]],
            ]),
            'boat',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertDatabaseHas('operation_assignments', [
            'operation_id' => $operationId,
            'resource_id' => $boatId,
        ]);
        self::assertSame(0, DB::table('supplier_transactions')->count());
        self::assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_external_resource_cost_modes_are_validated_and_persisted(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Cost mode supplier']);
        $vehicleTypeId = DB::table('vehicle_types')->insertGetId(['name' => 'Test vehicle']);
        $controller = app(OperationResourcesController::class);
        $revenueAccounts = app(OperationRevenueAccountService::class);

        $controller->storeBoat(Request::create('/admin/boats', 'POST', [
            'name' => 'Per participant boat',
            'code' => 'MODE-BOAT',
            'ownership_type' => 'external',
            'supplier_id' => $supplier->id,
            'supplier_price' => 3.5,
            'supplier_cost_basis' => 'per_participant',
            'capacity' => 8,
            'region_id' => $this->regionId,
        ]), $revenueAccounts);
        self::assertDatabaseHas('boats', [
            'code' => 'MODE-BOAT',
            'supplier_cost_basis' => 'per_participant',
        ]);

        $controller->storeVehicle(Request::create('/admin/vehicles', 'POST', [
            'name' => 'Fixed cost vehicle',
            'code' => 'MODE-VEHICLE',
            'vehicle_type_id' => $vehicleTypeId,
            'region_id' => $this->regionId,
            'ownership_type' => 'external',
            'supplier_id' => $supplier->id,
            'supplier_price' => 4,
            'supplier_cost_basis' => 'fixed',
            'status' => 'active',
        ]), $revenueAccounts);
        self::assertDatabaseHas('vehicles', [
            'code' => 'MODE-VEHICLE',
            'supplier_cost_basis' => 'fixed',
        ]);

        try {
            $controller->storeVehicle(Request::create('/admin/vehicles', 'POST', [
                'name' => 'Zero cost vehicle',
                'code' => 'ZERO-PRICE-VEHICLE',
                'vehicle_type_id' => $vehicleTypeId,
                'region_id' => $this->regionId,
                'ownership_type' => 'external',
                'supplier_id' => $supplier->id,
                'supplier_price' => 0,
                'supplier_cost_basis' => 'fixed',
                'status' => 'active',
            ]), $revenueAccounts);
            self::fail('An external vehicle supplier price of zero must be rejected during setup.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supplier_price', $exception->errors());
        }
        self::assertDatabaseMissing('vehicles', ['code' => 'ZERO-PRICE-VEHICLE']);

        try {
            $controller->storeBoat(Request::create('/admin/boats', 'POST', [
                'name' => 'Zero cost boat',
                'code' => 'ZERO-PRICE-BOAT',
                'ownership_type' => 'external',
                'supplier_id' => $supplier->id,
                'supplier_price' => 0,
                'supplier_cost_basis' => 'fixed',
                'capacity' => 8,
                'region_id' => $this->regionId,
            ]), $revenueAccounts);
            self::fail('An external boat supplier price of zero must be rejected during setup.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supplier_price', $exception->errors());
        }
        self::assertDatabaseMissing('boats', ['code' => 'ZERO-PRICE-BOAT']);

        try {
            $controller->storeBoat(Request::create('/admin/boats', 'POST', [
                'name' => 'Invalid cost mode boat',
                'code' => 'INVALID-MODE',
                'ownership_type' => 'external',
                'supplier_id' => $supplier->id,
                'supplier_price' => 3.5,
                'supplier_cost_basis' => 'hourly',
                'capacity' => 8,
                'region_id' => $this->regionId,
            ]), $revenueAccounts);
            self::fail('Unsupported supplier cost modes must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('supplier_cost_basis', $exception->errors());
        }
        self::assertSame(1, DB::table('boats')->where('code', 'MODE-BOAT')->count());
    }

    public function test_auto_created_expense_accounts_roll_back_when_operation_posting_fails(): void
    {
        $accounting = app(SupplierAccountingService::class);
        $boatSupplier = $accounting->createSupplier(['name' => 'Rollback boat supplier']);
        $vehicleSupplier = $accounting->createSupplier(['name' => 'Rollback vehicle supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Rollback boat', 'ROLLBACK-BOAT', 'external', $boatSupplier->id, 10);
        $vehicleId = $this->createVehicle('Inactive rollback vehicle', 'ROLLBACK-VEHICLE', 'external', $vehicleSupplier->id, 5);
        $this->assign($operationId, 'boat', $boatId);
        $this->assign($operationId, 'vehicle', $vehicleId);
        DB::table('vehicles')->where('id', $vehicleId)->update(['status' => 'inactive']);

        try {
            $this->postOperations([$operationId]);
            self::fail('An inactive assigned resource must roll back operation posting and account creation.');
        } catch (ValidationException) {
            // Expected: every operation-derived change shares the posting transaction.
        }

        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('supplier_transactions')->count());
        self::assertSame(0, DB::table('accounts')->whereIn('name', [
            'مصروف تشغيل المراكب الخارجية',
            'مصروف تشغيل السيارات الخارجية',
        ])->count());
        self::assertNull(DB::table('operations')->where('id', $operationId)->value('accounting_entry_id'));
    }

    public function test_existing_ineligible_resource_expense_account_is_not_repaired_or_replaced(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Invalid expense account supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Invalid expense account boat', 'INVALID-EXPENSE', 'external', $supplier->id, 10);
        $this->assign($operationId, 'boat', $boatId);
        $expenseAccountId = $this->createAccount('5201', 'مصروف تشغيل المراكب الخارجية', 'أصول');

        try {
            $this->postOperations([$operationId]);
            self::fail('A same-name non-expense account must not be used or silently repaired.');
        } catch (ValidationException $exception) {
            self::assertSame(
                'حساب المصروف غير نشط أو غير صالح للشركة الحالية.',
                $exception->errors()['expense_account_id'][0],
            );
        }

        self::assertSame('أصول', DB::table('accounts')->where('id', $expenseAccountId)->value('type'));
        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('supplier_transactions')->count());
    }

    public function test_expense_accounts_are_created_in_the_active_tenant_not_reused_from_another_tenant(): void
    {
        $foreignTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Other operation tenant',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreignExpenseAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $foreignTenantId,
            'acc_no' => '5201',
            'name' => 'مصروف تشغيل المراكب الخارجية',
            'type' => 'مصروفات',
            'opening_balance' => 0,
            'budget' => 0,
            'is_active' => true,
            'is_cashbox' => false,
        ]);
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Tenant isolation supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Tenant isolated boat', 'TENANT-BOAT', 'external', $supplier->id, 10);
        $this->assign($operationId, 'boat', $boatId);

        $this->postOperations([$operationId]);

        $localExpenseAccount = DB::table('accounts')
            ->where('tenant_id', $this->tenantId)
            ->where('name', 'مصروف تشغيل المراكب الخارجية')
            ->first();
        self::assertNotNull($localExpenseAccount);
        self::assertSame('5201', $localExpenseAccount->acc_no);
        self::assertNotSame($foreignExpenseAccountId, (int) $localExpenseAccount->id);
        self::assertSame($this->tenantId, (int) $localExpenseAccount->tenant_id);
        self::assertSame($foreignTenantId, (int) DB::table('accounts')
            ->where('id', $foreignExpenseAccountId)
            ->value('tenant_id'));
        self::assertSame((int) $localExpenseAccount->id, (int) DB::table('supplier_transactions')
            ->where('resource_type', 'boat')
            ->value('expense_account_id'));
    }

    public function test_eligible_existing_resource_expense_account_is_reused(): void
    {
        $expenseAccountId = $this->createAccount(
            '5201',
            'مصروف تشغيل المراكب الخارجية',
            'مصروفات',
        );
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Reusable expense supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Reusable expense boat', 'REUSABLE-EXPENSE', 'external', $supplier->id, 10);
        $this->assign($operationId, 'boat', $boatId);

        $this->postOperations([$operationId]);

        self::assertSame($expenseAccountId, (int) DB::table('supplier_transactions')
            ->where('resource_type', 'boat')
            ->value('expense_account_id'));
        self::assertSame(1, DB::table('accounts')
            ->where('name', 'مصروف تشغيل المراكب الخارجية')
            ->count());
    }

    public function test_external_posting_reports_incomplete_supplier_schema_without_writing(): void
    {
        $supplier = app(SupplierAccountingService::class)->createSupplier(['name' => 'Incomplete schema supplier']);
        $operationId = $this->createOperation(100);
        $boatId = $this->createBoat('Incomplete schema boat', 'INCOMPLETE-SCHEMA', 'external', $supplier->id, 10);
        $this->assign($operationId, 'boat', $boatId);
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('is_supplier_account'));

        try {
            $this->postOperations([$operationId]);
            self::fail('Operation cost posting must stop when supplier accounting schema is incomplete.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString(
                '2026_12_01_000001_add_supplier_accounting.php',
                $exception->getMessage(),
            );
        }

        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame(0, DB::table('supplier_transactions')->count());
        self::assertSame(0, DB::table('accounts')->whereIn('name', [
            'مصروف تشغيل المراكب الخارجية',
            'مصروف تشغيل السيارات الخارجية',
        ])->count());
    }

    private function postOperations(array $operationIds): void
    {
        $request = Request::create('/operation-assignments/post', 'POST', [
            'operation_ids' => $operationIds,
            'region' => 'North',
        ]);

        app(OperationAssignmentController::class)->postToAccounting(
            $request,
            app(OperationRevenueAccountService::class),
            app(EmployeeCustodyService::class),
            app(OperationSupplierCostService::class),
        );
    }

    private function operationEntryId(int $operationId): int
    {
        return (int) DB::table('journal_entries')
            ->where('movement_no', 'OPS-'.$operationId)
            ->value('id');
    }

    private function createOperation(
        float $amount,
        int $adults = 1,
        int $children = 0,
        int $infants = 0,
    ): int {
        $tripId = DB::table('trips')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => 'Test trip',
            'status' => true,
        ]);

        return DB::table('operations')->insertGetId([
            'tenant_id' => $this->tenantId,
            'booking_id' => 'BOOKING-'.Str::random(8),
            'id_trip' => $tripId,
            'trip_hotel_id' => null,
            'trip_date' => '2026-03-10',
            'adults' => $adults,
            'children' => $children,
            'infants' => $infants,
            'status' => 'complete',
            'amount_total' => $amount,
            'totalamount' => $amount,
            'amount_paid' => 0,
            'amount_remaining' => $amount,
            'by_created' => null,
            'accounting_entry_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createBoat(
        string $name,
        string $code,
        string $ownership = 'internal',
        ?int $supplierId = null,
        ?float $supplierPrice = null,
        string $costBasis = 'fixed',
    ): int {
        return DB::table('boats')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => $name,
            'code' => $code,
            'ownership_type' => $ownership,
            'supplier_id' => $supplierId,
            'supplier_price' => $supplierPrice,
            'supplier_cost_basis' => $costBasis,
            'is_active' => true,
            'revenue_account_id' => null,
        ]);
    }

    private function createVehicle(
        string $name,
        string $code,
        string $ownership = 'internal',
        ?int $supplierId = null,
        ?float $supplierPrice = null,
        string $costBasis = 'fixed',
    ): int {
        return DB::table('vehicles')->insertGetId([
            'tenant_id' => $this->tenantId,
            'region_id' => $this->regionId,
            'name' => $name,
            'code' => $code,
            'ownership_type' => $ownership,
            'supplier_id' => $supplierId,
            'supplier_price' => $supplierPrice,
            'supplier_cost_basis' => $costBasis,
            'status' => 'active',
            'revenue_account_id' => null,
        ]);
    }

    private function assign(int $operationId, string $type, int $resourceId): int
    {
        return (int) DB::table('operation_assignments')->insertGetId([
            'tenant_id' => $this->tenantId,
            'operation_id' => $operationId,
            'type' => $type,
            'resource_id' => $resourceId,
            'driver_id' => null,
            'assign_date' => '2026-03-10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createAccount(string $number, string $name, string $type, array $extra = []): int
    {
        return DB::table('accounts')->insertGetId(array_merge([
            'tenant_id' => $this->tenantId,
            'acc_no' => $number,
            'name' => $name,
            'type' => $type,
            'opening_balance' => 0,
            'budget' => 0,
            'parent_account_id' => null,
            'is_supplier_payables_parent' => false,
            'is_supplier_account' => false,
            'is_cashbox' => false,
            'is_active' => true,
        ], $extra, [
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function createSchema(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('staff_region_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('region_id');
            $table->timestamps();
        });
        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id');
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->unsignedBigInteger('region_id');
            $table->boolean('status')->default(true);
        });
        Schema::create('trips_hotels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('hotel_id');
            $table->boolean('status')->default(true);
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('booking_id');
            $table->unsignedBigInteger('id_trip');
            $table->unsignedBigInteger('trip_hotel_id')->nullable();
            $table->string('custom_hotel_name')->nullable();
            $table->date('trip_date');
            $table->unsignedInteger('adults')->default(0);
            $table->unsignedInteger('children')->default(0);
            $table->unsignedInteger('infants')->default(0);
            $table->string('status');
            $table->decimal('amount_total', 15, 2)->default(0);
            $table->decimal('totalamount', 15, 2)->default(0);
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->decimal('amount_remaining', 15, 2)->default(0);
            $table->unsignedBigInteger('by_created')->nullable();
            $table->unsignedBigInteger('accounting_entry_id')->nullable();
            $table->timestamps();
        });
        Schema::create('boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id');
            $table->string('name');
            $table->string('code');
            $table->unsignedInteger('capacity')->default(1);
            $table->string('type')->nullable();
            $table->string('registration_number')->nullable();
            $table->string('ownership_type');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('supplier_price', 10, 2)->nullable();
            $table->string('supplier_cost_basis')->default('fixed');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('revenue_account_id')->nullable();
            $table->timestamps();
        });
        Schema::create('vehicle_types', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('region_id');
            $table->string('name');
            $table->string('code');
            $table->unsignedInteger('capacity')->default(20);
            $table->unsignedBigInteger('vehicle_type_id')->nullable();
            $table->string('codes')->nullable();
            $table->string('color')->nullable();
            $table->string('codee')->nullable();
            $table->string('ownership_type');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('supplier_price', 10, 2)->nullable();
            $table->string('supplier_cost_basis')->default('fixed');
            $table->string('status')->default('active');
            $table->unsignedBigInteger('revenue_account_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('operation_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->string('type');
            $table->unsignedBigInteger('resource_id');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->date('assign_date');
            $table->timestamps();
        });
        Schema::create('driver_boats', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('boat_id');
            $table->unsignedBigInteger('driver_id');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id')->nullable()->unique();
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->unsignedBigInteger('parent_account_id')->nullable();
            $table->boolean('is_supplier_payables_parent')->default(false);
            $table->boolean('is_supplier_account')->default(false);
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'acc_no']);
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('key');
            $table->text('value')->nullable();
            $table->unique(['tenant_id', 'key']);
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no')->unique();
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
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
        });
        Schema::create('employee_custody_deposits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
        });
        Schema::create('supplier_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('counterpart_account_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('transaction_type');
            $table->string('request_key');
            $table->string('request_hash');
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('source_operation_id')->nullable();
            $table->unsignedBigInteger('source_assignment_id')->nullable();
            $table->unsignedBigInteger('operation_journal_entry_id')->nullable();
            $table->string('operation_reference')->nullable();
            $table->string('resource_type')->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->string('resource_name_snapshot')->nullable();
            $table->string('resource_code_snapshot')->nullable();
            $table->string('resource_ownership_snapshot')->nullable();
            $table->string('supplier_name_snapshot')->nullable();
            $table->string('cost_mode')->nullable();
            $table->unsignedInteger('participant_count')->nullable();
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('total_cost', 15, 2)->nullable();
            $table->unsignedBigInteger('expense_account_id')->nullable();
            $table->unique(['tenant_id', 'source_assignment_id']);
        });
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('user')->nullable();
            $table->string('action')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('at')->nullable();
        });
    }
}
