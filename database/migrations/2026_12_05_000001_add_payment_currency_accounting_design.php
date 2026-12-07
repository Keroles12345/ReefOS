<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const NEW_PAYMENT_COLUMNS = [
        'payment_method',
        'currency_id',
        'account_id',
        'booking_amount',
        'booking_amount_rounding_residual',
        'base_amount',
        'applied_base_amount',
        'unapplied_base_amount',
        'exchange_rate',
        'batch_id',
        'journal_entry_id',
    ];

    private const NEW_REFUND_COLUMNS = [
        'base_amount',
        'exchange_rate',
        'journal_entry_id',
    ];

    private const NEW_JOURNAL_LINE_COLUMNS = [
        'currency_id',
        'currency_amount',
        'exchange_rate',
    ];

    public function up(): void
    {
        $this->requireTables([
            'tenants',
            'accounts',
            'currencies',
            'operations',
            'journal_entries',
            'journal_lines',
            'payments',
            'payment_refunds',
        ]);
        $this->requireColumns('accounts', ['id', 'tenant_id']);
        $this->requireColumns('operations', ['id', 'tenant_id']);
        $this->requireColumns('journal_entries', ['id', 'tenant_id']);
        $this->requireColumns('payments', ['id', 'tenant_id', 'operation_id']);
        $this->requireColumns('payment_refunds', ['id', 'tenant_id', 'payment_id']);
        $this->requireColumns('journal_lines', ['id']);

        if (! Schema::hasColumn('accounts', 'currency_id')) {
            Schema::table('accounts', function (Blueprint $table): void {
                $table->foreignId('currency_id')->nullable()
                    ->constrained('currencies')->restrictOnDelete();
            });
        }

        $this->createPaymentMethodAccounts();
        $this->createPaymentAccountSettings();
        $this->createPaymentBatches();
        $this->addPaymentColumns();
        $this->addRefundColumns();
        $this->addJournalLineColumns();
    }

    public function down(): void
    {
        $this->refuseRollbackWithFinancialData();

        if (Schema::hasTable('payment_refunds')) {
            $this->dropForeignIfPresent('payment_refunds', 'payment_refunds_journal_entry_id_foreign');
            $this->dropIndexIfPresent('payment_refunds', 'payment_refunds_tenant_journal_entry_unique');
            foreach (self::NEW_REFUND_COLUMNS as $column) {
                if (Schema::hasColumn('payment_refunds', $column)) {
                    Schema::table('payment_refunds', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('payments')) {
            $this->dropForeignIfPresent('payments', 'payments_currency_id_foreign');
            $this->dropForeignIfPresent('payments', 'payments_account_id_foreign');
            $this->dropForeignIfPresent('payments', 'payments_batch_id_foreign');
            $this->dropForeignIfPresent('payments', 'payments_journal_entry_id_foreign');
            $this->dropIndexIfPresent('payments', 'payments_tenant_journal_entry_unique');
            $this->dropRegularIndexIfPresent('payments', 'payments_tenant_batch_index');
            foreach (self::NEW_PAYMENT_COLUMNS as $column) {
                if (Schema::hasColumn('payments', $column)) {
                    Schema::table('payments', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('journal_lines')) {
            $this->dropForeignIfPresent('journal_lines', 'journal_lines_currency_id_foreign');
            foreach (self::NEW_JOURNAL_LINE_COLUMNS as $column) {
                if (Schema::hasColumn('journal_lines', $column)) {
                    Schema::table('journal_lines', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('accounts') && Schema::hasColumn('accounts', 'currency_id')) {
            $this->dropForeignIfPresent('accounts', 'accounts_currency_id_foreign');
            Schema::table('accounts', function (Blueprint $table): void {
                $table->dropColumn('currency_id');
            });
        }

        Schema::dropIfExists('payment_batches');
        Schema::dropIfExists('payment_account_settings');
        Schema::dropIfExists('payment_method_accounts');
    }

    private function createPaymentMethodAccounts(): void
    {
        if (! Schema::hasTable('payment_method_accounts')) {
            Schema::create('payment_method_accounts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->string('payment_method', 40);
                $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
                $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(
                    ['tenant_id', 'payment_method', 'currency_id'],
                    'payment_method_accounts_tenant_method_currency_unique',
                );
                $table->index(
                    ['tenant_id', 'account_id'],
                    'payment_method_accounts_tenant_account_index',
                );
            });

            return;
        }

        $this->requireColumns('payment_method_accounts', [
            'id', 'tenant_id', 'payment_method', 'currency_id', 'account_id', 'is_active',
        ]);
    }

    private function createPaymentAccountSettings(): void
    {
        if (! Schema::hasTable('payment_account_settings')) {
            Schema::create('payment_account_settings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->foreignId('customer_advances_account_id')
                    ->constrained('accounts')->restrictOnDelete();
                $table->foreignId('sales_returns_account_id')
                    ->constrained('accounts')->restrictOnDelete();
                $table->foreignId('fx_gain_account_id')
                    ->constrained('accounts')->restrictOnDelete();
                $table->foreignId('fx_loss_account_id')
                    ->constrained('accounts')->restrictOnDelete();
                $table->timestamps();
                $table->unique('tenant_id', 'payment_account_settings_tenant_unique');
            });

            return;
        }

        $this->requireColumns('payment_account_settings', [
            'id',
            'tenant_id',
            'customer_advances_account_id',
            'sales_returns_account_id',
            'fx_gain_account_id',
            'fx_loss_account_id',
        ]);
    }

    private function createPaymentBatches(): void
    {
        if (! Schema::hasTable('payment_batches')) {
            Schema::create('payment_batches', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->foreignId('operation_id')->constrained('operations')->restrictOnDelete();
                $table->char('idempotency_key_hash', 64);
                $table->char('request_hash', 64);
                $table->string('status', 30)->default('processing');
                $table->json('response_body')->nullable();
                $table->unsignedSmallInteger('response_status')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(
                    ['tenant_id', 'idempotency_key_hash'],
                    'payment_batches_tenant_idempotency_unique',
                );
                $table->index(
                    ['tenant_id', 'operation_id', 'created_at'],
                    'payment_batches_tenant_operation_created_index',
                );
            });

            return;
        }

        $this->requireColumns('payment_batches', [
            'id',
            'tenant_id',
            'operation_id',
            'idempotency_key_hash',
            'request_hash',
            'status',
        ]);
    }

    private function addPaymentColumns(): void
    {
        $add = array_values(array_filter(
            self::NEW_PAYMENT_COLUMNS,
            fn (string $column): bool => ! Schema::hasColumn('payments', $column),
        ));

        if ($add !== []) {
            Schema::table('payments', function (Blueprint $table) use ($add): void {
                foreach ($add as $column) {
                    switch ($column) {
                        case 'payment_method':
                            $table->string($column, 40)->nullable();
                            break;
                        case 'currency_id':
                            $table->foreignId($column)->nullable()
                                ->constrained('currencies')->restrictOnDelete();
                            break;
                        case 'account_id':
                            $table->foreignId($column)->nullable()
                                ->constrained('accounts')->restrictOnDelete();
                            break;
                        case 'booking_amount':
                        case 'base_amount':
                        case 'applied_base_amount':
                        case 'unapplied_base_amount':
                            $table->decimal($column, 15, 2)->nullable();
                            break;
                        case 'booking_amount_rounding_residual':
                            $table->decimal($column, 15, 8)->nullable();
                            break;
                        case 'exchange_rate':
                            $table->decimal($column, 15, 6)->nullable();
                            break;
                        case 'batch_id':
                            $table->foreignId($column)->nullable()
                                ->constrained('payment_batches')->restrictOnDelete();
                            break;
                        case 'journal_entry_id':
                            $table->foreignId($column)->nullable()
                                ->constrained('journal_entries')->restrictOnDelete();
                            break;
                    }
                }
            });
        }

        if (! Schema::hasIndex('payments', ['tenant_id', 'journal_entry_id'], 'unique')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->unique(
                    ['tenant_id', 'journal_entry_id'],
                    'payments_tenant_journal_entry_unique',
                );
            });
        }

        if (! Schema::hasIndex('payments', ['tenant_id', 'batch_id'])) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->index(['tenant_id', 'batch_id'], 'payments_tenant_batch_index');
            });
        }
    }

    private function addRefundColumns(): void
    {
        $add = array_values(array_filter(
            self::NEW_REFUND_COLUMNS,
            fn (string $column): bool => ! Schema::hasColumn('payment_refunds', $column),
        ));

        if ($add !== []) {
            Schema::table('payment_refunds', function (Blueprint $table) use ($add): void {
                foreach ($add as $column) {
                    if ($column === 'base_amount') {
                        $table->decimal($column, 15, 2)->nullable();
                    } elseif ($column === 'exchange_rate') {
                        $table->decimal($column, 15, 6)->nullable();
                    } else {
                        $table->foreignId($column)->nullable()
                            ->constrained('journal_entries')->restrictOnDelete();
                    }
                }
            });
        }

        if (! Schema::hasIndex('payment_refunds', ['tenant_id', 'journal_entry_id'], 'unique')) {
            Schema::table('payment_refunds', function (Blueprint $table): void {
                $table->unique(
                    ['tenant_id', 'journal_entry_id'],
                    'payment_refunds_tenant_journal_entry_unique',
                );
            });
        }
    }

    private function addJournalLineColumns(): void
    {
        $add = array_values(array_filter(
            self::NEW_JOURNAL_LINE_COLUMNS,
            fn (string $column): bool => ! Schema::hasColumn('journal_lines', $column),
        ));

        if ($add === []) {
            return;
        }

        Schema::table('journal_lines', function (Blueprint $table) use ($add): void {
            foreach ($add as $column) {
                if ($column === 'currency_id') {
                    $table->foreignId($column)->nullable()
                        ->constrained('currencies')->restrictOnDelete();
                } elseif ($column === 'currency_amount') {
                    $table->decimal($column, 15, 2)->nullable();
                } else {
                    $table->decimal($column, 15, 6)->nullable();
                }
            }
        });
    }

    private function refuseRollbackWithFinancialData(): void
    {
        foreach ([
            'payment_method_accounts' => 'Payment method mappings exist; refusing to remove them.',
            'payment_account_settings' => 'Payment account settings exist; refusing to remove them.',
            'payment_batches' => 'Payment batches exist; refusing to remove them.',
        ] as $table => $message) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException($message);
            }
        }

        $this->refuseWhenPopulated(
            'accounts',
            ['currency_id'],
            'Account currency designations exist; refusing to remove the schema.',
        );
        $this->refuseWhenPopulated(
            'payments',
            self::NEW_PAYMENT_COLUMNS,
            'Payment tender or journal history exists; refusing to remove the schema.',
        );
        $this->refuseWhenPopulated(
            'payment_refunds',
            self::NEW_REFUND_COLUMNS,
            'Refund base-currency or journal history exists; refusing to remove the schema.',
        );
        $this->refuseWhenPopulated(
            'journal_lines',
            self::NEW_JOURNAL_LINE_COLUMNS,
            'Transaction-currency journal history exists; refusing to remove the schema.',
        );
    }

    private function refuseWhenPopulated(string $table, array $columns, string $message): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $column) {
            if (Schema::hasColumn($table, $column)
                && DB::table($table)->whereNotNull($column)->exists()) {
                throw new RuntimeException($message);
            }
        }
    }

    private function requireTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Required table [{$table}] is missing; cannot apply the payment accounting design."
                );
            }
        }
    }

    private function requireColumns(string $table, array $columns): void
    {
        $missing = array_values(array_filter(
            $columns,
            fn (string $column): bool => ! Schema::hasColumn($table, $column),
        ));

        if ($missing !== []) {
            throw new RuntimeException(
                "Required columns are missing from [{$table}]: ".implode(', ', $missing).'.'
            );
        }
    }

    private function dropForeignIfPresent(string $table, string $name): void
    {
        if (Schema::hasTable($table)) {
            Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropForeign($name);
            });
        }
    }

    private function dropIndexIfPresent(string $table, string $name): void
    {
        if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
            Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropUnique($name);
            });
        }
    }

    private function dropRegularIndexIfPresent(string $table, string $name): void
    {
        if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
            Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropIndex($name);
            });
        }
    }
};
