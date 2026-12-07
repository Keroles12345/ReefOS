<?php

namespace Tests\Feature;

use App\Services\EmployeeCustodyService;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmployeeCustodyCurrencyAccountTest extends TestCase
{
    private int $egpId;
    private int $eurId;
    private int $eurCashAccountId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('type');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->boolean('is_cashbox')->default(false);
            $table->boolean('is_active')->default(true);
        });

        $this->egpId = DB::table('currencies')->insertGetId(['code' => 'EGP']);
        $this->eurId = DB::table('currencies')->insertGetId(['code' => 'EUR']);
        $this->eurCashAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => 7,
            'type' => 'أصول',
            'currency_id' => $this->eurId,
            'is_cashbox' => true,
            'is_active' => true,
        ]);
        TenantContext::initialize(7);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('currencies');

        parent::tearDown();
    }

    public function test_cash_account_must_match_the_selected_currency_and_tenant(): void
    {
        $service = new EmployeeCustodyService();
        self::assertSame($this->eurCashAccountId, $service->cashAccountId($this->eurCashAccountId, $this->eurId));

        $egpCashAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => 7,
            'type' => 'أصول',
            'currency_id' => null,
            'is_cashbox' => true,
            'is_active' => true,
        ]);
        self::assertSame($egpCashAccountId, $service->cashAccountId($egpCashAccountId, $this->egpId));
        try {
            $service->cashAccountId($egpCashAccountId, $this->eurId);
            self::fail('An EGP cashbox must not be used for a EUR custody deposit.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('cash_account_id', $exception->errors());
        }

        $otherTenantCashAccountId = DB::table('accounts')->insertGetId([
            'tenant_id' => 8,
            'type' => 'أصول',
            'currency_id' => $this->eurId,
            'is_cashbox' => true,
            'is_active' => true,
        ]);
        try {
            $service->cashAccountId($otherTenantCashAccountId, $this->eurId);
            self::fail('A cashbox owned by another tenant must not be accepted.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('cash_account_id', $exception->errors());
        }
    }
}
