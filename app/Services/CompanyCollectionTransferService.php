<?php

namespace App\Services;

use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyCollectionTransferService
{
    public function __construct(
        private CompanyReceivableAccountService $receivables,
    ) {
    }

    public function transfer(array $data): object
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            abort(403);
        }

        try {
            return DB::transaction(function () use ($data, $tenantId): object {
                $existing = TenantDatabase::table('company_collection_deposits')
                    ->where('request_key', $data['request_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->replayOrReject($existing, $data);
                }

                $company = TenantDatabase::table('companies')
                    ->where('id', $data['company_id'])
                    ->lockForUpdate()
                    ->first(['id', 'tenant_id', 'name']);
                if (! $company) {
                    throw ValidationException::withMessages([
                        'company_id' => 'الشركة المحددة غير موجودة ضمن الشركة الحالية.',
                    ]);
                }

                $region = TenantDatabase::table('regions')
                    ->where('name', $data['region'])
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first(['id', 'name']);
                if (! $region) {
                    throw ValidationException::withMessages([
                        'region' => 'المنطقة المحددة غير مفعّلة.',
                    ]);
                }

                $companyAccountId = $this->receivables->ensureForCompany($company);
                $companyAccount = TenantDatabase::table('accounts')
                    ->where('id', $companyAccountId)
                    ->lockForUpdate()
                    ->first();
                if (! $companyAccount
                    || (int) $companyAccount->tenant_id !== $tenantId
                    || $companyAccount->acc_no !== 'COM-'.(int) $company->id
                    || $companyAccount->type !== 'أصول') {
                    throw ValidationException::withMessages([
                        'company_id' => 'تعذر التحقق من حساب ذمم الشركة.',
                    ]);
                }

                $cashAccount = TenantDatabase::table('accounts')
                    ->where('name', 'الصندوق')
                    ->where('type', 'أصول')
                    ->lockForUpdate()
                    ->first();
                if (! $cashAccount) {
                    throw ValidationException::withMessages([
                        'amount' => 'لم يتم العثور على حساب الصندوق في دليل الحسابات.',
                    ]);
                }

                $amountCents = $this->amountToCents($data['amount']);
                $availableCents = $this->receivables->postedNetDebitCents((int) $companyAccount->id);
                if ($availableCents <= 0 || $amountCents > $availableCents) {
                    throw ValidationException::withMessages([
                        'amount' => 'المبلغ أكبر من رصيد تحصيلات الشركة المتاح ('
                            .number_format(max(0, $availableCents) / 100, 2).' جنيه).',
                    ]);
                }

                $now = now();
                $amount = number_format($amountCents / 100, 2, '.', '');
                $depositId = TenantDatabase::table('company_collection_deposits')->insertGetId([
                    'tenant_id' => $tenantId,
                    'company_id' => $company->id,
                    'amount' => $amount,
                    'deposit_date' => $data['deposit_date'],
                    'region' => $region->name,
                    'request_key' => $data['request_key'],
                    'received_by' => auth()->id(),
                    'journal_entry_id' => null,
                    'notes' => $data['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $movementNo = 'COMPANY-COLLECTION-'.$depositId;
                $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                    'tenant_id' => $tenantId,
                    'movement_no' => $movementNo,
                    'entry_date' => $data['deposit_date'],
                    'description' => 'توريد تحصيلات الشركة '.$company->name.' للصندوق',
                    'region' => $region->name,
                    'status' => 'posted',
                    'entry_type' => 'تسوية',
                    'created_by' => auth()->id(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                TenantDatabase::table('journal_lines')->insert([
                    [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                        'account_id' => $cashAccount->id,
                        'debit' => $amount,
                        'credit' => 0,
                    ],
                    [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                        'account_id' => $companyAccount->id,
                        'debit' => 0,
                        'credit' => $amount,
                    ],
                ]);

                TenantDatabase::table('company_collection_deposits')
                    ->where('id', $depositId)
                    ->update(['journal_entry_id' => $entryId, 'updated_at' => $now]);
                TenantDatabase::table('audit_log')->insert([
                    'tenant_id' => $tenantId,
                    'user' => auth()->user()?->name,
                    'action' => 'توريد تحصيلات شركة للصندوق',
                    'details' => $company->name.' — '.$amount.' — '.$movementNo,
                    'at' => $now,
                ]);

                return (object) [
                    'id' => $depositId,
                    'company_id' => (int) $company->id,
                    'amount' => $amount,
                    'journal_entry_id' => $entryId,
                    'replayed' => false,
                ];
            });
        } catch (QueryException $exception) {
            // The unique tenant/request-key index is the final guard against concurrent retries.
            $existing = TenantDatabase::table('company_collection_deposits')
                ->where('request_key', $data['request_key'])
                ->first();
            if ($existing) {
                return $this->replayOrReject($existing, $data);
            }

            throw $exception;
        }
    }

    private function replayOrReject(object $existing, array $data): object
    {
        $sameRequest = (int) $existing->company_id === (int) $data['company_id']
            && $this->amountToCents($existing->amount) === $this->amountToCents($data['amount'])
            && $existing->deposit_date === $data['deposit_date']
            && $existing->region === $data['region']
            && ($existing->notes ?? null) === ($data['notes'] ?? null);

        if (! $sameRequest) {
            throw ValidationException::withMessages([
                'request_key' => 'مفتاح الطلب مستخدم بالفعل مع بيانات مختلفة.',
            ]);
        }

        return (object) [
            'id' => (int) $existing->id,
            'company_id' => (int) $existing->company_id,
            'amount' => number_format($this->amountToCents($existing->amount) / 100, 2, '.', ''),
            'journal_entry_id' => $existing->journal_entry_id ? (int) $existing->journal_entry_id : null,
            'replayed' => true,
        ];
    }

    private function amountToCents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
