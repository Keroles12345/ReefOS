<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class EmployeeCustodyCurrencyMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
        });
        Schema::create('employee_custody_deposits', function (Blueprint $table): void {
            $table->id();
            $table->decimal('amount', 15, 2);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('employee_custody_deposits');
        Schema::dropIfExists('currencies');

        parent::tearDown();
    }

    public function test_migration_preserves_historical_deposits_as_egp(): void
    {
        $egpId = DB::table('currencies')->insertGetId(['code' => 'EGP']);
        $depositId = DB::table('employee_custody_deposits')->insertGetId(['amount' => 125.75]);

        $this->migration()->up();

        $deposit = DB::table('employee_custody_deposits')->where('id', $depositId)->first();
        self::assertSame($egpId, (int) $deposit->currency_id);
        self::assertSame(125.75, (float) $deposit->base_amount);
        self::assertSame(1.0, (float) $deposit->exchange_rate);
        self::assertNull($deposit->cash_account_id);
    }

    public function test_migration_does_not_change_schema_when_egp_is_missing(): void
    {
        try {
            $this->migration()->up();
            self::fail('Migration should require the EGP currency.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('requires an EGP currency', $exception->getMessage());
        }

        self::assertFalse(Schema::hasColumn('employee_custody_deposits', 'currency_id'));
    }

    public function test_migration_refuses_rollback_to_preserve_financial_history(): void
    {
        $egpId = DB::table('currencies')->insertGetId(['code' => 'EGP']);
        $depositId = DB::table('employee_custody_deposits')->insertGetId(['amount' => 80]);
        $migration = $this->migration();
        $migration->up();

        try {
            $migration->down();
            self::fail('Migration rollback must not remove custody currency history.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('forward-only', $exception->getMessage());
        }

        $deposit = DB::table('employee_custody_deposits')->where('id', $depositId)->first();
        self::assertSame($egpId, (int) $deposit->currency_id);
        self::assertSame(80.0, (float) $deposit->base_amount);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_10_000001_add_currency_fields_to_employee_custody_deposits.php');
    }
}
