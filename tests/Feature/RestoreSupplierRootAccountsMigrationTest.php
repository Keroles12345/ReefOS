<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class RestoreSupplierRootAccountsMigrationTest extends TestCase
{
    private const ROOT_NAME = 'الموردون (الدائنون)';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('budget', 15, 2)->default(0);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_cashbox')->default(false);
            $table->unsignedBigInteger('parent_account_id')->nullable();
            $table->boolean('is_supplier_account')->default(false);
            $table->boolean('is_supplier_payables_parent')->default(false);
            $table->boolean('is_supplier_payables_parent_generated')->default(false);
            $table->timestamps();
        });
        Schema::create('account_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['account_templates', 'accounts', 'tenants'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_it_creates_the_root_and_template_and_links_only_marked_supplier_accounts(): void
    {
        $tenantId = $this->createTenant('Supplier tenant');
        $supplierId = $this->createAccount($tenantId, [
            'acc_no' => '2101-01',
            'name' => 'Supplier One',
            'type' => 'خصوم',
            'opening_balance' => 275,
            'budget' => 900,
            'is_supplier_account' => true,
        ]);
        $unmarkedId = $this->createAccount($tenantId, [
            'acc_no' => '2102',
            'name' => 'Unmarked liability',
            'type' => 'خصوم',
        ]);

        $this->migration()->up();

        $root = DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '2101')->first();
        self::assertNotNull($root);
        self::assertSame(self::ROOT_NAME, $root->name);
        self::assertSame('خصوم', $root->type);
        self::assertSame(1, (int) $root->is_active);
        self::assertNull($root->parent_account_id);
        self::assertSame(0, (int) $root->is_supplier_account);
        self::assertSame(0, (int) $root->is_supplier_payables_parent);
        self::assertSame(0, (int) $root->is_supplier_payables_parent_generated);
        self::assertSame(0, (int) $root->is_cashbox);

        $template = DB::table('account_templates')->where('acc_no', '2101')->first();
        self::assertNotNull($template);
        self::assertSame(self::ROOT_NAME, $template->name);
        self::assertSame('خصوم', $template->type);
        self::assertNull($template->currency_id);
        self::assertSame(0, (int) $template->is_cashbox);

        $supplier = DB::table('accounts')->where('id', $supplierId)->first();
        self::assertSame((int) $root->id, (int) $supplier->parent_account_id);
        self::assertSame(275.0, (float) $supplier->opening_balance);
        self::assertSame(900.0, (float) $supplier->budget);
        self::assertSame('Supplier One', $supplier->name);
        self::assertNull(DB::table('accounts')->where('id', $unmarkedId)->value('parent_account_id'));
    }

    public function test_it_preserves_a_valid_existing_root_and_template(): void
    {
        $tenantId = $this->createTenant('Existing root tenant');
        $rootId = $this->createAccount($tenantId, [
            'acc_no' => '2101',
            'name' => self::ROOT_NAME,
            'type' => 'خصوم',
            'opening_balance' => 125,
            'budget' => 500,
            'is_supplier_payables_parent' => true,
        ]);
        $templateId = DB::table('account_templates')->insertGetId([
            'acc_no' => '2101',
            'name' => self::ROOT_NAME,
            'type' => 'خصوم',
            'currency_id' => null,
            'is_cashbox' => false,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        $rootBefore = DB::table('accounts')->where('id', $rootId)->first();
        $templateBefore = DB::table('account_templates')->where('id', $templateId)->first();

        $this->migration()->up();

        self::assertSame(
            (array) $rootBefore,
            (array) DB::table('accounts')->where('id', $rootId)->first(),
        );
        self::assertSame(
            (array) $templateBefore,
            (array) DB::table('account_templates')->where('id', $templateId)->first(),
        );
        self::assertSame(1, DB::table('accounts')->where('tenant_id', $tenantId)->where('acc_no', '2101')->count());
        self::assertSame(1, DB::table('account_templates')->where('acc_no', '2101')->count());
    }

    public function test_conflict_in_any_tenant_rolls_back_all_changes(): void
    {
        $firstTenantId = $this->createTenant('Valid tenant');
        $supplierId = $this->createAccount($firstTenantId, [
            'acc_no' => '2101-01',
            'name' => 'Supplier One',
            'type' => 'خصوم',
            'is_supplier_account' => true,
        ]);

        $secondTenantId = $this->createTenant('Conflicting tenant');
        $this->createAccount($secondTenantId, [
            'acc_no' => '2101',
            'name' => self::ROOT_NAME,
            'type' => 'أصول',
        ]);

        try {
            $this->migration()->up();
            self::fail('Expected a conflicting 2101 root to stop the migration.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('conflicts with the required active liability root', $exception->getMessage());
        }

        self::assertSame(0, DB::table('accounts')->where('tenant_id', $firstTenantId)->where('acc_no', '2101')->count());
        self::assertSame(0, DB::table('account_templates')->where('acc_no', '2101')->count());
        self::assertNull(DB::table('accounts')->where('id', $supplierId)->value('parent_account_id'));
        self::assertSame(
            'أصول',
            DB::table('accounts')->where('tenant_id', $secondTenantId)->where('acc_no', '2101')->value('type'),
        );
    }

    private function createTenant(string $name): int
    {
        return (int) DB::table('tenants')->insertGetId(['name' => $name]);
    }

    private function createAccount(int $tenantId, array $attributes): int
    {
        return (int) DB::table('accounts')->insertGetId($attributes + [
            'tenant_id' => $tenantId,
            'opening_balance' => 0,
            'budget' => 0,
            'is_system' => false,
            'is_active' => true,
            'is_cashbox' => false,
            'parent_account_id' => null,
            'is_supplier_account' => false,
            'is_supplier_payables_parent' => false,
            'is_supplier_payables_parent_generated' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_11_000001_restore_supplier_root_accounts.php');
    }
}
