<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class TenantTicketCustomerEmailOutboxMigrationTest extends TestCase
{
    protected function tearDown(): void
    {
        Schema::dropIfExists('customer_ticket_email_deliveries');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('operations');
        Schema::dropIfExists('tenants');

        parent::tearDown();
    }

    public function test_existing_ticket_tenant_column_and_constraints_are_reused_idempotently(): void
    {
        $this->createBaseTables(true, true, true);
        $tenantId = $this->createTenantAndOperation();
        DB::table('tickets')->insert([
            'tenant_id' => $tenantId,
            'operation_id' => 1,
            'ticket_code' => 'EXISTING-1',
        ]);

        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $migration->down();

        self::assertSame($tenantId, DB::table('tickets')->value('tenant_id'));
        self::assertTrue(Schema::hasColumn('tickets', 'tenant_id'));
        self::assertTrue(Schema::hasIndex('tickets', 'tickets_tenant_operation_idx'));
        self::assertTrue($this->hasForeignKey('tickets', 'tenant_id', 'tenants'));
        self::assertTrue(Schema::hasTable('customer_ticket_email_deliveries'));
    }

    public function test_missing_ticket_tenant_column_is_added_and_backfilled_from_operations(): void
    {
        $this->createBaseTables(false, false, false);
        $tenantId = $this->createTenantAndOperation();
        DB::table('tickets')->insert([
            'operation_id' => 1,
            'ticket_code' => 'LEGACY-1',
        ]);

        $this->migration()->up();

        self::assertSame($tenantId, DB::table('tickets')->value('tenant_id'));
        self::assertTrue(Schema::hasIndex('tickets', 'tickets_tenant_operation_idx'));
        self::assertTrue($this->hasForeignKey('tickets', 'tenant_id', 'tenants'));
    }

    public function test_existing_ticket_tenant_column_gets_missing_foreign_key_and_index(): void
    {
        $this->createBaseTables(true, false, false);
        $tenantId = $this->createTenantAndOperation();
        DB::table('tickets')->insert([
            'tenant_id' => null,
            'operation_id' => 1,
            'ticket_code' => 'LEGACY-2',
        ]);

        $this->migration()->up();

        self::assertSame($tenantId, DB::table('tickets')->value('tenant_id'));
        self::assertTrue(Schema::hasIndex('tickets', 'tickets_tenant_operation_idx'));
        self::assertTrue($this->hasForeignKey('tickets', 'tenant_id', 'tenants'));
    }

    public function test_existing_delivery_table_is_preserved_and_completed_safely(): void
    {
        $this->createBaseTables(true, true, true);
        $tenantId = $this->createTenantAndOperation();
        DB::table('tickets')->insert([
            'tenant_id' => $tenantId,
            'operation_id' => 1,
            'ticket_code' => 'DELIVERY-TICKET',
        ]);
        $this->createDeliveryTable(false);
        DB::table('customer_ticket_email_deliveries')->insert([
            'tenant_id' => $tenantId,
            'operation_id' => 1,
            'ticket_id' => 1,
            'event_type' => 'created',
            'recipient' => 'customer@example.test',
            'status' => 'sent',
            'attempt_count' => 1,
        ]);

        $migration = $this->migration();
        $migration->up();
        $migration->up();

        self::assertSame(1, DB::table('customer_ticket_email_deliveries')->count());
        self::assertSame('sent', DB::table('customer_ticket_email_deliveries')->value('status'));
        self::assertTrue(Schema::hasIndex(
            'customer_ticket_email_deliveries',
            'customer_ticket_email_event_unique',
            'unique',
        ));
        self::assertTrue($this->hasForeignKey(
            'customer_ticket_email_deliveries',
            'tenant_id',
            'tenants',
        ));
        self::assertTrue($this->hasForeignKey(
            'customer_ticket_email_deliveries',
            'operation_id',
            'operations',
        ));
        self::assertTrue($this->hasForeignKey(
            'customer_ticket_email_deliveries',
            'ticket_id',
            'tickets',
        ));
    }

    public function test_incompatible_existing_delivery_table_fails_before_ticket_schema_changes(): void
    {
        $this->createBaseTables(false, false, false);
        Schema::create('customer_ticket_email_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
        });

        try {
            $this->migration()->up();
            self::fail('An incompatible existing outbox table must not be silently adopted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('incompatible schema', $exception->getMessage());
        }

        self::assertFalse(Schema::hasColumn('tickets', 'tenant_id'));
        self::assertSame(0, DB::table('customer_ticket_email_deliveries')->count());
    }

    private function createBaseTables(bool $withTenantColumn, bool $withForeignKey, bool $withIndex): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
        });
        Schema::create('tickets', function (Blueprint $table) use (
            $withTenantColumn,
            $withForeignKey,
            $withIndex,
        ): void {
            $table->id();
            if ($withTenantColumn) {
                $table->unsignedBigInteger('tenant_id')->nullable();
            }
            $table->unsignedBigInteger('operation_id');
            $table->string('ticket_code');
            if ($withForeignKey) {
                $table->foreign('tenant_id')->references('id')->on('tenants')->nullOnDelete();
            }
            if ($withIndex) {
                $table->index(['tenant_id', 'operation_id'], 'tickets_tenant_operation_idx');
            }
        });
    }

    private function createDeliveryTable(bool $withConstraints): void
    {
        Schema::create('customer_ticket_email_deliveries', function (Blueprint $table) use ($withConstraints): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('operation_id');
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->string('event_type', 40);
            $table->string('recipient', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            if ($withConstraints) {
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
                $table->foreign('ticket_id')->references('id')->on('tickets')->nullOnDelete();
                $table->unique(
                    ['tenant_id', 'operation_id', 'event_type'],
                    'customer_ticket_email_event_unique',
                );
                $table->index(
                    ['tenant_id', 'status', 'queued_at'],
                    'customer_ticket_email_recovery_idx',
                );
                $table->index(
                    ['tenant_id', 'operation_id'],
                    'customer_ticket_email_booking_idx',
                );
            }
        });
    }

    private function createTenantAndOperation(): int
    {
        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Migration tenant']);
        DB::table('operations')->insert([
            'id' => 1,
            'tenant_id' => $tenantId,
        ]);

        return $tenantId;
    }

    private function hasForeignKey(string $table, string $column, string $referencedTable): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === $referencedTable
                && $foreignKey['foreign_columns'] === ['id']) {
                return true;
            }
        }

        return false;
    }

    private function migration(): object
    {
        return require database_path(
            'migrations/2026_11_30_210000_add_tenant_ticket_customer_email_outbox.php'
        );
    }
}
