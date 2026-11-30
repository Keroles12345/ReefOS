<?php

namespace App\Services;

use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyReceivableAccountService
{
    public function ensureForCompany(object $company): int
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $company->tenant_id !== $tenantId) {
            throw ValidationException::withMessages([
                'company_id' => 'الشركة المحددة غير موجودة ضمن الشركة الحالية.',
            ]);
        }

        $code = 'COM-'.(int) $company->id;
        $account = TenantDatabase::table('accounts')
            ->where('acc_no', $code)
            ->lockForUpdate()
            ->first();

        if ($account) {
            if ($account->type !== 'أصول') {
                throw ValidationException::withMessages([
                    'company_id' => "رقم الحساب {$code} مستخدم لحساب غير صالح لذمم الشركات.",
                ]);
            }

            return (int) $account->id;
        }

        return (int) TenantDatabase::table('accounts')->insertGetId([
            'tenant_id' => $tenantId,
            'acc_no' => $code,
            'name' => 'ذمم الشركة: '.$company->name.' (#'.$company->id.')',
            'type' => 'أصول',
            'opening_balance' => 0,
            'budget' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function balanceForCompany(int $companyId): string
    {
        $account = $this->accountForCompany($companyId);
        if (! $account) {
            return '0.00';
        }

        return number_format(max(0, $this->postedNetDebitCents((int) $account->id)) / 100, 2, '.', '');
    }

    public function accountForCompany(int $companyId, bool $lock = false): ?object
    {
        $company = TenantDatabase::table('companies')
            ->where('id', $companyId)
            ->first(['id', 'tenant_id']);
        if (! $company) {
            return null;
        }

        $account = TenantDatabase::table('accounts')
            ->where('acc_no', 'COM-'.(int) $company->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($account && $account->type !== 'أصول') {
            throw ValidationException::withMessages([
                'company_id' => 'حساب ذمم الشركة غير صالح.',
            ]);
        }

        return $account;
    }

    public function postedNetDebitCents(int $accountId): int
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            return 0;
        }

        $net = DB::table('journal_lines as line')
            ->join('journal_entries as entry', function ($join) use ($tenantId): void {
                $join->on('entry.id', '=', 'line.entry_id')
                    ->where('entry.tenant_id', '=', $tenantId);
            })
            ->join('accounts as account', function ($join) use ($tenantId): void {
                $join->on('account.id', '=', 'line.account_id')
                    ->where('account.tenant_id', '=', $tenantId);
            })
            ->where('line.account_id', $accountId)
            ->where('line.tenant_id', $tenantId)
            ->where('entry.status', 'posted')
            ->selectRaw('COALESCE(SUM(line.debit - line.credit), 0) AS net')
            ->value('net');

        return (int) round((float) $net * 100);
    }
}
