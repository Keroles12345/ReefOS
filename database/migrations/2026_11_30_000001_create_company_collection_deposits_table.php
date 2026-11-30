<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_collection_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('deposit_date');
            $table->string('region');
            $table->string('request_key');
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->unique()
                ->constrained('journal_entries')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'request_key']);
            $table->index(['tenant_id', 'company_id', 'deposit_date']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('company_collection_deposits')
            && DB::table('company_collection_deposits')->exists()) {
            throw new RuntimeException(
                'Refusing to drop company_collection_deposits because it contains durable settlement records.'
            );
        }

        Schema::dropIfExists('company_collection_deposits');
    }
};
