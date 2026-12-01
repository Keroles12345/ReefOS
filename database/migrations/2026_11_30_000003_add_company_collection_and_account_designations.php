<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('company_collection_deposits')) {
            throw new RuntimeException(
                'company_collection_deposits must exist before its additive schema reconciliation runs.'
            );
        }

        $requiredLegacyColumns = ['tenant_id', 'company_id', 'amount', 'deposit_date', 'region', 'request_key'];
        $missingLegacyColumns = array_values(array_filter(
            $requiredLegacyColumns,
            fn (string $column): bool => ! Schema::hasColumn('company_collection_deposits', $column),
        ));
        if ($missingLegacyColumns !== []) {
            throw new RuntimeException(
                'Cannot safely infer required legacy company_collection_deposits columns: '
                .implode(', ', $missingLegacyColumns).'.'
            );
        }

        $addCurrencyId = ! Schema::hasColumn('company_collection_deposits', 'currency_id');
        $addSourceAccountId = ! Schema::hasColumn('company_collection_deposits', 'source_account_id');
        $addDestinationAccountId = ! Schema::hasColumn('company_collection_deposits', 'destination_account_id');
        $addReferenceNumber = ! Schema::hasColumn('company_collection_deposits', 'reference_number');
        $addReceivedBy = ! Schema::hasColumn('company_collection_deposits', 'received_by');
        $addJournalEntryId = ! Schema::hasColumn('company_collection_deposits', 'journal_entry_id');
        $addNotes = ! Schema::hasColumn('company_collection_deposits', 'notes');
        $addCreatedAt = ! Schema::hasColumn('company_collection_deposits', 'created_at');
        $addUpdatedAt = ! Schema::hasColumn('company_collection_deposits', 'updated_at');

        if ($addCurrencyId || $addSourceAccountId || $addDestinationAccountId || $addReferenceNumber
            || $addReceivedBy || $addJournalEntryId || $addNotes || $addCreatedAt || $addUpdatedAt) {
            Schema::table('company_collection_deposits', function (Blueprint $table) use (
                $addCurrencyId,
                $addSourceAccountId,
                $addDestinationAccountId,
                $addReferenceNumber,
                $addReceivedBy,
                $addJournalEntryId,
                $addNotes,
                $addCreatedAt,
                $addUpdatedAt,
            ): void {
                if ($addCurrencyId) {
                    $table->foreignId('currency_id')->nullable()
                        ->constrained('currencies')->restrictOnDelete();
                }
                if ($addSourceAccountId) {
                    $table->foreignId('source_account_id')->nullable()
                        ->constrained('accounts')->restrictOnDelete();
                }
                if ($addDestinationAccountId) {
                    $table->foreignId('destination_account_id')->nullable()
                        ->constrained('accounts')->restrictOnDelete();
                }
                if ($addReferenceNumber) {
                    $table->string('reference_number', 120)->nullable();
                }
                if ($addReceivedBy) {
                    $table->foreignId('received_by')->nullable()
                        ->constrained('users')->nullOnDelete();
                }
                if ($addJournalEntryId) {
                    $table->foreignId('journal_entry_id')->nullable()
                        ->constrained('journal_entries')->restrictOnDelete();
                }
                if ($addNotes) {
                    $table->text('notes')->nullable();
                }
                if ($addCreatedAt) {
                    $table->timestamp('created_at')->nullable();
                }
                if ($addUpdatedAt) {
                    $table->timestamp('updated_at')->nullable();
                }
            });
        }

        if (! Schema::hasColumn('accounts', 'is_cashbox')
            || ! Schema::hasColumn('accounts', 'is_active')) {
            $addCashbox = ! Schema::hasColumn('accounts', 'is_cashbox');
            $addActive = ! Schema::hasColumn('accounts', 'is_active');
            Schema::table('accounts', function (Blueprint $table) use ($addCashbox, $addActive): void {
                if ($addCashbox) {
                    $table->boolean('is_cashbox')->default(false);
                }
                if ($addActive) {
                    $table->boolean('is_active')->default(true);
                }
            });
        }

        if (Schema::hasColumn('company_collection_deposits', 'tenant_id')
            && Schema::hasColumn('company_collection_deposits', 'request_key')
            && ! Schema::hasIndex('company_collection_deposits', ['tenant_id', 'request_key'], 'unique')) {
            $hasDuplicateRequestKeys = DB::table('company_collection_deposits')
                ->whereNotNull('tenant_id')
                ->whereNotNull('request_key')
                ->select('tenant_id', 'request_key')
                ->groupBy('tenant_id', 'request_key')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($hasDuplicateRequestKeys) {
                throw new RuntimeException(
                    'Duplicate tenant/request keys exist in company_collection_deposits; resolve them before adding the unique index.'
                );
            }

            Schema::table('company_collection_deposits', function (Blueprint $table): void {
                $table->unique(
                    ['tenant_id', 'request_key'],
                    'company_collection_deposits_tenant_request_unique',
                );
            });
        }

        if (Schema::hasColumn('company_collection_deposits', 'journal_entry_id')
            && ! Schema::hasIndex('company_collection_deposits', ['journal_entry_id'], 'unique')) {
            $hasDuplicateJournalEntries = DB::table('company_collection_deposits')
                ->whereNotNull('journal_entry_id')
                ->select('journal_entry_id')
                ->groupBy('journal_entry_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($hasDuplicateJournalEntries) {
                throw new RuntimeException(
                    'Duplicate journal_entry_id values exist in company_collection_deposits; resolve them before adding the unique index.'
                );
            }

            Schema::table('company_collection_deposits', function (Blueprint $table): void {
                $table->unique(
                    'journal_entry_id',
                    'company_collection_deposits_journal_entry_unique',
                );
            });
        }

        if (Schema::hasColumn('company_collection_deposits', 'tenant_id')
            && Schema::hasColumn('company_collection_deposits', 'company_id')
            && Schema::hasColumn('company_collection_deposits', 'deposit_date')
            && ! Schema::hasIndex('company_collection_deposits', ['tenant_id', 'company_id', 'deposit_date'])) {
            Schema::table('company_collection_deposits', function (Blueprint $table): void {
                $table->index(
                    ['tenant_id', 'company_id', 'deposit_date'],
                    'company_collection_deposits_company_date_index',
                );
            });
        }
    }

    public function down(): void
    {
        // Keep the additive ledger fields and account designations after durable entries exist.
    }
};
