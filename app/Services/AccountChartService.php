<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AccountChartService
{
    private const STANDARD_EGP_BASE_ACCOUNTS = [
        '2103' => ['name' => 'دفعات العملاء المقدمة', 'type' => 'خصوم'],
        '4105' => ['name' => 'مردودات المبيعات', 'type' => 'إيرادات'],
        '4106' => ['name' => 'أرباح فروق العملة', 'type' => 'إيرادات'],
        '5115' => ['name' => 'خسائر فروق العملة', 'type' => 'مصروفات'],
    ];

    private const DEFAULT_PAYMENT_ACCOUNTS = [
        'EGP' => [
            'cash' => '1101',
            'visa' => '1113',
            'ewallet' => '1114',
        ],
        'EUR' => [
            'cash' => '1104',
            'visa' => '1107',
            'ewallet' => '1110',
        ],
        'GBP' => [
            'cash' => '1105',
            'visa' => '1108',
            'ewallet' => '1111',
        ],
        'USD' => [
            'cash' => '1106',
            'visa' => '1109',
            'ewallet' => '1112',
        ],
    ];

    public function provisionTenant(int $tenantId): void
    {
        DB::transaction(function () use ($tenantId): void {
            $egpCurrencyId = DB::table('currencies')->where('code', 'EGP')->value('id');
            $this->validateStandardEgpBaseAccounts($tenantId, $egpCurrencyId);
            $this->validateEgpPaymentAccounts($tenantId, $egpCurrencyId);

            foreach (DB::table('account_templates')->orderBy('acc_no')->get() as $template) {
                $account = DB::table('accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('acc_no', $template->acc_no)
                    ->first();

                if ($account) {
                    if ($template->currency_id !== null
                        && $account->currency_id !== null
                        && (string) $account->currency_id !== (string) $template->currency_id) {
                        throw new \DomainException(
                            "Account {$template->acc_no} for tenant {$tenantId} has a currency that conflicts with its standard template."
                        );
                    }
                    if ($template->currency_id !== null
                        && $account->currency_id === null
                        && ($egpCurrencyId === null
                            || (string) $template->currency_id !== (string) $egpCurrencyId)) {
                        throw new \DomainException(
                            "Account {$template->acc_no} for tenant {$tenantId} has no currency designation; legacy accounts are treated as EGP."
                        );
                    }

                    $changes = [
                        'type' => $template->type,
                        'is_system' => true,
                        'is_active' => true,
                        'updated_at' => now(),
                    ];
                    if ($account->currency_id === null && $template->currency_id !== null) {
                        $changes['currency_id'] = $template->currency_id;
                    }
                    if ($template->is_cashbox) {
                        $changes['is_cashbox'] = true;
                    }

                    DB::table('accounts')
                        ->where('id', $account->id)
                        ->update($changes);

                    continue;
                }

                DB::table('accounts')->insert([
                    'tenant_id' => $tenantId,
                    'acc_no' => $template->acc_no,
                    'name' => $template->name,
                    'type' => $template->type,
                    'is_system' => true,
                    'is_active' => true,
                    'opening_balance' => 0,
                    'budget' => 0,
                    'currency_id' => $template->currency_id,
                    'is_cashbox' => $template->is_cashbox,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->provisionDefaultPaymentMappings($tenantId);
            $this->provisionDefaultPaymentAccountSettings($tenantId, $egpCurrencyId);
        });
    }

    private function validateStandardEgpBaseAccounts(int $tenantId, ?int $egpCurrencyId): void
    {
        $accountNumbers = array_keys(self::STANDARD_EGP_BASE_ACCOUNTS);
        $templates = DB::table('account_templates')
            ->whereIn('acc_no', $accountNumbers)
            ->get(['acc_no', 'name', 'type', 'currency_id', 'is_cashbox'])
            ->keyBy('acc_no');

        if ($templates->count() !== count(self::STANDARD_EGP_BASE_ACCOUNTS)) {
            throw new \DomainException(
                'The standard EGP base-account templates are missing or incomplete.'
            );
        }
        if ($egpCurrencyId === null) {
            throw new \DomainException('The EGP currency is missing.');
        }

        foreach (self::STANDARD_EGP_BASE_ACCOUNTS as $accountNumber => $contract) {
            $template = $templates->get($accountNumber);
            if (! $template
                || $template->name !== $contract['name']
                || $template->type !== $contract['type']
                || (bool) $template->is_cashbox
                || ($template->currency_id !== null
                    && (int) $template->currency_id !== (int) $egpCurrencyId)) {
                throw new \DomainException(
                    "Standard EGP base-account template {$accountNumber} conflicts with the approved contract."
                );
            }

            $matches = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('acc_no', $accountNumber)
                ->get(['id', 'type', 'currency_id', 'is_cashbox']);

            if ($matches->count() > 1) {
                throw new \DomainException(
                    "Tenant {$tenantId} has duplicate account {$accountNumber} rows."
                );
            }
            if ($matches->isEmpty()) {
                continue;
            }

            $account = $matches->first();
            if ($account->type !== $contract['type']) {
                throw new \DomainException(
                    "Account {$accountNumber} for tenant {$tenantId} has a conflicting account type."
                );
            }
            if ((bool) $account->is_cashbox) {
                throw new \DomainException(
                    "Account {$accountNumber} for tenant {$tenantId} conflicts because it is a cashbox."
                );
            }
            if ($account->currency_id !== null
                && (int) $account->currency_id !== (int) $egpCurrencyId) {
                throw new \DomainException(
                    "Account {$accountNumber} for tenant {$tenantId} has a foreign-currency conflict."
                );
            }
        }
    }

    private function validateEgpPaymentAccounts(int $tenantId, ?int $egpCurrencyId): void
    {
        $standardAccounts = [
            '1113' => 'بطاقات بنكية — EGP',
            '1114' => 'محفظة إلكترونية — EGP',
        ];
        $templates = DB::table('account_templates')
            ->whereIn('acc_no', array_keys($standardAccounts))
            ->get(['acc_no', 'name', 'type', 'currency_id'])
            ->keyBy('acc_no');

        if ($templates->isEmpty()) {
            return;
        }
        if ($templates->count() !== count($standardAccounts) || $egpCurrencyId === null) {
            throw new \DomainException('The standard EGP card and e-wallet account templates are incomplete.');
        }

        foreach ($standardAccounts as $accountNumber => $name) {
            $template = $templates[$accountNumber];
            if ($template->name !== $name
                || $template->type !== 'أصول'
                || (int) $template->currency_id !== (int) $egpCurrencyId) {
                throw new \DomainException(
                    "Standard payment account {$accountNumber} has conflicting template details."
                );
            }

            $account = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('acc_no', $accountNumber)
                ->first(['type', 'is_system', 'currency_id']);
            if ($account
                && (! (bool) $account->is_system
                    || $account->type !== 'أصول'
                    || ($account->currency_id !== null
                        && (int) $account->currency_id !== (int) $egpCurrencyId))) {
                throw new \DomainException(
                    "Account {$accountNumber} for tenant {$tenantId} conflicts with the standard EGP payment account."
                );
            }
        }

        if (! Schema::hasTable('payment_method_accounts')) {
            throw new \RuntimeException('Payment method mappings are not installed for the standard EGP accounts.');
        }
    }

    private function provisionDefaultPaymentMappings(int $tenantId): void
    {
        if (! Schema::hasTable('payment_method_accounts')) {
            throw new \RuntimeException('Payment method mappings are not installed for the default tenant mappings.');
        }

        $currencyIds = DB::table('currencies')
            ->whereIn('code', array_keys(self::DEFAULT_PAYMENT_ACCOUNTS))
            ->pluck('id', 'code');
        $templates = DB::table('account_templates')
            ->whereIn('acc_no', collect(self::DEFAULT_PAYMENT_ACCOUNTS)->flatMap(function (array $accounts): array {
                return array_values($accounts);
            })->unique()->all())
            ->get(['acc_no', 'type', 'currency_id', 'is_cashbox'])
            ->keyBy('acc_no');

        foreach (self::DEFAULT_PAYMENT_ACCOUNTS as $currencyCode => $paymentAccounts) {
            $currencyId = $currencyIds->get($currencyCode);
            if ($currencyId === null) {
                throw new \DomainException("Default payment mapping currency {$currencyCode} is missing.");
            }

            foreach ($paymentAccounts as $paymentMethod => $accountNumber) {
                $template = $templates->get($accountNumber);
                if (! $template
                    || $template->type !== 'أصول'
                    || ! (bool) $template->is_cashbox
                    || $template->currency_id === null
                    || (string) $template->currency_id !== (string) $currencyId) {
                    throw new \DomainException(
                        "Default payment account template {$accountNumber} is missing or invalid for {$currencyCode}."
                    );
                }

                $mappingQuery = DB::table('payment_method_accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('payment_method', $paymentMethod)
                    ->where('currency_id', $currencyId);
                if ($mappingQuery->exists()) {
                    continue;
                }

                $account = DB::table('accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('acc_no', $accountNumber)
                    ->first(['id', 'type', 'is_active', 'is_cashbox', 'currency_id']);
                if (! $account) {
                    throw new \DomainException(
                        "Default payment account {$accountNumber} is missing for tenant {$tenantId}."
                    );
                }

                $accountCurrencyMatches = $account->currency_id !== null
                    ? (string) $account->currency_id === (string) $currencyId
                    : ($currencyCode === 'EGP'
                        && $currencyIds->get('EGP') !== null
                        && (string) $currencyId === (string) $currencyIds->get('EGP'));

                if (! (bool) $account->is_active
                    || $account->type !== 'أصول'
                    || ! (bool) $account->is_cashbox
                    || ! $accountCurrencyMatches) {
                    throw new \DomainException(
                        "Default payment account {$accountNumber} for tenant {$tenantId} must be an active asset cashbox in {$currencyCode}."
                    );
                }

                DB::table('payment_method_accounts')->insert([
                    'tenant_id' => $tenantId,
                    'payment_method' => $paymentMethod,
                    'currency_id' => $currencyId,
                    'account_id' => $account->id,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function provisionDefaultPaymentAccountSettings(int $tenantId, ?int $egpCurrencyId): void
    {
        if (! Schema::hasTable('payment_account_settings')) {
            return;
        }

        $settingsQuery = DB::table('payment_account_settings')
            ->where('tenant_id', $tenantId);
        if ($settingsQuery->exists()) {
            return;
        }

        $requiredColumns = [
            'tenant_id',
            'customer_advances_account_id',
            'sales_returns_account_id',
            'fx_gain_account_id',
            'fx_loss_account_id',
            'created_at',
            'updated_at',
        ];
        $missingColumns = array_values(array_filter(
            $requiredColumns,
            fn (string $column): bool => ! Schema::hasColumn('payment_account_settings', $column),
        ));
        if ($missingColumns !== []) {
            throw new \RuntimeException(
                'Payment account settings is missing required columns: '.implode(', ', $missingColumns).'.'
            );
        }
        if ($egpCurrencyId === null) {
            throw new \DomainException('The EGP currency is missing.');
        }

        $accountIds = [];
        foreach (self::STANDARD_EGP_BASE_ACCOUNTS as $accountNumber => $contract) {
            $account = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('acc_no', $accountNumber)
                ->first(['id', 'type', 'is_active', 'is_cashbox', 'currency_id']);

            if (! $account) {
                throw new \DomainException(
                    "Standard EGP base account {$accountNumber} is missing for tenant {$tenantId}."
                );
            }
            if (! (bool) $account->is_active
                || $account->type !== $contract['type']
                || (bool) $account->is_cashbox
                || ($account->currency_id !== null
                    && (int) $account->currency_id !== (int) $egpCurrencyId)) {
                throw new \DomainException(
                    "Standard EGP base account {$accountNumber} for tenant {$tenantId} is not an active, non-cashbox EGP {$contract['type']} account."
                );
            }

            $accountIds[$accountNumber] = $account->id;
        }

        $now = now();
        DB::table('payment_account_settings')->insert([
            'tenant_id' => $tenantId,
            'customer_advances_account_id' => $accountIds['2103'],
            'sales_returns_account_id' => $accountIds['4105'],
            'fx_gain_account_id' => $accountIds['4106'],
            'fx_loss_account_id' => $accountIds['5115'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
