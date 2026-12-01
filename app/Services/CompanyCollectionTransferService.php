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
        private CompanyCollectionBalanceService $balances,
    ) {
    }

    public function transfer(array $data): object
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            abort(403);
        }

        if (! $this->balances->schemaReady()) {
            abort(503, 'ترحيلات سجل التحصيل وحسابات الصندوق غير مطبقة.');
        }

        try {
            return DB::transaction(function () use ($data, $tenantId): object {
                $existing = TenantDatabase::table('company_collection_deposits')
                    ->where('request_key', $data['request_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->replayOrReject($existing, $data, $tenantId);
                }

                $company = TenantDatabase::table('companies')
                    ->where('id', $data['company_id'])
                    ->lockForUpdate()
                    ->first(['id', 'tenant_id', 'name']);
                if (! $company) {
                    throw ValidationException::withMessages([
                        'company_id' => 'الشركة المحددة غير موجودة ضمن هذا المستأجر.',
                    ]);
                }

                $existing = TenantDatabase::table('company_collection_deposits')
                    ->where('request_key', $data['request_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->replayOrReject($existing, $data, $tenantId);
                }

                $destination = TenantDatabase::table('accounts')
                    ->where('id', $data['destination_account_id'])
                    ->lockForUpdate()
                    ->first();
                if (! $this->isEligibleCashbox($destination, $tenantId)) {
                    throw ValidationException::withMessages([
                        'destination_account_id' => 'اختر حساب صندوق أو بنك نشطًا ومصرحًا به لهذا المستأجر.',
                    ]);
                }

                $amountCents = $this->amountToCents($data['amount']);
                $balance = $this->balances->forCompany((int) $company->id);
                if (! $balance['ready'] || $balance['reconciliation_blocked']) {
                    throw ValidationException::withMessages([
                        'amount' => $balance['block_reason'] ?? 'تعذر التحقق من رصيد الشركة القابل للتحصيل.',
                    ]);
                }

                $availableCents = $this->amountToCents($balance['remaining_balance']);
                if ($amountCents <= 0 || $amountCents > $availableCents) {
                    throw ValidationException::withMessages([
                        'amount' => 'المبلغ أكبر من رصيد 1201 المثبت والمتاح للتحصيل ('
                            .$this->money($availableCents).' جنيه).',
                    ]);
                }

                $now = now();
                $amount = $this->money($amountCents);
                $movementNo = 'COMPANY-COLLECTION-'.str_replace('-', '', $data['request_key']);
                $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                    'tenant_id' => $tenantId,
                    'movement_no' => $movementNo,
                    'entry_date' => $data['deposit_date'],
                    'description' => 'تحصيل عام من الشركة '.$company->name,
                    'region' => 'تحصيل شركات',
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
                        'account_id' => $destination->id,
                        'debit' => $amount,
                        'credit' => 0,
                    ],
                    [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                        'account_id' => $balance['receivable_account_id'],
                        'debit' => 0,
                        'credit' => $amount,
                    ],
                ]);

                $depositId = TenantDatabase::table('company_collection_deposits')->insertGetId([
                    'tenant_id' => $tenantId,
                    'company_id' => $company->id,
                    'amount' => $amount,
                    'deposit_date' => $data['deposit_date'],
                    'region' => 'تحصيل شركات',
                    'request_key' => $data['request_key'],
                    'received_by' => auth()->id(),
                    'journal_entry_id' => $entryId,
                    'currency_id' => $balance['currency_id'],
                    'source_account_id' => $balance['receivable_account_id'],
                    'destination_account_id' => $destination->id,
                    'reference_number' => $data['reference_number'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                TenantDatabase::table('audit_log')->insert([
                    'tenant_id' => $tenantId,
                    'user' => auth()->user()?->name,
                    'action' => 'تسجيل تحصيل عام من شركة',
                    'details' => $company->name.' — '.$amount.' EGP — '.$movementNo,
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
            if (! in_array((string) $exception->getCode(), ['23000', '23505', '19'], true)) {
                throw $exception;
            }

            $existing = TenantDatabase::table('company_collection_deposits')
                ->where('request_key', $data['request_key'])
                ->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replayOrReject($existing, $data, $tenantId);
        }
    }

    private function isEligibleCashbox(?object $account, int $tenantId): bool
    {
        if (! $account
            || (int) $account->tenant_id !== $tenantId
            || ! (bool) $account->is_active
            || ! (bool) $account->is_cashbox
            || $account->type !== 'أصول') {
            return false;
        }

        return $account->acc_no !== '1201'
            && ! str_starts_with((string) $account->acc_no, 'COM-')
            && ! str_starts_with((string) $account->acc_no, 'EMP-');
    }

    private function replayOrReject(object $existing, array $data, int $tenantId): object
    {
        $sameRequest = (int) $existing->company_id === (int) $data['company_id']
            && (int) ($existing->destination_account_id ?? 0) === (int) $data['destination_account_id']
            && $this->amountToCents($existing->amount) === $this->amountToCents($data['amount'])
            && $existing->deposit_date === $data['deposit_date']
            && ($existing->reference_number ?? null) === ($data['reference_number'] ?? null)
            && ($existing->notes ?? null) === ($data['notes'] ?? null);
        $currencyId = DB::table('currencies')->where('code', 'EGP')->value('id');
        $sourceAccount = $existing->source_account_id
            ? TenantDatabase::table('accounts')->where('id', $existing->source_account_id)->first()
            : null;
        $destinationAccount = $existing->destination_account_id
            ? TenantDatabase::table('accounts')->where('id', $existing->destination_account_id)->first()
            : null;
        $entryPosted = $existing->journal_entry_id
            && TenantDatabase::table('journal_entries')
                ->where('id', $existing->journal_entry_id)
                ->where('tenant_id', $tenantId)
                ->where('status', 'posted')
                ->exists();
        $lines = $existing->journal_entry_id
            ? TenantDatabase::table('journal_lines')
                ->where('entry_id', $existing->journal_entry_id)
                ->get()
            : collect();
        $amountCents = $this->amountToCents($existing->amount);
        $journalMatches = $lines->count() === 2
            && $lines->contains(fn ($line): bool => (int) $line->tenant_id === $tenantId
                && (int) $line->account_id === (int) $existing->destination_account_id
                && $this->amountToCents($line->debit) === $amountCents
                && $this->amountToCents($line->credit) === 0)
            && $lines->contains(fn ($line): bool => (int) $line->tenant_id === $tenantId
                && (int) $line->account_id === (int) $existing->source_account_id
                && $this->amountToCents($line->debit) === 0
                && $this->amountToCents($line->credit) === $amountCents);

        if (! $sameRequest
            || ! $entryPosted
            || ! $journalMatches
            || (int) ($existing->currency_id ?? 0) !== (int) $currencyId
            || ! $sourceAccount
            || (int) $sourceAccount->tenant_id !== $tenantId
            || $sourceAccount->acc_no !== '1201'
            || $sourceAccount->type !== 'أصول'
            || ! $destinationAccount
            || (int) $destinationAccount->tenant_id !== $tenantId) {
            throw ValidationException::withMessages([
                'request_key' => 'مفتاح الطلب مستخدم بالفعل أو أن سجل التحصيل المرتبط به غير مكتمل.',
            ]);
        }

        return (object) [
            'id' => (int) $existing->id,
            'company_id' => (int) $existing->company_id,
            'amount' => $this->money($this->amountToCents($existing->amount)),
            'journal_entry_id' => (int) $existing->journal_entry_id,
            'replayed' => true,
        ];
    }

    private function amountToCents(mixed $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/D', $value, $matches)) {
            throw ValidationException::withMessages([
                'amount' => 'أدخل مبلغًا صحيحًا بدقتين عشريتين كحد أقصى.',
            ]);
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
