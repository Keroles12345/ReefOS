<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Standard cash, bank/card, and e-wallet assets.
     *
     * @var array<string, array{name: string, currency: string}>
     */
    private const STANDARD_ACCOUNTS = [
        '1101' => ['name' => 'الصندوق', 'currency' => 'EGP'],
        '1102' => ['name' => 'البنك الأهلي', 'currency' => 'EGP'],
        '1103' => ['name' => 'بنك مصر', 'currency' => 'EGP'],
        '1104' => ['name' => 'الصندوق — EUR', 'currency' => 'EUR'],
        '1105' => ['name' => 'الصندوق — GBP', 'currency' => 'GBP'],
        '1106' => ['name' => 'الصندوق — USD', 'currency' => 'USD'],
        '1107' => ['name' => 'بطاقات بنكية — EUR', 'currency' => 'EUR'],
        '1108' => ['name' => 'بطاقات بنكية — GBP', 'currency' => 'GBP'],
        '1109' => ['name' => 'بطاقات بنكية — USD', 'currency' => 'USD'],
        '1110' => ['name' => 'محفظة إلكترونية — EUR', 'currency' => 'EUR'],
        '1111' => ['name' => 'محفظة إلكترونية — GBP', 'currency' => 'GBP'],
        '1112' => ['name' => 'محفظة إلكترونية — USD', 'currency' => 'USD'],
    ];

    public function up(): void
    {
        $this->requireTables(['tenants', 'accounts', 'account_templates', 'currencies']);
        $this->requireColumns('accounts', [
            'tenant_id',
            'acc_no',
            'name',
            'type',
            'opening_balance',
            'budget',
            'is_system',
            'is_cashbox',
            'currency_id',
        ]);
        $this->requireColumns('account_templates', ['acc_no', 'name', 'type']);

        $currencyIds = $this->requiredCurrencyIds();
        $this->refuseConflictingAccountCurrencies($currencyIds);
        $this->refuseNonAssetStandardAccounts();

        if (! Schema::hasColumn('account_templates', 'currency_id')
            || ! Schema::hasColumn('account_templates', 'is_cashbox')) {
            $addCurrency = ! Schema::hasColumn('account_templates', 'currency_id');
            $addCashbox = ! Schema::hasColumn('account_templates', 'is_cashbox');

            Schema::table('account_templates', function (Blueprint $table) use ($addCurrency, $addCashbox): void {
                if ($addCurrency) {
                    $table->foreignId('currency_id')->nullable()
                        ->constrained('currencies')->restrictOnDelete();
                }
                if ($addCashbox) {
                    $table->boolean('is_cashbox')->default(false);
                }
            });
        }

        DB::transaction(function () use ($currencyIds): void {
            $this->upsertTemplates($currencyIds);
            $this->backfillTenants($currencyIds);
        });
    }

    public function down(): void
    {
        // Keep standard accounts and their metadata; removing them could orphan financial history.
    }

    private function requiredCurrencyIds(): array
    {
        $codes = array_values(array_unique(array_column(self::STANDARD_ACCOUNTS, 'currency')));
        $currencies = DB::table('currencies')
            ->whereIn('code', $codes)
            ->pluck('id', 'code')
            ->all();
        $missing = array_values(array_diff($codes, array_keys($currencies)));

        if ($missing !== []) {
            throw new RuntimeException(
                'Cannot add standard tenant currency accounts; required currencies are missing: '
                .implode(', ', $missing).'.'
            );
        }

        return array_map('intval', $currencies);
    }

    private function refuseConflictingAccountCurrencies(array $currencyIds): void
    {
        $expectedByAccount = [];
        foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
            $expectedByAccount[$accountNumber] = $currencyIds[$standard['currency']];
        }

        foreach (DB::table('accounts')
            ->whereIn('acc_no', array_keys($expectedByAccount))
            ->get(['acc_no', 'currency_id']) as $account) {
            if ($account->currency_id === null
                && $expectedByAccount[$account->acc_no] !== $currencyIds['EGP']) {
                throw new RuntimeException(
                    "Standard account [{$account->acc_no}] has no currency designation; "
                    .'legacy accounts are treated as EGP, refusing to re-denominate it.'
                );
            }

            if ($account->currency_id !== null
                && (int) $account->currency_id !== $expectedByAccount[$account->acc_no]) {
                throw new RuntimeException(
                    "Standard account [{$account->acc_no}] has a conflicting currency; "
                    .'refusing to re-denominate it.'
                );
            }
        }

        if (Schema::hasColumn('account_templates', 'currency_id')) {
            foreach (DB::table('account_templates')
                ->whereIn('acc_no', array_keys($expectedByAccount))
                ->whereNotNull('currency_id')
                ->get(['acc_no', 'currency_id']) as $template) {
                if ((int) $template->currency_id !== $expectedByAccount[$template->acc_no]) {
                    throw new RuntimeException(
                        "Standard account template [{$template->acc_no}] has a conflicting currency; "
                        .'refusing to re-denominate it.'
                    );
                }
            }
        }
    }

    private function refuseNonAssetStandardAccounts(): void
    {
        $account = DB::table('accounts')
            ->whereIn('acc_no', array_keys(self::STANDARD_ACCOUNTS))
            ->where(function ($query): void {
                $query->whereNull('type')->orWhere('type', '<>', 'أصول');
            })
            ->first(['acc_no']);

        if ($account) {
            throw new RuntimeException(
                "Standard account [{$account->acc_no}] is not an asset; refusing to designate it as a cashbox."
            );
        }
    }

    private function upsertTemplates(array $currencyIds): void
    {
        foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
            $values = [
                'type' => 'أصول',
                'currency_id' => $currencyIds[$standard['currency']],
                'is_cashbox' => true,
                'updated_at' => now(),
            ];
            $existing = DB::table('account_templates')->where('acc_no', $accountNumber)->exists();

            if ($existing) {
                DB::table('account_templates')->where('acc_no', $accountNumber)->update($values);
            } else {
                DB::table('account_templates')->insert($values + [
                    'acc_no' => $accountNumber,
                    'name' => $standard['name'],
                    'created_at' => now(),
                ]);
            }
        }
    }

    private function backfillTenants(array $currencyIds): void
    {
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
                $currencyId = $currencyIds[$standard['currency']];
                $account = DB::table('accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('acc_no', $accountNumber)
                    ->first(['id']);

                if ($account) {
                    DB::table('accounts')->where('id', $account->id)->update([
                        'currency_id' => $currencyId,
                        'is_cashbox' => true,
                        'is_system' => true,
                        'updated_at' => now(),
                    ]);

                    continue;
                }

                DB::table('accounts')->insert([
                    'tenant_id' => $tenantId,
                    'acc_no' => $accountNumber,
                    'name' => $standard['name'],
                    'type' => 'أصول',
                    'opening_balance' => 0,
                    'budget' => 0,
                    'is_system' => true,
                    'is_cashbox' => true,
                    'currency_id' => $currencyId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function requireTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Required table [{$table}] is missing; cannot add standard tenant currency accounts."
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
