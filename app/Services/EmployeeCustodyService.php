<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EmployeeCustodyService
{
    public function employeeAccountId(int $userId, string $employeeName): int
    {
        $accountNumber = 'EMP-'.$userId;
        $account = \App\Support\TenantDatabase::table('accounts')->where('acc_no', $accountNumber)->first();
        $name = "عهدة الموظف: {$employeeName} (#{$userId})";

        if ($account) {
            if ($account->type !== 'أصول') {
                throw ValidationException::withMessages([
                    'employee_id' => "رقم الحساب {$accountNumber} مستخدم لحساب غير صالح للعهدة.",
                ]);
            }

            if ($account->name !== $name) {
                \App\Support\TenantDatabase::table('accounts')->where('id', $account->id)->update([
                    'name' => $name,
                    'updated_at' => now(),
                ]);
            }

            return (int) $account->id;
        }

        return (int) \App\Support\TenantDatabase::table('accounts')->insertGetId([
            'acc_no' => $accountNumber,
            'name' => $name,
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function cashAccountId(?int $accountId = null, ?int $currencyId = null): int
    {
        if ($accountId === null && $currencyId === null) {
            return $this->legacyCashAccountId();
        }
        if ($accountId === null || $currencyId === null) {
            throw ValidationException::withMessages([
                'cash_account_id' => 'يجب تحديد حساب الصندوق وعملته.',
            ]);
        }

        if (! Schema::hasColumn('accounts', 'is_cashbox')
            || ! Schema::hasColumn('accounts', 'is_active')
            || ! Schema::hasColumn('accounts', 'currency_id')) {
            abort(503, 'Employee custody currency accounting is not installed.');
        }

        $account = \App\Support\TenantDatabase::table('accounts')->where('id', $accountId)->first();
        $currency = DB::table('currencies')->where('id', $currencyId)->where('is_active', true)->first(['id', 'code']);
        $egpId = DB::table('currencies')->where('code', 'EGP')->value('id');
        $accountCurrencyId = $account?->currency_id === null ? (int) $egpId : (int) $account->currency_id;

        if (! $account
            || ! (bool) $account->is_active
            || ! (bool) $account->is_cashbox
            || $account->type !== 'أصول'
            || ! $currency
            || $accountCurrencyId !== $currencyId) {
            throw ValidationException::withMessages([
                'cash_account_id' => 'اختر حساب صندوق أو بنك نشطًا ومخصصًا للعملة المحددة.',
            ]);
        }

        return (int) $account->id;
    }

    private function legacyCashAccountId(): int
    {
        $account = \App\Support\TenantDatabase::table('accounts')
            ->where('name', 'الصندوق')
            ->where('type', 'أصول')
            ->first();
        if ($account) {
            return (int) $account->id;
        }

        $accountNumber = 1101;
        while (\App\Support\TenantDatabase::table('accounts')->where('acc_no', (string) $accountNumber)->exists()) {
            $accountNumber++;
            if ($accountNumber > 1199) {
                throw ValidationException::withMessages([
                    'amount' => 'تعذر إنشاء حساب الصندوق تلقائيًا؛ راجع دليل الحسابات.',
                ]);
            }
        }

        return (int) \App\Support\TenantDatabase::table('accounts')->insertGetId([
            'acc_no' => (string) $accountNumber,
            'name' => 'الصندوق',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function collectedAmount(float $totalAmountEgp, float $operationTotal, float $amountPaid): float
    {
        $paidRatio = $operationTotal > 0
            ? min(max($amountPaid / $operationTotal, 0), 1)
            : 0;

        return round($totalAmountEgp * $paidRatio, 2);
    }

    public function nativeCollectedAmount(float $operationTotal, float $amountPaid): float
    {
        return round(min(max($amountPaid, 0), max($operationTotal, 0)), 2);
    }
}
