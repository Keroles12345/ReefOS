<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('unit', 40);
            $table->decimal('quantity_on_hand', 15, 3)->default(0);
            $table->decimal('carrying_value', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'name'], 'inventory_items_tenant_name_index');
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('counter_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('movement_type', 12);
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('total_cost', 15, 2);
            $table->date('transaction_date');
            $table->string('region', 100);
            $table->string('reference_number', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('request_key', 36);
            $table->char('request_hash', 64);
            $table->timestamps();

            $table->unique(['tenant_id', 'request_key'], 'inventory_movement_tenant_request_unique');
            $table->index(['tenant_id', 'inventory_item_id', 'transaction_date'], 'inventory_movement_item_date_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_movements') && DB::table('inventory_movements')->exists()) {
            throw new RuntimeException('Inventory accounting history exists; refusing to remove its schema.');
        }

        if (Schema::hasTable('inventory_items') && DB::table('inventory_items')->exists()) {
            throw new RuntimeException('Inventory items exist; refusing to remove their schema.');
        }

        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_items');
    }
};
