<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DELIVERY_TABLE = 'customer_ticket_email_deliveries';

    private const DELIVERY_COLUMNS = [
        'id',
        'tenant_id',
        'operation_id',
        'ticket_id',
        'event_type',
        'recipient',
        'status',
        'attempt_count',
        'queued_at',
        'processing_started_at',
        'sent_at',
        'last_error_code',
        'created_at',
        'updated_at',
    ];

    public function up(): void
    {
        foreach (['tenants', 'operations', 'tickets'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Required table {$table} does not exist.");
            }
        }

        if (! Schema::hasColumn('operations', 'tenant_id')
            || ! Schema::hasColumn('tickets', 'operation_id')) {
            throw new RuntimeException('Ticket tenant attribution columns are incomplete.');
        }

        $this->assertExistingDeliveryTableCompatible();

        if (! Schema::hasColumn('tickets', 'tenant_id')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->foreignId('tenant_id')->nullable()->after('id');
            });
        }

        $this->backfillTicketTenantIds();
        $this->ensureForeignKey('tickets', 'tenant_id', 'tenants', 'id', 'set null');
        $this->ensureIndex(
            'tickets',
            'tickets_tenant_operation_idx',
            ['tenant_id', 'operation_id'],
        );

        $this->ensureDeliveryTable();
    }

    public function down(): void
    {
        // Keep tenant attribution and delivery history; this migration may adopt existing schema.
    }

    private function backfillTicketTenantIds(): void
    {
        DB::table('tickets')
            ->whereNull('tenant_id')
            ->orderBy('id')
            ->chunkById(500, function ($tickets): void {
                $operationIds = $tickets->pluck('operation_id')->filter()->unique()->values();
                if ($operationIds->isEmpty()) {
                    return;
                }

                $tenantIds = DB::table('operations')
                    ->whereIn('id', $operationIds)
                    ->pluck('tenant_id', 'id');

                foreach ($tickets as $ticket) {
                    $tenantId = $tenantIds->get($ticket->operation_id);
                    if ($tenantId !== null) {
                        DB::table('tickets')
                            ->where('id', $ticket->id)
                            ->whereNull('tenant_id')
                            ->update(['tenant_id' => $tenantId]);
                    }
                }
            });
    }

    private function ensureDeliveryTable(): void
    {
        if (! Schema::hasTable(self::DELIVERY_TABLE)) {
            Schema::create(self::DELIVERY_TABLE, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('operation_id')->constrained('operations')->restrictOnDelete();
                $table->foreignId('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
                $table->string('event_type', 40);
                $table->string('recipient', 255)->nullable();
                $table->string('status', 20)->default('pending');
                $table->unsignedSmallInteger('attempt_count')->default(0);
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('processing_started_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->string('last_error_code', 64)->nullable();
                $table->timestamps();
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
            });

            return;
        }

        $this->assertExistingDeliveryTableCompatible();
        $this->ensureForeignKey(self::DELIVERY_TABLE, 'tenant_id', 'tenants', 'id', 'cascade');
        $this->ensureForeignKey(self::DELIVERY_TABLE, 'operation_id', 'operations', 'id', 'restrict');
        $this->ensureForeignKey(self::DELIVERY_TABLE, 'ticket_id', 'tickets', 'id', 'set null');
        $this->ensureIndex(
            self::DELIVERY_TABLE,
            'customer_ticket_email_event_unique',
            ['tenant_id', 'operation_id', 'event_type'],
            true,
        );
        $this->ensureIndex(
            self::DELIVERY_TABLE,
            'customer_ticket_email_recovery_idx',
            ['tenant_id', 'status', 'queued_at'],
        );
        $this->ensureIndex(
            self::DELIVERY_TABLE,
            'customer_ticket_email_booking_idx',
            ['tenant_id', 'operation_id'],
        );
    }

    private function assertExistingDeliveryTableCompatible(): void
    {
        if (! Schema::hasTable(self::DELIVERY_TABLE)) {
            return;
        }

        $columns = Schema::getColumnListing(self::DELIVERY_TABLE);
        $missingColumns = array_values(array_diff(self::DELIVERY_COLUMNS, $columns));
        if ($missingColumns !== []) {
            throw new RuntimeException(
                self::DELIVERY_TABLE.' exists with an incompatible schema; missing columns: '
                .implode(', ', $missingColumns).'.'
            );
        }

        $columnDetails = collect(Schema::getColumns(self::DELIVERY_TABLE))->keyBy('name');
        foreach (['tenant_id', 'operation_id', 'event_type', 'status', 'attempt_count'] as $requiredColumn) {
            if ($columnDetails->get($requiredColumn)['nullable'] ?? true) {
                throw new RuntimeException(
                    self::DELIVERY_TABLE." column {$requiredColumn} must be non-nullable."
                );
            }
        }
    }

    private function ensureForeignKey(
        string $tableName,
        string $column,
        string $referencedTable,
        string $referencedColumn,
        string $onDelete,
    ): void {
        $foreignKeys = Schema::getForeignKeys($tableName);
        foreach ($foreignKeys as $foreignKey) {
            if (! in_array($column, $foreignKey['columns'], true)) {
                continue;
            }

            if ($foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === $referencedTable
                && $foreignKey['foreign_columns'] === [$referencedColumn]) {
                return;
            }

            throw new RuntimeException(
                "{$tableName}.{$column} has an incompatible foreign key."
            );
        }

        $hasOrphans = DB::table($tableName.' as source')
            ->whereNotNull('source.'.$column)
            ->whereNotExists(function ($query) use ($referencedTable, $referencedColumn, $column): void {
                $query->selectRaw('1')
                    ->from($referencedTable.' as referenced')
                    ->whereColumn('referenced.'.$referencedColumn, 'source.'.$column);
            })
            ->exists();
        if ($hasOrphans) {
            throw new RuntimeException(
                "Cannot add {$tableName}.{$column} foreign key; existing references are invalid."
            );
        }

        $constraintName = $tableName.'_'.$column.'_foreign';
        Schema::table($tableName, function (Blueprint $table) use (
            $column,
            $referencedTable,
            $referencedColumn,
            $onDelete,
            $constraintName,
        ): void {
            $table->foreign($column, $constraintName)
                ->references($referencedColumn)
                ->on($referencedTable)
                ->onDelete($onDelete);
        });
    }

    private function ensureIndex(
        string $tableName,
        string $indexName,
        array $columns,
        bool $unique = false,
    ): void {
        $indexes = Schema::getIndexes($tableName);
        foreach ($indexes as $index) {
            if ($index['name'] === $indexName) {
                if ($index['columns'] !== $columns || (bool) $index['unique'] !== $unique) {
                    throw new RuntimeException(
                        "{$tableName} index {$indexName} exists with incompatible columns or uniqueness."
                    );
                }

                return;
            }
        }

        foreach ($indexes as $index) {
            if ($index['columns'] === $columns && (! $unique || (bool) $index['unique'])) {
                return;
            }
        }

        if ($unique) {
            $hasDuplicates = DB::table($tableName)
                ->select($columns)
                ->groupBy($columns)
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($hasDuplicates) {
                throw new RuntimeException(
                    "Cannot add unique index {$indexName}; duplicate rows already exist."
                );
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName, $unique): void {
            if ($unique) {
                $table->unique($columns, $indexName);

                return;
            }

            $table->index($columns, $indexName);
        });
    }
};
