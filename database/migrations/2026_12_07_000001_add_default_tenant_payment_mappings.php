<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array<string, string>>
     */
    private const DEFAULTS = [
        'cash' => [
            'EGP' => '1101',
            'EUR' => '1104',
            'GBP' => '1105',
            'USD' => '1106',
        ],
        'visa' => [
            'EGP' => '1113',
            'EUR' => '1107',
            'GBP' => '1108',
            'USD' => '1109',
        ],
        'ewallet' => [
            'EGP' => '1114',
            'EUR' => '1110',
            'GBP' => '1111',
            'USD' => '1112',
        ],
    ];

    public function up(): void
    {
        $this->requireTables(['tenants', 'currencies', 'accounts', 'payment_method_accounts']);
        $this->requireColumns('tenants', ['id']);
        $this->requireColumns('currencies', ['id', 'code']);
        $this->requireColumns('accounts', [
            'id',
            'tenant_id',
            'acc_no',
            'type',
            'is_active',
            'is_cashbox',
            'currency_id',
        ]);
        $this->requireColumns('payment_method_accounts', [
            'tenant_id',
            'payment_method',
            'currency_id',
            'account_id',
            'is_active',
            'created_at',
            'updated_at',
        ]);

        DB::transaction(function (): void {
            $currencyIds = $this->requiredCurrencyIds();
            $tenantAccounts = $this->validatedTenantAccounts($currencyIds);
            $this->insertMissingMappings($currencyIds, $tenantAccounts);
        });
    }

    public function down(): void
    {
        // Defaults may have been used by financial history; never delete mappings on rollback.
    }

    private function requiredCurrencyIds(): array
    {
        $codes = ['EGP', 'EUR', 'GBP', 'USD'];
        $rows = DB::table('currencies')
            ->whereIn('code', $codes)
            ->get(['id', 'code']);
        $idsByCode = [];

        foreach ($rows as $currency) {
            $idsByCode[$currency->code][] = (int) $currency->id;
        }

        foreach ($codes as $code) {
            if (count($idsByCode[$code] ?? []) !== 1) {
                throw new RuntimeException(
                    "Cannot add default tenant payment mappings; currency [{$code}] must exist exactly once."
                );
            }
        }

        $currencyIds = [];
        foreach ($codes as $code) {
            $currencyIds[$code] = $idsByCode[$code][0];
        }

        return $currencyIds;
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function validatedTenantAccounts(array $currencyIds): array
    {
        $accountNumbers = [];
        foreach (self::DEFAULTS as $currencies) {
            foreach ($currencies as $accountNumber) {
                $accountNumbers[] = $accountNumber;
            }
        }
        $accountNumbers = array_values(array_unique($accountNumbers));
        $tenantAccounts = [];

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $tenantId = (int) $tenantId;
            $accounts = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->whereIn('acc_no', $accountNumbers)
                ->get([
                    'id',
                    'tenant_id',
                    'acc_no',
                    'type',
                    'is_active',
                    'is_cashbox',
                    'currency_id',
                ]);
            $accountsByNumber = [];

            foreach ($accounts as $account) {
                $accountsByNumber[$account->acc_no][] = $account;
            }

            foreach (self::DEFAULTS as $currencies) {
                foreach ($currencies as $currencyCode => $accountNumber) {
                    $matches = $accountsByNumber[$accountNumber] ?? [];
                    if (count($matches) !== 1) {
                        throw new RuntimeException(
                            "Tenant [{$tenantId}] must have exactly one target account [{$accountNumber}]."
                        );
                    }

                    $account = $matches[0];
                    $expectedCurrencyId = $currencyIds[$currencyCode];
                    $isExpectedCurrency = $account->currency_id === null
                        ? $currencyCode === 'EGP'
                        : (int) $account->currency_id === $expectedCurrencyId;

                    if ($account->type !== 'أصول'
                        || ! (bool) $account->is_active
                        || ! (bool) $account->is_cashbox
                        || ! $isExpectedCurrency) {
                        throw new RuntimeException(
                            "Tenant [{$tenantId}] target account [{$accountNumber}] is not an active tenant-owned "
                            .'cashbox asset in its required currency.'
                        );
                    }

                    $tenantAccounts[$tenantId][$accountNumber] = (int) $account->id;
                }
            }
        }

        return $tenantAccounts;
    }

    private function insertMissingMappings(array $currencyIds, array $tenantAccounts): void
    {
        $missing = [];

        foreach ($tenantAccounts as $tenantId => $accounts) {
            foreach (self::DEFAULTS as $method => $currencies) {
                foreach ($currencies as $currencyCode => $accountNumber) {
                    $currencyId = $currencyIds[$currencyCode];
                    $matches = DB::table('payment_method_accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('payment_method', $method)
                        ->where('currency_id', $currencyId)
                        ->count();

                    if ($matches > 1) {
                        throw new RuntimeException(
                            "Duplicate tenant payment mappings exist for tenant [{$tenantId}], "
                            ."method [{$method}], currency [{$currencyCode}]."
                        );
                    }

                    if ($matches === 0) {
                        $missing[] = [
                            'tenant_id' => $tenantId,
                            'payment_method' => $method,
                            'currency_id' => $currencyId,
                            'account_id' => $accounts[$accountNumber],
                        ];
                    }
                }
            }
        }

        $now = now();
        foreach ($missing as $mapping) {
            DB::table('payment_method_accounts')->insert($mapping + [
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function requireTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Required table [{$table}] is missing; cannot add default tenant payment mappings."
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
};
