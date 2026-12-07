<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array{name: string, method: string}>
     */
    private const PAYMENT_ACCOUNTS = [
        '1113' => ['name' => 'بطاقات بنكية — EGP', 'method' => 'visa'],
        '1114' => ['name' => 'محفظة إلكترونية — EGP', 'method' => 'ewallet'],
    ];

    public function up(): void
    {
        $this->requireTables([
            'tenants',
            'currencies',
            'accounts',
            'account_templates',
            'payment_method_accounts',
        ]);
        $this->requireColumns('currencies', ['id', 'code']);
        $this->requireColumns('tenants', ['id']);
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
            $egpCurrencyIds = DB::table('currencies')->where('code', 'EGP')->pluck('id');
            if ($egpCurrencyIds->count() !== 1) {
                throw new RuntimeException(
                    'Cannot add EGP payment accounts; currency [EGP] must exist exactly once.'
                );
            }
            $currencyId = (int) $egpCurrencyIds->first();

            // Validate every existing use of these account numbers before making any changes.
            $this->refuseDuplicateTemplates();
            $this->refuseDuplicateAccounts();
            $remapExistingMappings = $this->shouldRemapExistingMappings();
            $this->refuseConflictingTemplates($currencyId);
            $this->refuseConflictingAccounts($currencyId);
            $this->refuseDuplicateMappings($currencyId);

            $now = now();
            foreach (self::PAYMENT_ACCOUNTS as $accountNumber => $standard) {
                if (! DB::table('account_templates')->where('acc_no', $accountNumber)->exists()) {
                    DB::table('account_templates')->insert([
                        'acc_no' => $accountNumber,
                        'name' => $standard['name'],
                        'type' => 'أصول',
                        'currency_id' => $currencyId,
                        'is_cashbox' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('account_templates')
                        ->where('acc_no', $accountNumber)
                        ->where('is_cashbox', false)
                        ->update(['is_cashbox' => true, 'updated_at' => $now]);
                }
            }

            foreach (DB::table('tenants')->pluck('id') as $tenantId) {
                $accountIds = [];
                foreach (self::PAYMENT_ACCOUNTS as $accountNumber => $standard) {
                    $account = DB::table('accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('acc_no', $accountNumber)
                        ->first([
                            'id',
                            'currency_id',
                            'is_cashbox',
                            'is_active',
                        ]);

                    if (! $account) {
                        $accountId = DB::table('accounts')->insertGetId([
                            'tenant_id' => $tenantId,
                            'acc_no' => $accountNumber,
                            'name' => $standard['name'],
                            'type' => 'أصول',
                            'opening_balance' => 0,
                            'budget' => 0,
                            'is_system' => true,
                            'is_active' => true,
                            'is_cashbox' => true,
                            'currency_id' => $currencyId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    } else {
                        $accountId = (int) $account->id;
                        $changes = [];
                        if ($account->currency_id === null) {
                            $changes['currency_id'] = $currencyId;
                        }
                        if (! (bool) $account->is_cashbox) {
                            $changes['is_cashbox'] = true;
                        }
                        if (! (bool) $account->is_active) {
                            $changes['is_active'] = true;
                        }
                        if ($changes !== []) {
                            $changes['updated_at'] = $now;
                            DB::table('accounts')->where('id', $accountId)->update($changes);
                        }
                    }

                    $accountIds[$standard['method']] = $accountId;
                }

                foreach ($accountIds as $method => $accountId) {
                    $mapping = DB::table('payment_method_accounts')
                        ->where('tenant_id', $tenantId)
                        ->where('payment_method', $method)
                        ->where('currency_id', $currencyId)
                        ->first(['account_id', 'is_active']);

                    if (! $mapping) {
                        DB::table('payment_method_accounts')->insert([
                            'tenant_id' => $tenantId,
                            'payment_method' => $method,
                            'currency_id' => $currencyId,
                            'account_id' => $accountId,
                            'is_active' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        continue;
                    }

                    if (! $remapExistingMappings) {
                        continue;
                    }

                    if ((int) $mapping->account_id !== $accountId || ! (bool) $mapping->is_active) {
                        DB::table('payment_method_accounts')
                            ->where('tenant_id', $tenantId)
                            ->where('payment_method', $method)
                            ->where('currency_id', $currencyId)
                            ->update([
                                'account_id' => $accountId,
                                'is_active' => true,
                                'updated_at' => $now,
                            ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Rollback is disabled for standard EGP payment accounts; accounts and mappings may be referenced by financial history.'
        );
    }

    private function shouldRemapExistingMappings(): bool
    {
        $templateCount = DB::table('account_templates')
            ->whereIn('acc_no', array_keys(self::PAYMENT_ACCOUNTS))
            ->count();

        if ($templateCount === 1) {
            throw new RuntimeException(
                'Only one standard EGP payment account template exists; refusing an ambiguous partial setup.'
            );
        }

        return $templateCount === 0;
    }

    private function refuseDuplicateTemplates(): void
    {
        $duplicate = DB::table('account_templates')
            ->whereIn('acc_no', array_keys(self::PAYMENT_ACCOUNTS))
            ->select('acc_no')
            ->groupBy('acc_no')
            ->havingRaw('COUNT(*) > 1')
            ->value('acc_no');

        if ($duplicate !== null) {
            throw new RuntimeException(
                "Duplicate standard EGP account templates exist for [{$duplicate}]; refusing to apply the migration."
            );
        }
    }

    private function refuseDuplicateAccounts(): void
    {
        $duplicate = DB::table('accounts')
            ->whereIn('acc_no', array_keys(self::PAYMENT_ACCOUNTS))
            ->select('tenant_id', 'acc_no')
            ->groupBy('tenant_id', 'acc_no')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate) {
            throw new RuntimeException(
                "Duplicate standard EGP accounts exist for tenant [{$duplicate->tenant_id}] and account [{$duplicate->acc_no}]; refusing to apply the migration."
            );
        }
    }

    private function refuseConflictingTemplates(int $currencyId): void
    {
        foreach (DB::table('account_templates')
            ->whereIn('acc_no', array_keys(self::PAYMENT_ACCOUNTS))
            ->get(['acc_no', 'name', 'type', 'currency_id']) as $template) {
            $standard = self::PAYMENT_ACCOUNTS[$template->acc_no];
            if ($template->name !== $standard['name']) {
                throw new RuntimeException(
                    "Standard EGP account template [{$template->acc_no}] has a conflicting name; refusing to repurpose it."
                );
            }

            if ($template->type !== 'أصول') {
                throw new RuntimeException(
                    "Standard EGP account template [{$template->acc_no}] is not an asset; refusing to repurpose it."
                );
            }

            if ($template->currency_id === null || (int) $template->currency_id !== $currencyId) {
                throw new RuntimeException(
                    "Standard EGP account template [{$template->acc_no}] has a conflicting currency; refusing to re-denominate it."
                );
            }
        }
    }

    private function refuseConflictingAccounts(int $currencyId): void
    {
        foreach (DB::table('accounts')
            ->whereIn('acc_no', array_keys(self::PAYMENT_ACCOUNTS))
            ->get(['tenant_id', 'acc_no', 'type', 'currency_id', 'is_system']) as $account) {
            if (! (bool) $account->is_system) {
                throw new RuntimeException(
                    "Account [{$account->acc_no}] for tenant [{$account->tenant_id}] is not a standard system account; refusing to repurpose it."
                );
            }

            if ($account->type !== 'أصول') {
                throw new RuntimeException(
                    "Standard EGP account [{$account->acc_no}] for tenant [{$account->tenant_id}] is not an asset; refusing to repurpose it."
                );
            }

            // A null denomination on a legacy account is contractually treated as EGP.
            if ($account->currency_id !== null && (int) $account->currency_id !== $currencyId) {
                throw new RuntimeException(
                    "Standard EGP account [{$account->acc_no}] for tenant [{$account->tenant_id}] has a conflicting currency; refusing to re-denominate it."
                );
            }
        }
    }

    private function refuseDuplicateMappings(int $currencyId): void
    {
        foreach (DB::table('payment_method_accounts')
            ->whereIn('payment_method', ['visa', 'ewallet'])
            ->where('currency_id', $currencyId)
            ->get(['tenant_id', 'payment_method']) as $mapping) {
            $count = DB::table('payment_method_accounts')
                ->where('tenant_id', $mapping->tenant_id)
                ->where('payment_method', $mapping->payment_method)
                ->where('currency_id', $currencyId)
                ->count();

            if ($count > 1) {
                throw new RuntimeException(
                    "Duplicate EGP payment mappings found for tenant [{$mapping->tenant_id}] and method [{$mapping->payment_method}]; refusing to apply the migration."
                );
            }
        }
    }

    private function requireTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Required table [{$table}] is missing; cannot add EGP payment accounts."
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
