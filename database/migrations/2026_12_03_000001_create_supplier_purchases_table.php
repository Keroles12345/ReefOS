<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('cash_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('liability_transaction_id')->nullable()
                ->constrained('supplier_transactions')->restrictOnDelete();
            $table->foreignId('payment_transaction_id')->nullable()
                ->constrained('supplier_transactions')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference_number', 120)->nullable();
            $table->date('purchase_date');
            $table->string('payment_method', 10);
            $table->decimal('amount', 15, 2);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->string('status', 20)->default('unpaid');
            $table->string('currency_code', 10)->default('EGP');
            $table->string('region', 100);
            $table->text('notes')->nullable();
            $table->string('request_key', 36);
            $table->timestamps();

            $table->unique(['tenant_id', 'request_key'], 'supplier_purchases_tenant_request_unique');
            $table->unique(['tenant_id', 'supplier_id', 'reference_number'], 'supplier_purchases_reference_unique');
            $table->index(['tenant_id', 'supplier_id', 'purchase_date'], 'supplier_purchases_statement_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_purchases');
    }
};
