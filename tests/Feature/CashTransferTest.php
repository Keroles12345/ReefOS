<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CashTransferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('password_hash')->nullable();
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type']);
        });
        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->decimal('exchange_rate', 15, 6)->default(1);
            $table->boolean('is_active')->default(true);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('acc_no');
            $table->string('name');
            $table->string('type');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('tenant_currency_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('currency_id');
            $table->decimal('exchange_rate', 15, 6);
            $table->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('movement_no');
            $table->date('entry_date');
            $table->text('description')->nullable();
            $table->string('region');
            $table->string('status');
            $table->string('entry_type');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'movement_no']);
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('account_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('currency_amount', 15, 2)->nullable();
            $table->decimal('exchange_rate', 15, 6)->nullable();
        });
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('user')->nullable();
            $table->string('action')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'audit_log', 'journal_lines', 'journal_entries', 'tenant_currency_rates',
            'regions', 'accounts', 'currencies', 'model_has_roles', 'role_has_permissions',
            'roles', 'model_has_permissions', 'permissions',
            'users', 'tenants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_transfer_posts_balanced_currency_aware_entry_and_replays_idempotently(): void
    {
        [$admin, $egp, $eur] = $this->fixture();
        $source = $this->account(1, '1001', $egp, true, true);
        $destination = $this->account(1, '1002', $egp, true, true);
        $this->actingAs($admin, 'admin');

        $this->postJson('/api/cash-transfers', $this->payload($source, $destination, '100.01'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
        $this->assertSame(0, DB::table('journal_entries')->count());

        $payload = $this->payload($source, $destination, '23.45');
        $response = $this->postJson('/api/cash-transfers', $payload)->assertCreated();
        $entryId = (int) $response->json('id');
        $this->assertSame('CASH-TRANSFER-'.$payload['idempotency_key'], $response->json('movement_no'));

        $entry = DB::table('journal_entries')->where('id', $entryId)->first();
        $lines = DB::table('journal_lines')->where('entry_id', $entryId)->orderBy('id')->get();
        $this->assertSame('posted', $entry->status);
        $this->assertSame(2, $lines->count());
        $this->assertSame(23.45, (float) $lines->sum('debit'));
        $this->assertSame(23.45, (float) $lines->sum('credit'));
        $this->assertSame((int) $egp, (int) $lines[0]->currency_id);
        $this->assertSame(23.45, (float) $lines[0]->currency_amount);
        $this->assertSame(1.0, (float) $lines[0]->exchange_rate);

        $this->postJson('/api/cash-transfers', $payload)
            ->assertOk()
            ->assertJsonPath('id', $entryId);
        $this->assertSame(1, DB::table('journal_entries')->where('movement_no', $response->json('movement_no'))->count());

        $this->postJson('/api/cash-transfers', array_merge(
            $this->payload($source, $destination, '80.00'),
            ['idempotency_key' => (string) \Illuminate\Support\Str::uuid()],
        ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
        $this->assertSame(1, DB::table('journal_entries')->count());

        $this->postJson('/api/cash-transfers', array_merge($payload, ['amount' => '24.00']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $eurSource = $this->account(1, '2001', $eur, true, true);
        $eurDestination = $this->account(1, '2002', $eur, true, true);
        DB::table('tenant_currency_rates')->insert([
            'tenant_id' => 1,
            'currency_id' => $eur,
            'exchange_rate' => 40.25,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $eurPayload = $this->payload($eurSource, $eurDestination, '2.50');
        $eurResponse = $this->postJson('/api/cash-transfers', $eurPayload)->assertCreated();
        $eurLines = DB::table('journal_lines')->where('entry_id', $eurResponse->json('id'))->get();
        $this->assertSame(100.63, (float) $eurLines->sum('debit'));
        $this->assertSame(100.63, (float) $eurLines->sum('credit'));
        $this->assertSame(2.5, (float) $eurLines[0]->currency_amount);
        $this->assertSame(40.25, (float) $eurLines[0]->exchange_rate);

        $gbp = DB::table('currencies')->insertGetId([
            'name' => 'Pound Sterling',
            'code' => 'GBP',
            'exchange_rate' => 47.5,
            'is_active' => true,
        ]);
        $gbpSource = $this->account(1, '3001', $gbp, true, true);
        $gbpDestination = $this->account(1, '3002', $gbp, true, true);
        $gbpPayload = $this->payload($gbpSource, $gbpDestination, '2.50');
        $gbpResponse = $this->postJson('/api/cash-transfers', $gbpPayload)->assertCreated();
        $gbpLines = DB::table('journal_lines')->where('entry_id', $gbpResponse->json('id'))->get();
        $this->assertSame(118.75, (float) $gbpLines->sum('debit'));
        $this->assertSame(47.5, (float) $gbpLines[0]->exchange_rate);
    }

    public function test_transfer_rejects_foreign_accounts_currency_mismatch_and_missing_permission(): void
    {
        [$admin, $egp, $eur] = $this->fixture();
        $source = $this->account(1, '1001', $egp, true, true);
        $foreign = $this->account(2, '1001', $egp, true, true);
        $otherCurrency = $this->account(1, '2001', $eur, true, true);
        $inactive = $this->account(1, '1003', $egp, true, false);
        $notCashbox = $this->account(1, '1004', $egp, false, true);
        DB::table('regions')->insert([
            'tenant_id' => 2, 'name' => 'Other tenant region', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = $this->payload($source, $foreign, '10.00');
        $this->actingAs($admin, 'admin')
            ->postJson('/api/cash-transfers', $payload)
            ->assertUnprocessable();

        $this->postJson('/api/cash-transfers', $this->payload($source, $otherCurrency, '10.00'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('destination_account_id');

        $this->postJson('/api/cash-transfers', $this->payload($source, $inactive, '10.00'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accounts');
        $this->postJson('/api/cash-transfers', $this->payload($source, $notCashbox, '10.00'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accounts');
        $foreignRegionPayload = $this->payload($source, $this->account(1, '1005', $egp, true, true), '10.00');
        $foreignRegionPayload['region'] = 'Other tenant region';
        $this->postJson('/api/cash-transfers', $foreignRegionPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('region');

        $admin->revokePermissionTo('system.journal.create');
        $admin->unsetRelation('permissions');
        $this->postJson('/api/cash-transfers', $this->payload($source, $this->account(1, '1002', $egp, true, true), '10.00'))
            ->assertForbidden();
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_transfer_rejects_converted_amount_above_journal_line_precision(): void
    {
        [$admin, , $eur] = $this->fixture();
        $source = $this->account(1, '2001', $eur, true, true);
        $destination = $this->account(1, '2002', $eur, true, true);
        DB::table('tenant_currency_rates')->insert([
            'tenant_id' => 1,
            'currency_id' => $eur,
            'exchange_rate' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('accounts')->where('id', $source)->update(['opening_balance' => '9999999999999.99']);

        $this->actingAs($admin, 'admin')
            ->postJson('/api/cash-transfers', $this->payload($source, $destination, '9999999999999.99'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    private function fixture(): array
    {
        DB::table('tenants')->insert(['id' => 1, 'name' => 'Tenant one', 'status' => true]);
        DB::table('tenants')->insert(['id' => 2, 'name' => 'Tenant two', 'status' => true]);
        $egp = DB::table('currencies')->insertGetId([
            'name' => 'Egyptian Pound', 'code' => 'EGP', 'exchange_rate' => 1, 'is_active' => true,
        ]);
        $eur = DB::table('currencies')->insertGetId([
            'name' => 'Euro', 'code' => 'EUR', 'exchange_rate' => 50, 'is_active' => true,
        ]);
        DB::table('regions')->insert([
            'tenant_id' => 1, 'name' => 'Cairo', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'Tenant admin',
            'username' => 'tenant-admin',
            'email' => 'tenant-admin@example.test',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => 1,
            'is_super_admin' => false,
            'system_permissions_managed' => true,
        ]);
        $admin->givePermissionTo(Permission::findOrCreate('system.journal.create', 'web'));

        return [$admin, $egp, $eur];
    }

    private function account(int $tenantId, string $number, int $currencyId, bool $cashbox, bool $active): int
    {
        return (int) DB::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => $number,
            'name' => $number,
            'type' => 'أصول',
            'opening_balance' => 100,
            'currency_id' => $currencyId,
            'is_cashbox' => $cashbox,
            'is_active' => $active,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function payload(int $source, int $destination, string $amount): array
    {
        return [
            'source_account_id' => $source,
            'destination_account_id' => $destination,
            'amount' => $amount,
            'date' => '2026-12-07',
            'region' => 'Cairo',
            'description' => 'Vault transfer',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ];
    }
}
