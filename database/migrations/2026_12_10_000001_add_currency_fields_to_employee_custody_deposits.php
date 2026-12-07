<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_custody_deposits') || ! Schema::hasTable('currencies')) {
            throw new RuntimeException('Employee custody currency migration requires the deposits and currencies tables.');
        }

        $egpCurrencyId = DB::table('currencies')->where('code', 'EGP')->value('id');
        if ($egpCurrencyId === null) {
            throw new RuntimeException('Employee custody currency migration requires an EGP currency.');
        }

        Schema::table('employee_custody_deposits', function (Blueprint $table): void {
            if (! Schema::hasColumn('employee_custody_deposits', 'currency_id')) {
                $table->foreignId('currency_id')->nullable()->constrained('currencies')->restrictOnDelete();
            }
            if (! Schema::hasColumn('employee_custody_deposits', 'cash_account_id')) {
                $table->unsignedBigInteger('cash_account_id')->nullable();
            }
            if (! Schema::hasColumn('employee_custody_deposits', 'base_amount')) {
                $table->decimal('base_amount', 15, 2)->nullable();
            }
            if (! Schema::hasColumn('employee_custody_deposits', 'exchange_rate')) {
                $table->decimal('exchange_rate', 15, 6)->nullable();
            }
        });

        DB::table('employee_custody_deposits')->whereNull('currency_id')->update([
            'currency_id' => $egpCurrencyId,
        ]);
        DB::table('employee_custody_deposits')->whereNull('base_amount')->update([
            'base_amount' => DB::raw('amount'),
        ]);
        DB::table('employee_custody_deposits')->whereNull('exchange_rate')->update([
            'exchange_rate' => 1,
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('Employee custody currency history is financial data; this migration is forward-only.');
    }
};
