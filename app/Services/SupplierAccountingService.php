<?php

namespace App\Services;

use App\Models\Supplier;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SupplierAccountingService
{
    private const PARENT_NAMES = [
        'ذمم الموردين',
        'الموردون الدائنون',
        'حسابات الموردين',
        'Supplier Payables',
        'Suppliers Payable',
        'Trade Payables - Suppliers',
    ];

    public function schemaReady(): bool
    {
        return Schema::hasColumn('accounts', 'is_supplier_account')
            && Schema::hasColumn('accounts', 'is_supplier_payables_parent')
            && Schema::hasColumn('accounts', 'parent_account_id')
            && Schema::hasColumn('suppliers', 'account_id')
            && Schema::hasTable('supplier_transactions');
    }

    public function assertSchemaReady(): void
    {
        abort_unless($this->schemaReady(), 503, 'ترحيلات محاسبة الموردين غير مطبقة.');
    }

    public function createSupplier(array $attributes): Supplier
    {
        $supplier = DB::transaction(fn (): Supplier => Supplier::query()->create($attributes));

        return $supplier->refresh();
    }

    public function ensureAccountForSupplier(Supplier $supplier): object
    {
        $this->assertSchemaReady();
        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $supplier->tenant_id !== $tenantId) {
            throw ValidationException::withMessages([
                'supplier' => 'لا يمكن ربط حساب مورد خارج الشركة الحالية.',
            ]);
        }

        return DB::transaction(function () use ($supplier, $tenantId): object {
            $lockedSupplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();
            if (! $lockedSupplier) {
                throw ValidationException::withMessages(['supplier' => 'المورد غير موجود ضمن الشركة الحالية.']);
            }

            if ($lockedSupplier->account_id) {
                $account = TenantDatabase::table('accounts')
                    ->where('id', $lockedSupplier->account_id)
                    ->lockForUpdate()
                    ->first();
                $parent = $account && $account->parent_account_id
                    ? TenantDatabase::table('accounts')->where('id', $account->parent_account_id)->first()
                    : null;
                if (! $account || $account->type !== 'خصوم' || ! (bool) $account->is_supplier_account
                    || ! $parent || ! (bool) $parent->is_supplier_payables_parent || $parent->type !== 'خصوم') {
                    throw ValidationException::withMessages([
                        'supplier' => 'حساب المورد المرتبط غير صالح؛ راجع دليل الحسابات قبل المتابعة.',
                    ]);
                }

                return $account;
            }

            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            if (! $tenant) {
                abort(403);
            }
            $parent = $this->ensurePayablesParent($tenantId);
            $accountNumber = $this->nextSupplierAccountNumber((string) $parent->acc_no);
            $accountId = TenantDatabase::table('accounts')->insertGetId([
                'tenant_id' => $tenantId,
                'acc_no' => $accountNumber,
                'name' => $this->supplierAccountName($lockedSupplier),
                'type' => 'خصوم',
                'opening_balance' => 0,
                'budget' => 0,
                'parent_account_id' => $parent->id,
                'is_supplier_account' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lockedSupplier->forceFill(['account_id' => $accountId])->save();

            return TenantDatabase::table('accounts')->where('id', $accountId)->first();
        });
    }

    public function syncAccountName(Supplier $supplier): void
    {
        DB::transaction(function () use ($supplier): void {
            $account = $supplier->account_id
                ? TenantDatabase::table('accounts')->where('id', $supplier->account_id)->lockForUpdate()->first()
                : null;
            if (! $account || ! (bool) $account->is_supplier_account || $account->type !== 'خصوم') {
                throw ValidationException::withMessages([
                    'supplier' => 'حساب المورد غير صالح، لذلك لم يتم حفظ تغيير اسم المورد.',
                ]);
            }

            TenantDatabase::table('accounts')->where('id', $account->id)->update([
                'name' => $this->supplierAccountName($supplier),
                'updated_at' => now(),
            ]);
        });
    }

    public function postTransaction(Supplier $supplier, string $type, array $data): object
    {
        $this->assertSchemaReady();
        $tenantId = TenantContext::id();
        if ($tenantId === null || (int) $supplier->tenant_id !== $tenantId) {
            abort(404);
        }

        if (! in_array($type, ['liability', 'payment', 'opening', 'adjustment'], true)) {
            abort(404);
        }

        try {
            return DB::transaction(function () use ($supplier, $type, $data, $tenantId): object {
                $existing = TenantDatabase::table('supplier_transactions')
                    ->where('request_key', $data['request_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->replayOrReject($existing, $supplier, $type, $data, $tenantId);
                }

                $lockedSupplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();
                if (! $lockedSupplier) {
                    abort(404);
                }
                $supplierAccount = $this->ensureAccountForSupplier($lockedSupplier);
                $amountCents = $this->amountToCents($data['amount']);
                if ($amountCents <= 0 || ($data['currency_code'] ?? null) !== 'EGP') {
                    throw ValidationException::withMessages([
                        'amount' => 'يجب أن يكون مبلغ الحركة موجبًا وبعملة EGP فقط.',
                    ]);
                }
                $counterpart = $this->counterpartAccount($type, $data, $tenantId);
                $currency = $this->egpCurrency();
                if (! TenantDatabase::table('regions')
                    ->where('name', $data['region'])
                    ->where('is_active', true)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'region' => 'المنطقة المختارة غير نشطة أو لا تتبع الشركة الحالية.',
                    ]);
                }

                if ($type === 'opening') {
                    if (TenantDatabase::table('supplier_transactions')
                        ->where('supplier_id', $lockedSupplier->id)
                        ->where('transaction_type', 'opening')
                        ->exists()) {
                        throw ValidationException::withMessages(['amount' => 'تم تسجيل الرصيد الافتتاحي لهذا المورد بالفعل.']);
                    }
                    if ($this->hasPostedActivity((int) $supplierAccount->id)) {
                        throw ValidationException::withMessages(['amount' => 'لا يمكن تسجيل رصيد افتتاحي بعد وجود حركة مرحّلة للمورد.']);
                    }
                }

                if ($type === 'payment' || ($type === 'adjustment' && $data['direction'] === 'decrease')) {
                    $payable = $this->postedPayableCents((int) $supplierAccount->id);
                    if ($payable < $amountCents) {
                        throw ValidationException::withMessages([
                            'amount' => 'المبلغ يتجاوز الرصيد المستحق المثبت للمورد ('.$this->money(max(0, $payable)).' جنيه).',
                        ]);
                    }
                }

                $reference = $data['reference_number'] ?? null;
                if ($reference !== null && TenantDatabase::table('supplier_transactions')
                    ->where('supplier_id', $lockedSupplier->id)
                    ->where('transaction_type', $type)
                    ->where('reference_number', $reference)
                    ->exists()) {
                    throw ValidationException::withMessages(['reference_number' => 'رقم المرجع مستخدم بالفعل لهذا المورد.']);
                }

                $canonical = [
                    'supplier_id' => (int) $lockedSupplier->id,
                    'type' => $type,
                    'date' => $data['transaction_date'],
                    'amount_cents' => $amountCents,
                    'counterpart_account_id' => (int) $counterpart->id,
                    'currency_code' => 'EGP',
                    'reference_number' => $reference,
                    'notes' => $data['notes'] ?? null,
                    'region' => $data['region'],
                    'direction' => $data['direction'] ?? null,
                ];
                $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
                $movementNo = 'SUP-'.str_replace('-', '', $data['request_key']);
                $amount = $this->money($amountCents);
                $now = now();
                $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                    'tenant_id' => $tenantId,
                    'movement_no' => $movementNo,
                    'entry_date' => $data['transaction_date'],
                    'description' => $this->description($type, $lockedSupplier, $data),
                    'region' => $data['region'],
                    'status' => 'posted',
                    'entry_type' => $type === 'opening' ? 'افتتاحي' : ($type === 'liability' ? 'عادي' : 'تسوية'),
                    'created_by' => auth()->id(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $journalLines = array_map(fn (array $line): array => $line + [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                    ], $this->journalLines(
                        $type,
                        (int) $supplierAccount->id,
                        (int) $counterpart->id,
                        $amount,
                        $data['direction'] ?? null,
                    ));
                TenantDatabase::table('journal_lines')->insert($journalLines);

                $transactionId = TenantDatabase::table('supplier_transactions')->insertGetId([
                    'tenant_id' => $tenantId,
                    'supplier_id' => $lockedSupplier->id,
                    'journal_entry_id' => $entryId,
                    'currency_id' => $currency->id,
                    'counterpart_account_id' => $counterpart->id,
                    'opening_supplier_id' => $type === 'opening' ? $lockedSupplier->id : null,
                    'created_by' => auth()->id(),
                    'transaction_type' => $type,
                    'request_key' => $data['request_key'],
                    'request_hash' => $requestHash,
                    'reference_number' => $reference,
                    'notes' => $data['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                TenantDatabase::table('audit_log')->insert([
                    'tenant_id' => $tenantId,
                    'user' => auth()->user()?->name,
                    'action' => 'ترحيل حركة مورد',
                    'details' => $lockedSupplier->name.' — '.$amount.' EGP — '.$movementNo,
                    'at' => $now,
                ]);

                return (object) [
                    'id' => $transactionId,
                    'supplier_id' => (int) $lockedSupplier->id,
                    'journal_entry_id' => $entryId,
                    'amount' => $amount,
                    'replayed' => false,
                ];
            });
        } catch (QueryException $exception) {
            if (! in_array((string) $exception->getCode(), ['23000', '23505', '19'], true)) {
                throw $exception;
            }

            $existing = TenantDatabase::table('supplier_transactions')
                ->where('request_key', $data['request_key'])
                ->first();
            if ($existing) {
                return $this->replayOrReject($existing, $supplier, $type, $data, $tenantId);
            }

            throw ValidationException::withMessages([
                'reference_number' => 'تعذر ترحيل الحركة بسبب تكرار رقم المرجع.',
            ]);
        }
    }

    public function reverse(Supplier $supplier, int $transactionId, array $data): object
    {
        $this->assertSchemaReady();
        $tenantId = TenantContext::id();
        abort_if($tenantId === null || (int) $supplier->tenant_id !== $tenantId, 404);

        return DB::transaction(function () use ($supplier, $transactionId, $data, $tenantId): object {
            $lockedSupplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->first();
            abort_if(! $lockedSupplier, 404);
            $original = TenantDatabase::table('supplier_transactions')
                ->where('id', $transactionId)
                ->where('supplier_id', $lockedSupplier->id)
                ->lockForUpdate()
                ->first();
            abort_if(! $original, 404);

            $existingRequest = TenantDatabase::table('supplier_transactions')
                ->where('request_key', $data['request_key'])
                ->first();
            if ($existingRequest) {
                $same = $existingRequest->transaction_type === 'reversal'
                    && (int) $existingRequest->reversal_of_id === $transactionId
                    && $existingRequest->request_hash === hash('sha256', json_encode([
                        'transaction_id' => $transactionId,
                        'date' => $data['transaction_date'],
                        'reason' => $data['notes'],
                    ], JSON_THROW_ON_ERROR));
                if ($same && TenantDatabase::table('journal_entries')
                    ->where('id', $existingRequest->journal_entry_id)->where('status', 'posted')->exists()) {
                    return (object) [
                        'id' => (int) $existingRequest->id,
                        'journal_entry_id' => (int) $existingRequest->journal_entry_id,
                        'replayed' => true,
                    ];
                }
                throw ValidationException::withMessages(['request_key' => 'مفتاح الطلب مستخدم لحركة أخرى أو أن القيد المرتبط غير مرحّل.']);
            }

            $alreadyReversed = TenantDatabase::table('supplier_transactions')->where('reversal_of_id', $transactionId)->exists();
            $entry = TenantDatabase::table('journal_entries')
                ->where('id', $original->journal_entry_id)
                ->where('status', 'posted')
                ->first();
            $lines = TenantDatabase::table('journal_lines')->where('entry_id', $original->journal_entry_id)->orderBy('id')->get();
            $supplierAccount = $this->ensureAccountForSupplier($lockedSupplier);
            $hasSupplierLine = $lines->contains(fn ($line): bool => (int) $line->account_id === (int) $supplierAccount->id);
            if ($alreadyReversed || ! $entry || $lines->count() !== 2 || ! $hasSupplierLine) {
                throw ValidationException::withMessages([
                    'transaction' => 'لا يمكن عكس هذه الحركة؛ تحقق من حالة القيد ومن عدم وجود عكس سابق.',
                ]);
            }

            foreach ($lines as $line) {
                $account = TenantDatabase::table('accounts')->where('id', $line->account_id)->first();
                if (! $account || (int) $account->tenant_id !== $tenantId) {
                    throw ValidationException::withMessages(['transaction' => 'القيد الأصلي يحتوي حسابًا غير تابع للشركة الحالية.']);
                }
            }

            $currency = $this->egpCurrency();
            $requestHash = hash('sha256', json_encode([
                'transaction_id' => $transactionId,
                'date' => $data['transaction_date'],
                'reason' => $data['notes'],
            ], JSON_THROW_ON_ERROR));
            $now = now();
            $movementNo = 'SUP-'.str_replace('-', '', $data['request_key']);
            $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                'tenant_id' => $tenantId,
                'movement_no' => $movementNo,
                'entry_date' => $data['transaction_date'],
                'description' => 'عكس حركة مورد: '.$lockedSupplier->name.' — '.$data['notes'],
                'region' => $entry->region,
                'status' => 'posted',
                'entry_type' => 'تسوية',
                'created_by' => auth()->id(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $reversalLines = $lines->map(fn ($line): array => [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $line->account_id,
                'debit' => $line->credit,
                'credit' => $line->debit,
            ])->all();
            TenantDatabase::table('journal_lines')->insert($reversalLines);

            $reversalId = TenantDatabase::table('supplier_transactions')->insertGetId([
                'tenant_id' => $tenantId,
                'supplier_id' => $lockedSupplier->id,
                'journal_entry_id' => $entryId,
                'currency_id' => $currency->id,
                'counterpart_account_id' => $original->counterpart_account_id,
                'reversal_of_id' => $original->id,
                'created_by' => auth()->id(),
                'transaction_type' => 'reversal',
                'request_key' => $data['request_key'],
                'request_hash' => $requestHash,
                'reference_number' => null,
                'notes' => $data['notes'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            TenantDatabase::table('audit_log')->insert([
                'tenant_id' => $tenantId,
                'user' => auth()->user()?->name,
                'action' => 'عكس حركة مورد',
                'details' => $lockedSupplier->name.' — '.$movementNo,
                'at' => $now,
            ]);

            return (object) ['id' => $reversalId, 'journal_entry_id' => $entryId, 'replayed' => false];
        });
    }

    public function postedPayableCents(int $accountId): int
    {
        $tenantId = TenantContext::id();
        if ($tenantId === null) {
            abort(403);
        }

        $net = DB::table('journal_lines as line')
            ->join('journal_entries as entry', function ($join) use ($tenantId): void {
                $join->on('entry.id', '=', 'line.entry_id')->where('entry.tenant_id', $tenantId);
            })
            ->where('line.account_id', $accountId)
            ->where('line.tenant_id', $tenantId)
            ->where('entry.status', 'posted')
            ->selectRaw('COALESCE(SUM(line.credit - line.debit), 0) AS net')
            ->value('net');

        return (int) round((float) $net * 100);
    }

    private function hasPostedActivity(int $accountId): bool
    {
        $tenantId = TenantContext::id();

        return DB::table('journal_lines as line')
            ->join('journal_entries as entry', function ($join) use ($tenantId): void {
                $join->on('entry.id', '=', 'line.entry_id')->where('entry.tenant_id', $tenantId);
            })
            ->where('line.tenant_id', $tenantId)
            ->where('line.account_id', $accountId)
            ->where('entry.status', 'posted')
            ->exists();
    }

    private function ensurePayablesParent(int $tenantId): object
    {
        $marked = TenantDatabase::table('accounts')->where('is_supplier_payables_parent', true)->lockForUpdate()->get();
        if ($marked->count() > 1 || $marked->contains(fn ($account): bool => $account->type !== 'خصوم')) {
            throw ValidationException::withMessages(['supplier' => 'يوجد أكثر من حساب أو نوع غير صالح لحساب ذمم الموردين.']);
        }
        if ($marked->isNotEmpty()) {
            return $marked->first();
        }

        $named = TenantDatabase::table('accounts')->whereIn('name', self::PARENT_NAMES)->lockForUpdate()->get();
        if ($named->count() > 1 || $named->contains(fn ($account): bool => $account->type !== 'خصوم')) {
            throw ValidationException::withMessages(['supplier' => 'يوجد حساب باسم ذمم الموردين بنوع متعارض؛ راجع دليل الحسابات يدويًا.']);
        }
        if ($named->isNotEmpty()) {
            $parent = $named->first();
            if ($parent->parent_account_id !== null || ! ctype_digit((string) $parent->acc_no)) {
                throw ValidationException::withMessages(['supplier' => 'حساب ذمم الموردين الحالي غير صالح كحساب أب.']);
            }
            TenantDatabase::table('accounts')->where('id', $parent->id)->update([
                'is_supplier_payables_parent' => true,
                'updated_at' => now(),
            ]);

            return $parent;
        }

        for ($number = 2100; $number <= 2199; $number++) {
            if (TenantDatabase::table('accounts')->where('acc_no', (string) $number)->exists()) {
                continue;
            }
            $parentId = TenantDatabase::table('accounts')->insertGetId([
                'tenant_id' => $tenantId,
                'acc_no' => (string) $number,
                'name' => 'ذمم الموردين',
                'type' => 'خصوم',
                'opening_balance' => 0,
                'budget' => 0,
                'parent_account_id' => null,
                'is_supplier_payables_parent' => true,
                'is_supplier_payables_parent_generated' => true,
                'is_supplier_account' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return TenantDatabase::table('accounts')->where('id', $parentId)->first();
        }

        throw ValidationException::withMessages(['supplier' => 'تعذر إيجاد رقم حساب متاح ضمن مجموعة الخصوم المتداولة 21.']);
    }

    private function nextSupplierAccountNumber(string $parentNumber): string
    {
        for ($suffix = 1; $suffix <= 99; $suffix++) {
            $candidate = $parentNumber.str_pad((string) $suffix, 2, '0', STR_PAD_LEFT);
            if (! TenantDatabase::table('accounts')->where('acc_no', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw ValidationException::withMessages(['supplier' => 'وصل دليل الحسابات إلى الحد المتاح للحسابات الفرعية للموردين.']);
    }

    private function counterpartAccount(string $type, array $data, int $tenantId): object
    {
        $account = TenantDatabase::table('accounts')
            ->where('id', $data['counterpart_account_id'])
            ->lockForUpdate()
            ->first();
        $allowedTypes = match ($type) {
            'payment' => ['أصول'],
            'opening' => ['حقوق ملكية'],
            'liability' => ['أصول', 'مصروفات'],
            'adjustment' => $data['direction'] === 'decrease'
                ? ['أصول', 'مصروفات', 'إيرادات']
                : ['أصول', 'مصروفات'],
        };
        $cashboxEligible = $type !== 'payment'
            || ($account && (bool) $account->is_cashbox && (bool) $account->is_active);
        if (! $account || (int) $account->tenant_id !== $tenantId
            || ! in_array($account->type, $allowedTypes, true)
            || ! $cashboxEligible
            || (bool) $account->is_supplier_account
            || (bool) $account->is_supplier_payables_parent
            || (string) $account->acc_no === '1201'
            || str_starts_with((string) $account->acc_no, 'COM-')
            || str_starts_with((string) $account->acc_no, 'EMP-')) {
            throw ValidationException::withMessages([
                'counterpart_account_id' => $type === 'payment'
                    ? 'اختر حساب صندوق أو بنك نشطًا ومخصصًا للاستلام والصرف ضمن الشركة الحالية.'
                    : 'الحساب المقابل غير تابع للشركة أو لا يتوافق مع نوع الحركة.',
            ]);
        }

        return $account;
    }

    private function journalLines(
        string $type,
        int $supplierAccountId,
        int $counterpartId,
        string $amount,
        ?string $direction = null,
    ): array
    {
        if ($type === 'payment' || ($type === 'adjustment' && $direction === 'decrease')) {
            return [
                ['account_id' => $supplierAccountId, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $counterpartId, 'debit' => 0, 'credit' => $amount],
            ];
        }

        return [
            ['account_id' => $counterpartId, 'debit' => $amount, 'credit' => 0],
            ['account_id' => $supplierAccountId, 'debit' => 0, 'credit' => $amount],
        ];
    }

    private function egpCurrency(): object
    {
        $currency = DB::table('currencies')->where('code', 'EGP')->where('is_active', true)->first();
        if (! $currency) {
            throw ValidationException::withMessages(['currency_code' => 'عملة EGP غير مفعّلة في إعدادات النظام.']);
        }

        return $currency;
    }

    private function description(string $type, Supplier $supplier, array $data): string
    {
        $prefix = match ($type) {
            'payment' => 'سداد إلى المورد',
            'opening' => 'رصيد افتتاحي للمورد',
            'liability' => 'إثبات مستحق للمورد',
            default => 'تسوية حساب المورد',
        };

        return $prefix.': '.$supplier->name.(! empty($data['notes']) ? ' — '.$data['notes'] : '');
    }

    private function replayOrReject(object $existing, Supplier $supplier, string $type, array $data, int $tenantId): object
    {
        $account = $this->ensureAccountForSupplier($supplier);
        $counterpart = TenantDatabase::table('accounts')->where('id', $data['counterpart_account_id'])->first();
        $egpCurrencyId = (int) DB::table('currencies')->where('code', 'EGP')->where('is_active', true)->value('id');
        $expectedHash = hash('sha256', json_encode([
            'supplier_id' => (int) $supplier->id,
            'type' => $type,
            'date' => $data['transaction_date'],
            'amount_cents' => $this->amountToCents($data['amount']),
            'counterpart_account_id' => (int) $data['counterpart_account_id'],
            'currency_code' => 'EGP',
            'reference_number' => $data['reference_number'] ?? null,
            'notes' => $data['notes'] ?? null,
            'region' => $data['region'],
            'direction' => $data['direction'] ?? null,
        ], JSON_THROW_ON_ERROR));
        $entryPosted = TenantDatabase::table('journal_entries')
            ->where('id', $existing->journal_entry_id)->where('status', 'posted')->exists();
        $lines = TenantDatabase::table('journal_lines')->where('entry_id', $existing->journal_entry_id)->get();
        if ($existing->request_hash !== $expectedHash
            || (int) $existing->supplier_id !== (int) $supplier->id
            || $existing->transaction_type !== $type
            || ! $entryPosted
            || (int) $existing->currency_id !== $egpCurrencyId
            || ! $counterpart
            || (int) $counterpart->tenant_id !== $tenantId
            || ! $this->linesMatch(
                $lines,
                $type,
                (int) $account->id,
                (int) $counterpart->id,
                $this->money($this->amountToCents($data['amount'])),
                $data['direction'] ?? null,
            )) {
            throw ValidationException::withMessages(['request_key' => 'مفتاح الطلب مستخدم بالفعل أو أن القيد المرتبط به غير مكتمل.']);
        }

        return (object) [
            'id' => (int) $existing->id,
            'supplier_id' => (int) $supplier->id,
            'journal_entry_id' => (int) $existing->journal_entry_id,
            'amount' => $this->money($this->amountToCents($data['amount'])),
            'replayed' => true,
        ];
    }

    private function linesMatch(
        $lines,
        string $type,
        int $supplierAccountId,
        int $counterpartId,
        string $amount,
        ?string $direction,
    ): bool
    {
        if ($lines->count() !== 2) {
            return false;
        }
        $expected = $this->journalLines($type, $supplierAccountId, $counterpartId, $amount, $direction);

        foreach ($expected as $line) {
            if (! $lines->contains(fn ($actual): bool => (int) $actual->account_id === $line['account_id']
                && $this->money($this->amountToCents($actual->debit)) === $this->money($this->amountToCents($line['debit']))
                && $this->money($this->amountToCents($actual->credit)) === $this->money($this->amountToCents($line['credit'])))) {
                return false;
            }
        }

        return true;
    }

    private function supplierAccountName(Supplier $supplier): string
    {
        return 'ذمم المورد: '.$supplier->name.' (#'.$supplier->id.')';
    }

    private function amountToCents(mixed $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/D', $value, $matches)) {
            throw ValidationException::withMessages(['amount' => 'أدخل مبلغًا صحيحًا لا يتجاوز دقتين عشريتين.']);
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
