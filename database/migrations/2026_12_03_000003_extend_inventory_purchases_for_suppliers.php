<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->foreignId('supplier_id')->nullable()
                ->after('counter_account_id')
                ->constrained('suppliers')->restrictOnDelete();
            $table->string('payment_method', 10)->default('cash')->after('movement_type');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn('payment_method');
        });
    }
};
