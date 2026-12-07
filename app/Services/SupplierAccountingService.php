<?php

namespace App\Services;

use App\Models\Supplier;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierAccountingService
{
    private const PAYABLES_PARENT_NUMBER = '2101';

    private const PAYABLES_PARENT_NAME = 'الموردون (الدائنون)';

    public function schemaReady(): bool
    {
        return Schema::hasColumn('accounts', 'is_supplier_account')
            && Schema::hasColumn('accounts', 'is_supplier_payables_parent')
            && Schema::hasColumn('accounts', 'parent_account_id')
            && Schema::hasColumn('accounts', 'is_cashbox')
            && Schema::hasColumn('accounts', 'is_active')
            && Schema::hasColumn('suppliers', 'account_id')
            && Schema::hasTable('supplier_transactions');
    }

    public function assertSchemaReady(): void
    {
        abort_unless(
            $this->schemaReady(),
            503,
            'مخطط محاسبة الموردين غير مكتمل. تحقّق من ترحيلات 2026_11_30_000003_add_company_collection_and_account_designations.php و2026_12_01_000001_add_supplier_accounting.php قبل ترحيل تكاليف العمليات.',
        );
    }

    public function assertPayablesParentReady(): void
    {
        $tenantId = TenantContext::id();
        if (! TenantContext::isInitialized() || $tenantId === null || $tenantId < 1
            || ! DB::table('tenants')->where('id', $tenantId)->where('status', true)->exists()) {
            throw ValidationException::withMessages([
                'supplier' => 'سياق الشركة غير صالح لحسابات الموردين.',
            ]);
        }

        $this->exactPayablesParent($tenantId, false);
    }

    public function assertEligibleOperationExpenseAccount(int $accountId): object
    {
        $this->assertSchemaReady();

        $tenantId = TenantContext::id();
        if (! TenantContext::isInitialized() || $tenantId === null || $tenantId < 1
            || ! DB::table('tenants')->where('id', $tenantId)->where('status', true)->exists()) {
            throw ValidationException::withMessages([
                'expense_account_id' => 'سياق الشركة غير صالح لاختيار حساب المصروف.',
            ]);
        }

        $account = TenantDatabase::table('accounts')
            ->where('id', $accountId)
            ->lockForUpdate()
            ->first();
        if (! $account || (int) $account->tenant_id !== $tenantId
            || $account->type !== 'مصروفات' || ! (bool) $account->is_active
            || (bool) $account->is_supplier_account
            || (bool) $account->is_supplier_payables_parent
            || (bool) $account->is_cashbox) {
            throw ValidationException::withMessages([
                'expense_account_id' => 'حساب المصروف غير نشط أو غير صالح للشركة الحالية.',
            ]);
        }

        return $account;
    }

    public function createSupplier(array $attributes): Supplier
    {
        $supplier = DB::transaction(fn (): Supplier => Supplier::query()->create($attributes));

        return $supplier->refresh();
    }

    public function ensureAccountForSupplier(Supplier $supplier): object
    {
        $this->assertSchemaReady();
        $tenantId = $this->assertTenantContext($supplier);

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
                $parent = $this->exactPayablesParent($tenantId, true);
                if (! $account || (int) $account->tenant_id !== $tenantId
                    || (int) $account->parent_account_id !== (int) $parent->id
                    || $account->type !== 'خصوم' || ! (bool) $account->is_supplier_account
                    || ! (bool) $account->is_active) {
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
            $parent = $this->exactPayablesParent($tenantId, true);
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
            $tenantId = $this->assertTenantContext($supplier);
            $account = $supplier->account_id
                ? TenantDatabase::table('accounts')->where('id', $supplier->account_id)->lockForUpdate()->first()
                : null;
            $parent = $this->exactPayablesParent($tenantId, true);
            if (! $account || (int) $account->tenant_id !== $tenantId
                || (int) $account->parent_account_id !== (int) $parent->id
                || ! (bool) $account->is_active
                || ! (bool) $account->is_supplier_account || $account->type !== 'خصوم') {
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
                $currencyCode = strtoupper((string) ($data['currency_code'] ?? ''));
                if ($amountCents <= 0 || ! in_array($currencyCode, ['EGP', 'EUR', 'GBP', 'USD'], true)) {
                    throw ValidationException::withMessages([
                        'amount' => 'يجب أن يكون مبلغ الحركة موجبًا وواحدة من العملات EGP أو EUR أو GBP أو USD.',
                    ]);
                }
                $counterpart = $this->counterpartAccount($type, $data, $tenantId);
                $currency = $this->activeCurrency($currencyCode);
                if (! $this->accountMatchesCurrency($counterpart, $currencyCode, (int) $currency->id)) {
                    throw ValidationException::withMessages([
                        'counterpart_account_id' => 'الحساب المقابل لا يطابق عملة الحركة.',
                    ]);
                }
                $exchangeRate = $currencyCode === 'EGP'
                    ? 1.0
                    : $this->currencyExchangeRate((int) $currency->id);
                $baseAmountCents = (int) round($amountCents * $exchangeRate);
                $baseAmount = $this->money($baseAmountCents);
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

                if ($type === 'adjustment' && $data['direction'] === 'decrease') {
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
                    'currency_code' => $currencyCode,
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
                    $baseAmount,
                    $data['direction'] ?? null,
                ));
                if (Schema::hasColumn('journal_lines', 'currency_id')
                    && Schema::hasColumn('journal_lines', 'currency_amount')) {
                    $journalLines = array_map(fn (array $line): array => $line + [
                        'currency_id' => (int) $currency->id,
                        'currency_amount' => $amount,
                        'exchange_rate' => $exchangeRate,
                    ], $journalLines);
                }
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
                    'details' => $lockedSupplier->name.' — '.$amount.' '.$currencyCode.' — '.$movementNo,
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

    /**
     * Writes an operation-derived supplier liability inside the caller's transaction.
     *
     * @param  array{
     *     expense_account_id:mixed, transaction_date:mixed, region:mixed, amount:mixed,
     *     operation_id:mixed, operation_journal_entry_id:mixed, operation_reference:mixed,
     *     source_assignment_id:mixed, resource_type:mixed, resource_id:mixed,
     *     resource_name_snapshot:mixed, resource_code_snapshot:mixed,
     *     resource_ownership_snapshot:mixed, cost_mode:mixed, participant_count:mixed,
     *     unit_cost:mixed
     * }  $snapshot
     */
    public function postOperationLiability(Supplier $supplier, array $snapshot): object
    {
        $this->assertSchemaReady();
        $tenantId = $this->assertTenantContext($supplier);
        if (DB::connection()->transactionLevel() < 1) {
            throw ValidationException::withMessages([
                'supplier' => 'يجب ترحيل تكلفة المورد ضمن معاملة ترحيل العملية.',
            ]);
        }

        $metadataColumns = [
            'source_operation_id',
            'source_assignment_id',
            'operation_journal_entry_id',
            'operation_reference',
            'resource_type',
            'resource_id',
            'resource_name_snapshot',
            'resource_code_snapshot',
            'resource_ownership_snapshot',
            'supplier_name_snapshot',
            'cost_mode',
            'participant_count',
            'unit_cost',
            'total_cost',
            'expense_account_id',
        ];
        foreach ($metadataColumns as $column) {
            if (! Schema::hasColumn('supplier_transactions', $column)) {
                abort(503, 'ترحيل بيانات تكلفة الموردين غير مطبق.');
            }
        }

        foreach ([
            'expense_account_id',
            'transaction_date',
            'region',
            'amount',
            'operation_id',
            'operation_journal_entry_id',
            'operation_reference',
            'source_assignment_id',
            'resource_type',
            'resource_id',
            'resource_name_snapshot',
            'resource_code_snapshot',
            'resource_ownership_snapshot',
            'cost_mode',
            'participant_count',
            'unit_cost',
        ] as $key) {
            if (! array_key_exists($key, $snapshot)) {
                throw ValidationException::withMessages([
                    'supplier' => 'بيانات تكلفة العملية غير مكتملة.',
                ]);
            }
        }

        $amountCents = $this->amountToCents($snapshot['amount']);
        $unitCostCents = $this->amountToCents($snapshot['unit_cost']);
        $participantCount = filter_var($snapshot['participant_count'], FILTER_VALIDATE_INT);
        $operationId = filter_var($snapshot['operation_id'], FILTER_VALIDATE_INT);
        $operationEntryId = filter_var($snapshot['operation_journal_entry_id'], FILTER_VALIDATE_INT);
        $assignmentId = filter_var($snapshot['source_assignment_id'], FILTER_VALIDATE_INT);
        $resourceId = filter_var($snapshot['resource_id'], FILTER_VALIDATE_INT);
        $expenseId = filter_var($snapshot['expense_account_id'], FILTER_VALIDATE_INT);
        $transactionDate = (string) $snapshot['transaction_date'];
        $region = trim((string) $snapshot['region']);
        $operationReference = trim((string) $snapshot['operation_reference']);
        $costMode = (string) $snapshot['cost_mode'];
        $resourceType = trim((string) $snapshot['resource_type']);
        $resourceName = trim((string) $snapshot['resource_name_snapshot']);
        $resourceCode = $snapshot['resource_code_snapshot'] === null
            ? null
            : trim((string) $snapshot['resource_code_snapshot']);
        $resourceOwnership = trim((string) $snapshot['resource_ownership_snapshot']);
        $resourceLabel = $resourceType === 'boat' ? 'مركب' : 'عربية';

        if ($amountCents <= 0 || $unitCostCents <= 0
            || $participantCount === false || $participantCount < 0
            || $operationId === false || $operationId < 1
            || $operationEntryId === false || $operationEntryId < 1
            || $assignmentId === false || $assignmentId < 1
            || $resourceId === false || $resourceId < 1
            || $expenseId === false || $expenseId < 1
            || ! in_array($costMode, ['fixed', 'per_participant'], true)
            || ($costMode === 'per_participant' && $participantCount < 1)
            || ($costMode === 'fixed' && $amountCents !== $unitCostCents)
            || ($costMode === 'per_participant' && $amountCents !== $unitCostCents * $participantCount)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $transactionDate)
            || ! checkdate((int) substr($transactionDate, 5, 2), (int) substr($transactionDate, 8, 2), (int) substr($transactionDate, 0, 4))
            || $region === '' || $operationReference === '' || $resourceType === ''
            || ! in_array($resourceType, ['boat', 'vehicle'], true)
            || $resourceName === '' || $resourceOwnership !== 'external') {
            throw ValidationException::withMessages([
                'amount' => 'بيانات تكلفة العملية أو مبلغها غير صالحة.',
            ]);
        }

        $lockedSupplier = Supplier::query()
            ->whereKey($supplier->id)
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->first();
        if (! $lockedSupplier || (int) $lockedSupplier->tenant_id !== $tenantId) {
            throw ValidationException::withMessages(['supplier' => 'المورد غير تابع للشركة الحالية.']);
        }

        $parent = $this->exactPayablesParent($tenantId, true);
        $supplierAccount = $lockedSupplier->account_id
            ? TenantDatabase::table('accounts')
                ->where('id', $lockedSupplier->account_id)
                ->lockForUpdate()
                ->first()
            : null;
        if (! $supplierAccount || (int) $supplierAccount->tenant_id !== $tenantId
            || (int) $supplierAccount->parent_account_id !== (int) $parent->id
            || $supplierAccount->type !== 'خصوم'
            || ! (bool) $supplierAccount->is_active
            || ! (bool) $supplierAccount->is_supplier_account) {
            throw ValidationException::withMessages([
                'supplier' => 'حساب المورد غير مرتبط بدليل الحسابات الصحيح أو غير نشط.',
            ]);
        }

        $this->assertEligibleOperationExpenseAccount($expenseId);

        $operationEntry = TenantDatabase::table('journal_entries')
            ->where('id', $operationEntryId)
            ->lockForUpdate()
            ->first();
        if (! $operationEntry || (int) $operationEntry->tenant_id !== $tenantId
            || $operationEntry->status !== 'posted') {
            throw ValidationException::withMessages([
                'operation_journal_entry_id' => 'قيد العملية غير مرحّل أو لا يتبع الشركة الحالية.',
            ]);
        }

        if (TenantDatabase::table('supplier_transactions')
            ->where('source_assignment_id', $assignmentId)
            ->lockForUpdate()
            ->exists()) {
            throw ValidationException::withMessages([
                'source_assignment_id' => 'تم ترحيل تكلفة هذا التكليف للمورد مسبقًا.',
            ]);
        }

        $currency = $this->egpCurrency();
        $now = now();
        $amount = $this->money($amountCents);
        $unitCost = $this->money($unitCostCents);
        $requestKey = (string) Str::uuid();
        $requestHash = hash('sha256', json_encode([
            'supplier_id' => (int) $lockedSupplier->id,
            'expense_account_id' => $expenseId,
            'operation_id' => $operationId,
            'operation_journal_entry_id' => $operationEntryId,
            'source_assignment_id' => $assignmentId,
            'amount_cents' => $amountCents,
            'unit_cost_cents' => $unitCostCents,
            'cost_mode' => $costMode,
            'participant_count' => $participantCount,
        ], JSON_THROW_ON_ERROR));
        $movementNo = 'SUP-'.str_replace('-', '', $requestKey);
        $entryId = TenantDatabase::table('journal_entries')->insertGetId([
            'tenant_id' => $tenantId,
            'movement_no' => $movementNo,
            'entry_date' => $transactionDate,
            'description' => 'تكلفة عملية للمورد ('.$resourceLabel.'): '.$lockedSupplier->name.' — '.$operationReference,
            'region' => $region,
            'status' => 'posted',
            'entry_type' => 'عادي',
            'created_by' => auth()->id(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        TenantDatabase::table('journal_lines')->insert([
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $expenseId,
                'debit' => $amount,
                'credit' => 0,
            ],
            [
                'tenant_id' => $tenantId,
                'entry_id' => $entryId,
                'account_id' => $supplierAccount->id,
                'debit' => 0,
                'credit' => $amount,
            ],
        ]);

        $transactionId = TenantDatabase::table('supplier_transactions')->insertGetId([
            'tenant_id' => $tenantId,
            'supplier_id' => $lockedSupplier->id,
            'journal_entry_id' => $entryId,
            'currency_id' => $currency->id,
            'counterpart_account_id' => $expenseId,
            'created_by' => auth()->id(),
            'transaction_type' => 'liability',
            'request_key' => $requestKey,
            'request_hash' => $requestHash,
            'reference_number' => null,
            'notes' => null,
            'source_operation_id' => $operationId,
            'source_assignment_id' => $assignmentId,
            'operation_journal_entry_id' => $operationEntryId,
            'operation_reference' => $operationReference,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'resource_name_snapshot' => $resourceName,
            'resource_code_snapshot' => $resourceCode,
            'resource_ownership_snapshot' => $resourceOwnership,
            'supplier_name_snapshot' => $lockedSupplier->name,
            'cost_mode' => $costMode,
            'participant_count' => $participantCount,
            'unit_cost' => $unitCost,
            'total_cost' => $amount,
            'expense_account_id' => $expenseId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        TenantDatabase::table('audit_log')->insert([
            'tenant_id' => $tenantId,
            'user' => auth()->user()?->name,
            'action' => 'ترحيل تكلفة تشغيل للمورد',
            'details' => $lockedSupplier->name.' — '.$operationReference.' — '.$amount.' EGP',
            'at' => $now,
        ]);

        return (object) [
            'id' => $transactionId,
            'supplier_transaction_id' => $transactionId,
            'journal_entry_id' => $entryId,
            'replayed' => false,
        ];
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

            $currency = TenantDatabase::table('currencies')
                ->where('id', $original->currency_id)
                ->where('is_active', true)
                ->first();
            abort_unless($currency, 422, 'عملة الحركة الأصلية غير مفعلة.');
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

    private function assertTenantContext(Supplier $supplier): int
    {
        $tenantId = TenantContext::id();
        if (! TenantContext::isInitialized() || $tenantId === null || $tenantId < 1
            || (int) $supplier->tenant_id !== $tenantId
            || ! DB::table('tenants')->where('id', $tenantId)->where('status', true)->exists()) {
            throw ValidationException::withMessages([
                'supplier' => 'سياق الشركة غير صالح أو لا يطابق المورد.',
            ]);
        }

        return $tenantId;
    }

    private function exactPayablesParent(int $tenantId, bool $lock): object
    {
        $query = TenantDatabase::table('accounts')->where('acc_no', self::PAYABLES_PARENT_NUMBER);
        if ($lock) {
            $query->lockForUpdate();
        }
        $parents = $query->get();
        $parent = $parents->count() === 1 ? $parents->first() : null;

        $markedQuery = TenantDatabase::table('accounts')->where('is_supplier_payables_parent', true);
        if ($lock) {
            $markedQuery->lockForUpdate();
        }
        $conflictingMarker = $markedQuery->get()->contains(
            fn ($account): bool => ! $parent || (int) $account->id !== (int) $parent->id,
        );

        if (! $parent || (int) $parent->tenant_id !== $tenantId
            || $parent->name !== self::PAYABLES_PARENT_NAME
            || $parent->type !== 'خصوم'
            || ! (bool) $parent->is_active
            || $parent->parent_account_id !== null
            || $conflictingMarker) {
            throw ValidationException::withMessages([
                'supplier' => 'يجب ضبط الحساب الموجود 2101 «الموردون (الدائنون)» كحساب خصوم جذري ونشط قبل المتابعة؛ لم يتم تعديل دليل الحسابات.',
            ]);
        }

        return $parent;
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
        if (! $account || (int) $account->tenant_id !== $tenantId
            || ! in_array($account->type, $allowedTypes, true)
            || ! (bool) $account->is_active
            || ($type === 'payment' && ! (bool) $account->is_cashbox)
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
    ): array {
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
        return $this->activeCurrency('EGP');
    }

    private function activeCurrency(string $currencyCode): object
    {
        $currency = DB::table('currencies')
            ->where('code', strtoupper($currencyCode))
            ->where('is_active', true)
            ->first();
        if (! $currency) {
            throw ValidationException::withMessages([
                'currency_code' => 'عملة '.$currencyCode.' غير مفعلة في إعدادات النظام.',
            ]);
        }

        return $currency;
    }

    private function accountMatchesCurrency(object $account, string $currencyCode, int $currencyId): bool
    {
        if (! Schema::hasColumn('accounts', 'currency_id')) {
            return $currencyCode === 'EGP';
        }

        return $account->currency_id === null
            ? $currencyCode === 'EGP'
            : (int) $account->currency_id === $currencyId;
    }

    private function currencyExchangeRate(int $currencyId): float
    {
        if (Schema::hasTable('tenant_currency_rates')) {
            $override = DB::table('tenant_currency_rates')
                ->where('tenant_id', TenantContext::id())
                ->where('currency_id', $currencyId)
                ->value('exchange_rate');
            if ($override !== null) {
                $rate = (float) $override;
                if (is_finite($rate) && $rate > 0) {
                    return $rate;
                }
            }
        }

        $rate = (float) DB::table('currencies')->where('id', $currencyId)->value('exchange_rate');
        return is_finite($rate) && $rate > 0 ? $rate : 1.0;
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
        $counterpart = $this->counterpartAccount($type, $data, $tenantId);
        $currencyCode = strtoupper((string) ($data['currency_code'] ?? ''));
        $currency = $this->activeCurrency($currencyCode);
        $currencyId = (int) $currency->id;
        $amountCents = $this->amountToCents($data['amount']);
        $expectedHash = hash('sha256', json_encode([
            'supplier_id' => (int) $supplier->id,
            'type' => $type,
            'date' => $data['transaction_date'],
            'amount_cents' => $amountCents,
            'counterpart_account_id' => (int) $data['counterpart_account_id'],
            'currency_code' => $currencyCode,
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
            || $amountCents <= 0
            || ! in_array($currencyCode, ['EGP', 'EUR', 'GBP', 'USD'], true)
            || ! $entryPosted
            || (int) $existing->currency_id !== $currencyId
            || ! $counterpart
            || (int) $counterpart->tenant_id !== $tenantId
            || ! $this->accountMatchesCurrency($counterpart, $currencyCode, $currencyId)
            || ! $this->linesMatch(
                $lines,
                $type,
                (int) $account->id,
                (int) $counterpart->id,
                $this->money((int) round($amountCents * (
                    $currencyCode === 'EGP'
                        ? 1.0
                        : $this->currencyExchangeRate($currencyId)
                ))),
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
    ): bool {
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
