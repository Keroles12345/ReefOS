<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array{name: string, type: string}>
     */
    private const STANDARD_ACCOUNTS = [
        '2103' => ['name' => 'دفعات العملاء المقدمة', 'type' => 'خصوم'],
        '4105' => ['name' => 'مردودات المبيعات', 'type' => 'إيرادات'],
        '4106' => ['name' => 'أرباح فروق العملة', 'type' => 'إيرادات'],
        '5115' => ['name' => 'خسائر فروق العملة', 'type' => 'مصروفات'],
    ];

    public function up(): void
    {
        $this->requireTables([
            'tenants',
            'currencies',
            'accounts',
            'account_templates',
            'payment_account_settings',
        ]);
        $this->requireColumns('tenants', ['id']);
        $this->requireColumns('currencies', ['id', 'code']);
        $this->requireColumns('accounts', [
            'id',
            'tenant_id',
            'acc_no',
            'name',
            'type',
            'opening_balance',
            'budget',
            'is_system',
            'is_active',
            'is_cashbox',
            'currency_id',
            'created_at',
            'updated_at',
        ]);
        $this->requireColumns('account_templates', [
            'acc_no',
            'name',
            'type',
            'currency_id',
            'is_cashbox',
            'created_at',
            'updated_at',
        ]);
        $this->requireColumns('payment_account_settings', [
            'id',
            'tenant_id',
            'customer_advances_account_id',
            'sales_returns_account_id',
            'fx_gain_account_id',
            'fx_loss_account_id',
            'created_at',
            'updated_at',
        ]);

        DB::transaction(function (): void {
            $egpCurrencyId = $this->requiredEgpCurrencyId();
            $templates = $this->validatedTemplates($egpCurrencyId);
            $tenantAccounts = $this->validatedTenantAccounts($egpCurrencyId);
            $settingsTenants = $this->validatedSettingsTenants();

            $now = now();
            $this->ensureTemplates($egpCurrencyId, $templates, $now);
            $accountIds = $this->ensureTenantAccounts(
                $egpCurrencyId,
                $tenantAccounts,
                $now,
            );
            $this->insertMissingSettings($accountIds, $settingsTenants, $now);
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Rollback is disabled for standard tenant payment base accounts; settings and accounts may be referenced by financial history.'
        );
    }

    private function requiredEgpCurrencyId(): int
    {
        $currencies = DB::table('currencies')
            ->where('code', 'EGP')
            ->get(['id']);

        if ($currencies->count() !== 1) {
            throw new RuntimeException(
                'Cannot add standard tenant payment base accounts; currency [EGP] must exist exactly once.'
            );
        }

        return (int) $currencies->first()->id;
    }

    /**
     * @return array<string, ?object>
     */
    private function validatedTemplates(int $egpCurrencyId): array
    {
        $templatesByNumber = [];
        foreach (DB::table('account_templates')
            ->whereIn('acc_no', array_keys(self::STANDARD_ACCOUNTS))
            ->get(['acc_no', 'name', 'type', 'currency_id', 'is_cashbox']) as $template) {
            $templatesByNumber[$template->acc_no][] = $template;
        }

        $validated = [];
        foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
            $matches = $templatesByNumber[$accountNumber] ?? [];
            if (count($matches) > 1) {
                throw new RuntimeException(
                    "Duplicate shared account templates exist for standard payment account [{$accountNumber}]."
                );
            }

            if ($matches === []) {
                $validated[$accountNumber] = null;
                continue;
            }

            $template = $matches[0];
            $isEgp = $template->currency_id === null
                || (int) $template->currency_id === $egpCurrencyId;

            if ($template->name !== $standard['name']
                || $template->type !== $standard['type']
                || ! $isEgp
                || (bool) $template->is_cashbox) {
                throw new RuntimeException(
                    "Shared account template [{$accountNumber}] conflicts with the required standard EGP non-cashbox contract."
                );
            }

            $validated[$accountNumber] = $template;
        }

        return $validated;
    }

    /**
     * @return array<int, array<string, ?object>>
     */
    private function validatedTenantAccounts(int $egpCurrencyId): array
    {
        $validated = [];
        $accountNumbers = array_keys(self::STANDARD_ACCOUNTS);

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $rowsByNumber = [];
            foreach (DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->whereIn('acc_no', $accountNumbers)
                ->get([
                    'id',
                    'tenant_id',
                    'acc_no',
                    'type',
                    'currency_id',
                    'is_cashbox',
                    'is_system',
                    'is_active',
                ]) as $account) {
                $rowsByNumber[$account->acc_no][] = $account;
            }

            foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
                $matches = $rowsByNumber[$accountNumber] ?? [];
                if (count($matches) > 1) {
                    throw new RuntimeException(
                        "Tenant [{$tenantId}] has duplicate standard payment accounts [{$accountNumber}]."
                    );
                }

                if ($matches === []) {
                    $validated[(int) $tenantId][$accountNumber] = null;
                    continue;
                }

                $account = $matches[0];
                $isEgp = $account->currency_id === null
                    || (int) $account->currency_id === $egpCurrencyId;

                if ($account->type !== $standard['type']
                    || ! $isEgp
                    || (bool) $account->is_cashbox) {
                    throw new RuntimeException(
                        "Tenant [{$tenantId}] account [{$accountNumber}] conflicts with the required standard EGP non-cashbox contract."
                    );
                }

                $validated[(int) $tenantId][$accountNumber] = $account;
            }
        }

        return $validated;
    }

    /**
     * @return array<int, bool>
     */
    private function validatedSettingsTenants(): array
    {
        $rowsByTenant = [];
        foreach (DB::table('payment_account_settings')
            ->get(['tenant_id']) as $settings) {
            $rowsByTenant[$settings->tenant_id] = ($rowsByTenant[$settings->tenant_id] ?? 0) + 1;
        }

        $existing = [];
        foreach ($rowsByTenant as $tenantId => $count) {
            if ($count > 1) {
                throw new RuntimeException(
                    "Duplicate payment account settings rows exist for tenant [{$tenantId}]."
                );
            }
            $existing[(int) $tenantId] = true;
        }

        return $existing;
    }

    /**
     * @param array<string, ?object> $templates
     */
    private function ensureTemplates(int $egpCurrencyId, array $templates, mixed $now): void
    {
        foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
            $template = $templates[$accountNumber];
            if ($template === null) {
                DB::table('account_templates')->insert([
                    'acc_no' => $accountNumber,
                    'name' => $standard['name'],
                    'type' => $standard['type'],
                    'currency_id' => $egpCurrencyId,
                    'is_cashbox' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($template->currency_id === null) {
                DB::table('account_templates')
                    ->where('acc_no', $accountNumber)
                    ->update([
                        'currency_id' => $egpCurrencyId,
                        'updated_at' => $now,
                    ]);
            }
        }
    }

    /**
     * @param array<int, array<string, ?object>> $tenantAccounts
     * @return array<int, array<string, int>>
     */
    private function ensureTenantAccounts(int $egpCurrencyId, array $tenantAccounts, mixed $now): array
    {
        $idsByTenant = [];

        foreach ($tenantAccounts as $tenantId => $accounts) {
            foreach (self::STANDARD_ACCOUNTS as $accountNumber => $standard) {
                $account = $accounts[$accountNumber];
                if ($account === null) {
                    $accountId = (int) DB::table('accounts')->insertGetId([
                        'tenant_id' => $tenantId,
                        'acc_no' => $accountNumber,
                        'name' => $standard['name'],
                        'type' => $standard['type'],
                        'opening_balance' => 0,
                        'budget' => 0,
                        'is_system' => true,
                        'is_active' => true,
                        'is_cashbox' => false,
                        'currency_id' => $egpCurrencyId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $accountId = (int) $account->id;
                    $changes = [];

                    if ($account->currency_id === null) {
                        $changes['currency_id'] = $egpCurrencyId;
                    }
                    if (! (bool) $account->is_system) {
                        $changes['is_system'] = true;
                    }
                    if (! (bool) $account->is_active) {
                        $changes['is_active'] = true;
                    }

                    if ($changes !== []) {
                        $changes['updated_at'] = $now;
                        DB::table('accounts')->where('id', $accountId)->update($changes);
                    }
                }

                $idsByTenant[$tenantId][$accountNumber] = $accountId;
            }
        }

        return $idsByTenant;
    }

    /**
     * @param array<int, array<string, int>> $accountIds
     * @param array<int, bool> $existingSettingsTenants
     */
    private function insertMissingSettings(array $accountIds, array $existingSettingsTenants, mixed $now): void
    {
        foreach ($accountIds as $tenantId => $accounts) {
            if (isset($existingSettingsTenants[$tenantId])) {
                continue;
            }

            DB::table('payment_account_settings')->insert([
                'tenant_id' => $tenantId,
                'customer_advances_account_id' => $accounts['2103'],
                'sales_returns_account_id' => $accounts['4105'],
                'fx_gain_account_id' => $accounts['4106'],
                'fx_loss_account_id' => $accounts['5115'],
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
                    "Required table [{$table}] is missing; cannot add standard tenant payment base accounts."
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
