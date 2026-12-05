<?php

namespace Tests\Feature;

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\Admin\InventoryController;
use App\Models\Supplier;
use App\Services\SupplierAccountingService;
use App\Http\Middleware\TenantWriteLockMiddleware;
use App\Models\User;
use App\Services\InventoryAccountingService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryAccountingTest extends TestCase
{
    private int $tenantId;

    private InventoryAccountingService $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_supplier_account')->default(false);
            $table->boolean('is_supplier_payables_parent')->default(false);
            $table->timestamps();
            $table->unique(['tenant_id', 'acc_no']);
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('name')->default('Supplier');
            $table->boolean('status')->default(true);
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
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
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('user')->nullable();
            $table->string('action')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('at')->nullable();
        });
        Schema::create('employee_custody_deposits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
        });
        Schema::create('settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id');
            $table->string('key');
            $table->text('value')->nullable();
            $table->unique(['tenant_id', 'key']);
        });

        $this->tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Inventory test',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantContext::initialize($this->tenantId);
        DB::table('accounts')->insert([
            [
                'tenant_id' => $this->tenantId,
                'acc_no' => '1301',
                'name' => 'المخزون',
                'type' => 'أصول',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $this->tenantId,
                'acc_no' => '1001',
                'name' => 'الصندوق',
                'type' => 'أصول',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $this->tenantId,
                'acc_no' => '5101',
                'name' => 'مصروف تشغيل',
                'type' => 'مصروفات',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('regions')->insert([
            'tenant_id' => $this->tenantId,
            'name' => 'Main',
            'is_active' => true,
        ]);

        $migration = require database_path('migrations/2026_12_03_000002_create_inventory_tables.php');
        $migration->up();
        $supplierMigration = require database_path('migrations/2026_12_03_000003_extend_inventory_purchases_for_suppliers.php');
        $supplierMigration->up();
        $this->inventory = app(InventoryAccountingService::class);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach ([
            'inventory_movements',
            'inventory_items',
            'journal_lines',
            'journal_entries',
            'employee_custody_deposits',
            'settings',
            'audit_log',
            'regions',
            'suppliers',
            'accounts',
            'users',
            'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_credit_inventory_purchase_posts_inventory_debit_and_supplier_credit(): void
    {
        $supplierAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $this->tenantId,
            'acc_no' => '2102',
            'name' => 'مورد مخزون',
            'type' => 'خصوم',
            'is_active' => true,
            'is_supplier_account' => true,
            'is_supplier_payables_parent' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $supplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => $this->tenantId,
            'account_id' => $supplierAccountId,
            'name' => 'مورد المخزون',
            'status' => true,
        ]);
        $itemId = $this->createItem();

        $supplierAccounting = \Mockery::mock(SupplierAccountingService::class);
        $supplierAccounting->shouldReceive('postTransaction')
            ->once()
            ->andReturnUsing(function (Supplier $supplier, string $type, array $data) use ($supplierId, $supplierAccountId): object {
                $inventoryAccountId = (int) DB::table('accounts')->where('acc_no', '1301')->value('id');
                $entryId = DB::table('journal_entries')->insertGetId([
                    'tenant_id' => $this->tenantId,
                    'movement_no' => 'SUP-INVENTORY-TEST',
                    'entry_date' => $data['transaction_date'],
                    'description' => 'شراء مخزون آجل',
                    'region' => $data['region'],
                    'status' => 'posted',
                    'entry_type' => 'عادي',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('journal_lines')->insert([
                    ['tenant_id' => $this->tenantId, 'entry_id' => $entryId, 'account_id' => $inventoryAccountId, 'debit' => $data['amount'], 'credit' => 0],
                    ['tenant_id' => $this->tenantId, 'entry_id' => $entryId, 'account_id' => $supplierAccountId, 'debit' => 0, 'credit' => $data['amount']],
                ]);
                $this->assertSame($supplierId, (int) $supplier->id);
                $this->assertSame('liability', $type);
                $this->assertSame($inventoryAccountId, (int) $data['counterpart_account_id']);

                return (object) [
                    'id' => 1,
                    'journal_entry_id' => $entryId,
                    'replayed' => false,
                ];
            });

        $inventory = new InventoryAccountingService($supplierAccounting);
        $data = $this->purchaseData($itemId, '2', '10.00');
        $data['payment_method'] = 'credit';
        $data['supplier_id'] = $supplierId;
        $movement = $inventory->purchase($data);

        $purchaseLines = DB::table('journal_lines')
            ->where('entry_id', $movement->journal_entry_id)
            ->orderBy('id')
            ->get();
        $this->assertSame([
            ['1301', '20.00', '0.00'],
            ['2102', '0.00', '20.00'],
        ], $this->lineSummary($purchaseLines));
        $this->assertSame('2.000', number_format((float) DB::table('inventory_items')->where('id', $itemId)->value('quantity_on_hand'), 3, '.', ''));
        $this->assertSame((int) $supplierId, (int) DB::table('inventory_movements')->where('id', $movement->id)->value('supplier_id'));
        $this->assertSame('credit', DB::table('inventory_movements')->where('id', $movement->id)->value('payment_method'));
    }

    public function test_purchase_and_weighted_average_withdrawal_post_balanced_inventory_entries(): void
    {
        $itemId = $this->createItem();
        $first = $this->inventory->purchase($this->purchaseData($itemId, '2', '10.00'));
        $this->inventory->purchase($this->purchaseData($itemId, '1', '20.00', '20000000-0000-4000-8000-000000000002'));

        $withdrawal = $this->inventory->withdraw($this->withdrawalData(
            $itemId,
            '1',
            '20000000-0000-4000-8000-000000000003',
        ));

        $item = DB::table('inventory_items')->where('id', $itemId)->first();
        $this->assertSame('2.000', number_format((float) $item->quantity_on_hand, 3, '.', ''));
        $this->assertSame('26.67', number_format((float) $item->carrying_value, 2, '.', ''));
        $this->assertSame(
            '20.00',
            number_format((float) DB::table('inventory_movements')->where('id', $first->id)->value('total_cost'), 2, '.', ''),
        );
        $this->assertSame('13.33', number_format((float) $withdrawal->total_cost, 2, '.', ''));

        $purchaseLines = DB::table('journal_lines')->where('entry_id', $first->journal_entry_id)->orderBy('id')->get();
        $this->assertSame([['1301', '20.00', '0.00'], ['1001', '0.00', '20.00']], $this->lineSummary($purchaseLines));

        $withdrawalLines = DB::table('journal_lines')->where('entry_id', $withdrawal->journal_entry_id)->orderBy('id')->get();
        $this->assertSame([['5101', '13.33', '0.00'], ['1301', '0.00', '13.33']], $this->lineSummary($withdrawalLines));
        $withdrawalEntry = DB::table('journal_entries')->where('id', $withdrawal->journal_entry_id)->first();
        $this->assertSame('posted', $withdrawalEntry->status);
        $this->assertSame('عادي', $withdrawalEntry->entry_type);
    }

    public function test_insufficient_stock_and_reused_idempotency_key_do_not_duplicate_or_change_postings(): void
    {
        $itemId = $this->createItem();
        $data = $this->purchaseData($itemId, '1', '3.50');
        $first = $this->inventory->purchase($data);
        $this->inventory->purchase($data);

        $this->assertSame(1, DB::table('inventory_movements')->count());
        $this->assertSame(1, DB::table('journal_entries')->count());

        try {
            $this->inventory->purchase($this->purchaseData($itemId, '2', '3.50', $data['request_key']));
            $this->fail('A request key with different movement data should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('request_key', $exception->errors());
        }

        try {
            $this->inventory->withdraw($this->withdrawalData(
                $itemId,
                '1.001',
                '20000000-0000-4000-8000-000000000003',
            ));
            $this->fail('The inventory service must reject withdrawal beyond current stock.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quantity', $exception->errors());
        }

        $this->assertSame(1, DB::table('inventory_movements')->count());
        $this->assertSame(1, DB::table('journal_entries')->count());
        $this->assertSame(
            '1.000',
            number_format((float) DB::table('inventory_items')->where('id', $itemId)->value('quantity_on_hand'), 3, '.', ''),
        );
        $this->assertSame($first->id, DB::table('inventory_movements')->value('id'));
    }

    public function test_item_and_account_references_are_confined_to_the_active_tenant(): void
    {
        $itemId = $this->createItem();
        $otherTenantId = DB::table('tenants')->insertGetId([
            'name' => 'Other tenant',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherItemId = DB::table('inventory_items')->insertGetId([
            'tenant_id' => $otherTenantId,
            'name' => 'Other item',
            'unit' => 'piece',
            'quantity_on_hand' => '0.000',
            'carrying_value' => '0.00',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $otherTenantId,
            'acc_no' => '1001',
            'name' => 'Other cash',
            'type' => 'أصول',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->inventory->purchase($this->purchaseData($otherItemId, '1', '5.00'));
            $this->fail('A cross-tenant inventory item must not be visible.');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }

        try {
            $data = $this->purchaseData($itemId, '1', '5.00');
            $data['counter_account_id'] = $otherAccountId;
            $this->inventory->purchase($data);
            $this->fail('A cross-tenant account must not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('counter_account_id', $exception->errors());
        }

        $this->assertSame(0, DB::table('inventory_movements')->count());
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_inventory_journal_entries_cannot_be_deleted_through_the_generic_journal_api(): void
    {
        $itemId = $this->createItem();
        $movement = $this->inventory->purchase($this->purchaseData($itemId, '1', '5.00'));

        $response = app(AccountingController::class)->deleteJournal((int) $movement->journal_entry_id);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertDatabaseHas('journal_entries', [
            'id' => $movement->journal_entry_id,
            'status' => 'posted',
        ]);
    }

    public function test_generic_journals_cannot_change_the_inventory_control_account(): void
    {
        $inventoryAccountId = (int) DB::table('accounts')->where('acc_no', '1301')->value('id');
        $cashAccountId = (int) DB::table('accounts')->where('acc_no', '1001')->value('id');
        $request = Request::create('/accounting/journal', 'POST', [
            'movement_no' => 'MANUAL-1301',
            'entry_date' => '2026-12-03',
            'region' => 'Main',
            'description' => 'Manual inventory adjustment',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'lines' => [
                ['account_id' => $inventoryAccountId, 'debit' => '5.00', 'credit' => '0'],
                ['account_id' => $cashAccountId, 'debit' => '0', 'credit' => '5.00'],
            ],
        ]);

        try {
            app(AccountingController::class)->createJournal($request);
            $this->fail('Generic journals must not post directly to inventory control account 1301.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines', $exception->errors());
        }

        $entryId = DB::table('journal_entries')->insertGetId([
            'tenant_id' => $this->tenantId,
            'movement_no' => 'LEGACY-1301',
            'entry_date' => '2026-12-03',
            'description' => 'Legacy control account entry',
            'region' => 'Main',
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            ['tenant_id' => $this->tenantId, 'entry_id' => $entryId, 'account_id' => $inventoryAccountId, 'debit' => 5, 'credit' => 0],
            ['tenant_id' => $this->tenantId, 'entry_id' => $entryId, 'account_id' => $cashAccountId, 'debit' => 0, 'credit' => 5],
        ]);

        $response = app(AccountingController::class)->deleteJournal($entryId);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertDatabaseHas('journal_entries', ['id' => $entryId, 'status' => 'posted']);
    }

    public function test_supplier_accounts_cannot_be_purchase_counteraccounts(): void
    {
        $flaggedSupplierAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $this->tenantId,
            'acc_no' => '2102',
            'name' => 'Flagged supplier',
            'type' => 'خصوم',
            'is_active' => true,
            'is_supplier_account' => true,
            'is_supplier_payables_parent' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $linkedSupplierAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => $this->tenantId,
            'acc_no' => '2103',
            'name' => 'Linked supplier',
            'type' => 'خصوم',
            'is_active' => true,
            'is_supplier_account' => false,
            'is_supplier_payables_parent' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('suppliers')->insert([
            'tenant_id' => $this->tenantId,
            'account_id' => $linkedSupplierAccountId,
        ]);
        $itemId = $this->createItem();

        foreach ([$flaggedSupplierAccountId, $linkedSupplierAccountId] as $index => $accountId) {
            $data = $this->purchaseData(
                $itemId,
                '1',
                '5.00',
                sprintf('20000000-0000-4000-8000-%012d', 10 + $index),
            );
            $data['counter_account_id'] = $accountId;

            try {
                $this->inventory->purchase($data);
                $this->fail('Supplier accounts must not bypass supplier transaction records.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('counter_account_id', $exception->errors());
            }
        }

        auth()->guard()->setUser(new User(['name' => 'Inventory admin', 'role' => 'admin']));
        $page = app(InventoryController::class)->index();
        $purchaseAccountIds = collect($page->getData()['purchaseAccounts'])->pluck('id')->all();
        $this->assertNotContains($flaggedSupplierAccountId, $purchaseAccountIds);
        $this->assertNotContains($linkedSupplierAccountId, $purchaseAccountIds);
        $this->assertSame(0, DB::table('inventory_movements')->count());
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_tenant_write_lock_serializes_mutations_but_skips_reads(): void
    {
        $middleware = app(TenantWriteLockMiddleware::class);
        $writeRanInTransaction = false;
        $middleware->handle(
            Request::create('/api/inventory/purchases', 'POST'),
            function (Request $request) use (&$writeRanInTransaction) {
                $writeRanInTransaction = DB::transactionLevel() > 0;

                return response('ok');
            },
        );

        $this->assertTrue($writeRanInTransaction);
        $this->assertSame(0, DB::transactionLevel());

        $readRanInTransaction = true;
        $middleware->handle(
            Request::create('/inventory', 'GET'),
            function (Request $request) use (&$readRanInTransaction) {
                $readRanInTransaction = DB::transactionLevel() > 0;

                return response('ok');
            },
        );

        $this->assertFalse($readRanInTransaction);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_v3_backup_round_trip_preserves_inventory_balances_and_posted_movements(): void
    {
        $itemId = $this->createItem();
        $this->inventory->purchase($this->purchaseData($itemId, '4', '2.75'));
        Storage::fake('local');
        $controller = app(AccountingController::class);
        $storeBackup = new \ReflectionMethod(AccountingController::class, 'storeBackup');
        $storeBackup->invoke($controller, 'manual-inventory.json');

        $snapshot = json_decode(
            Storage::disk('local')->get('backups/tenants/'.$this->tenantId.'/manual-inventory.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertSame('smartaccounting-mysql-v3', $snapshot['format']);
        $decode = new \ReflectionMethod(AccountingController::class, 'decodeBackupSnapshot');
        $decoded = $decode->invoke($controller, json_encode($snapshot, JSON_THROW_ON_ERROR));
        $restore = new \ReflectionMethod(AccountingController::class, 'restoreSnapshot');
        $restore->invoke($controller, $decoded);

        $this->assertSame(1, DB::table('inventory_items')->count());
        $this->assertSame(1, DB::table('inventory_movements')->count());
        $this->assertSame(1, DB::table('journal_entries')->count());
        $item = DB::table('inventory_items')->where('id', $itemId)->first();
        $this->assertSame('4.000', number_format((float) $item->quantity_on_hand, 3, '.', ''));
        $this->assertSame('11.00', number_format((float) $item->carrying_value, 2, '.', ''));
    }

    private function createItem(): int
    {
        $this->inventory->createItem('Fuel', 'liter');

        return (int) DB::table('inventory_items')->where('name', 'Fuel')->value('id');
    }

    private function purchaseData(
        int $itemId,
        string $quantity,
        string $unitCost,
        string $requestKey = '20000000-0000-4000-8000-000000000001',
    ): array {
        return [
            'inventory_item_id' => $itemId,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'counter_account_id' => DB::table('accounts')->where('acc_no', '1001')->value('id'),
            'transaction_date' => '2026-12-03',
            'region' => 'Main',
            'reference_number' => null,
            'notes' => null,
            'request_key' => $requestKey,
        ];
    }

    private function withdrawalData(int $itemId, string $quantity, string $requestKey): array
    {
        return [
            'inventory_item_id' => $itemId,
            'quantity' => $quantity,
            'counter_account_id' => DB::table('accounts')->where('acc_no', '5101')->value('id'),
            'transaction_date' => '2026-12-03',
            'region' => 'Main',
            'reference_number' => null,
            'notes' => null,
            'request_key' => $requestKey,
        ];
    }

    private function lineSummary(iterable $lines): array
    {
        return collect($lines)->map(fn (object $line): array => [
            DB::table('accounts')->where('id', $line->account_id)->value('acc_no'),
            number_format((float) $line->debit, 2, '.', ''),
            number_format((float) $line->credit, 2, '.', ''),
        ])->all();
    }
}
