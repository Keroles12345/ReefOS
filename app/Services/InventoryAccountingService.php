<?php

namespace App\Services;

use App\Models\Supplier;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class InventoryAccountingService
{
    private const INVENTORY_ACCOUNT_NUMBER = '1301';

    private const MAX_MONEY_CENTS = 999999999999999;

    private const MAX_QUANTITY_MILLI = 999999999999999;

    public function __construct(private SupplierAccountingService $suppliers)
    {
    }

    public function assertSchemaReady(): void
    {
        abort_unless(
            Schema::hasTable('inventory_items')
                && Schema::hasTable('inventory_movements')
                && Schema::hasColumn('accounts', 'is_active'),
            503,
            'مخطط المخزون غير مكتمل. طبّق ترحيل إنشاء جداول المخزون وتأكد من توفر حالة الحسابات.',
        );
    }

    public function inventoryAccountIsReady(): bool
    {
        $account = TenantDatabase::table('accounts')
            ->where('acc_no', self::INVENTORY_ACCOUNT_NUMBER)
            ->first();

        return $account !== null
            && $account->type === 'أصول'
            && (bool) $account->is_active;
    }

    public function createItem(string $name, string $unit): void
    {
        $tenantId = $this->assertTenantContext();
        $name = trim($name);
        $unit = trim($unit);

        if ($name === '' || $unit === '') {
            throw ValidationException::withMessages(['name' => 'اسم الصنف ووحدة القياس مطلوبان.']);
        }

        TenantDatabase::table('inventory_items')->insert([
            'tenant_id' => $tenantId,
            'name' => $name,
            'unit' => $unit,
            'quantity_on_hand' => '0.000',
            'carrying_value' => '0.00',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit('إضافة صنف للمخزون', $name);
    }

    public function updateItem(int $itemId, string $name, string $unit): void
    {
        $this->assertTenantContext();
        $item = TenantDatabase::table('inventory_items')->where('id', $itemId)->first();
        abort_if(! $item, 404);

        TenantDatabase::table('inventory_items')->where('id', $itemId)->update([
            'name' => trim($name),
            'unit' => trim($unit),
            'updated_at' => now(),
        ]);
        $this->audit('تعديل صنف المخزون', trim($name));
    }

    public function purchase(array $data): object
    {
        return $this->recordMovement('purchase', $data);
    }

    public function withdraw(array $data): object
    {
        return $this->recordMovement('withdrawal', $data);
    }

    private function recordMovement(string $type, array $data): object
    {
        $tenantId = $this->assertTenantContext();
        $this->assertSchemaReady();

        if ($type === 'purchase' && ($data['payment_method'] ?? null) === 'credit') {
            return $this->recordCreditPurchase($tenantId, $data);
        }

        $quantityMilli = $this->quantityToMilli((string) $data['quantity']);
        $unitCostCents = $type === 'purchase'
            ? $this->moneyToCents((string) $data['unit_cost'])
            : null;
        $canonical = [
            'type' => $type,
            'item_id' => (int) $data['inventory_item_id'],
            'quantity_milli' => $quantityMilli,
            'unit_cost_cents' => $unitCostCents,
            'counter_account_id' => (int) $data['counter_account_id'],
            'transaction_date' => $data['transaction_date'],
            'region' => $data['region'],
            'reference_number' => $data['reference_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
        $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($data, $canonical, $requestHash, $tenantId, $type, $quantityMilli, $unitCostCents): object {
                $existing = TenantDatabase::table('inventory_movements')
                    ->where('request_key', $data['request_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->replayOrReject($existing, $requestHash);
                }

                $item = TenantDatabase::table('inventory_items')
                    ->where('id', $canonical['item_id'])
                    ->lockForUpdate()
                    ->first();
                abort_if(! $item, 404);
                if (! (bool) $item->is_active) {
                    throw ValidationException::withMessages(['inventory_item_id' => 'الصنف غير نشط.']);
                }

                $inventoryAccount = $this->assertInventoryAccount();
                $counterAccount = $this->assertCounterAccount(
                    (int) $canonical['counter_account_id'],
                    $type,
                );
                $this->assertActiveRegion((string) $canonical['region']);

                $currentQuantity = $this->quantityToMilli((string) $item->quantity_on_hand, true);
                $currentValue = $this->moneyToCents((string) $item->carrying_value, true);
                if ($type === 'purchase') {
                    $totalCents = $this->multiplyQuantityAndUnitCost($quantityMilli, (int) $unitCostCents);
                    $newQuantity = $currentQuantity + $quantityMilli;
                    $newValue = $currentValue + $totalCents;
                    $movementUnitCost = $this->formatMoney((int) $unitCostCents);
                    $debitAccountId = (int) $inventoryAccount->id;
                    $creditAccountId = (int) $counterAccount->id;
                    $auditAction = 'توريد مخزون';
                } else {
                    if ($quantityMilli > $currentQuantity) {
                        throw ValidationException::withMessages([
                            'quantity' => 'الكمية المطلوبة أكبر من الرصيد المتاح للصنف.',
                        ]);
                    }

                    $totalCents = $quantityMilli === $currentQuantity
                        ? $currentValue
                        : $this->proportionalCents($currentValue, $quantityMilli, $currentQuantity);
                    if ($totalCents <= 0) {
                        throw ValidationException::withMessages([
                            'quantity' => 'تكلفة الكمية المصروفة أقل من أصغر وحدة نقدية مسموح بها.',
                        ]);
                    }

                    $newQuantity = $currentQuantity - $quantityMilli;
                    $newValue = $newQuantity === 0 ? 0 : $currentValue - $totalCents;
                    $movementUnitCost = null;
                    $debitAccountId = (int) $counterAccount->id;
                    $creditAccountId = (int) $inventoryAccount->id;
                    $auditAction = 'صرف من المخزون';
                }

                if ($newQuantity > self::MAX_QUANTITY_MILLI || $newValue > self::MAX_MONEY_CENTS) {
                    throw ValidationException::withMessages([
                        'quantity' => 'قيمة الحركة تتجاوز الحد الأقصى المسموح به.',
                    ]);
                }

                $now = now();
                $movementNo = 'INV-'.str_replace('-', '', (string) $data['request_key']);
                $entryId = TenantDatabase::table('journal_entries')->insertGetId([
                    'movement_no' => $movementNo,
                    'entry_date' => $data['transaction_date'],
                    'description' => $this->journalDescription($type, (string) $item->name, $data['reference_number'] ?? null),
                    'region' => $data['region'],
                    'status' => 'posted',
                    'entry_type' => 'عادي',
                    'created_by' => auth()->id(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $movementId = TenantDatabase::table('inventory_movements')->insertGetId([
                    'tenant_id' => $tenantId,
                    'inventory_item_id' => $item->id,
                    'journal_entry_id' => $entryId,
                    'counter_account_id' => $counterAccount->id,
                    'created_by' => auth()->id(),
                    'movement_type' => $type,
                    'quantity' => $this->formatQuantity($quantityMilli),
                    'unit_cost' => $movementUnitCost,
                    'total_cost' => $this->formatMoney($totalCents),
                    'transaction_date' => $data['transaction_date'],
                    'region' => $data['region'],
                    'reference_number' => $data['reference_number'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'request_key' => $data['request_key'],
                    'request_hash' => $requestHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                TenantDatabase::table('journal_lines')->insert([
                    [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                        'account_id' => $debitAccountId,
                        'debit' => $this->formatMoney($totalCents),
                        'credit' => '0.00',
                    ],
                    [
                        'tenant_id' => $tenantId,
                        'entry_id' => $entryId,
                        'account_id' => $creditAccountId,
                        'debit' => '0.00',
                        'credit' => $this->formatMoney($totalCents),
                    ],
                ]);

                TenantDatabase::table('inventory_items')->where('id', $item->id)->update([
                    'quantity_on_hand' => $this->formatQuantity($newQuantity),
                    'carrying_value' => $this->formatMoney($newValue),
                    'updated_at' => $now,
                ]);
                $this->audit($auditAction, $item->name.' — '.$this->formatQuantity($quantityMilli).' '.$item->unit);

                return TenantDatabase::table('inventory_movements')->where('id', $movementId)->first();
            });
        } catch (QueryException $exception) {
            $existing = TenantDatabase::table('inventory_movements')
                ->where('request_key', $data['request_key'])
                ->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replayOrReject($existing, $requestHash);
        }
    }

    private function recordCreditPurchase(int $tenantId, array $data): object
    {
        $quantityMilli = $this->quantityToMilli((string) $data['quantity']);
        $unitCostCents = $this->moneyToCents((string) $data['unit_cost']);
        $supplierId = filter_var($data['supplier_id'] ?? null, FILTER_VALIDATE_INT);
        if (! $supplierId || $supplierId < 1) {
            throw ValidationException::withMessages([
                'supplier_id' => 'اختر موردًا صالحًا للشراء الآجل.',
            ]);
        }

        $canonical = [
            'type' => 'purchase',
            'payment_method' => 'credit',
            'item_id' => (int) $data['inventory_item_id'],
            'supplier_id' => (int) $supplierId,
            'quantity_milli' => $quantityMilli,
            'unit_cost_cents' => $unitCostCents,
            'transaction_date' => $data['transaction_date'],
            'region' => $data['region'],
            'reference_number' => $data['reference_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
        $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use (
                $tenantId,
                $data,
                $canonical,
                $requestHash,
                $quantityMilli,
                $unitCostCents,
                $supplierId,
            ): object {
                $existing = TenantDatabase::table('inventory_movements')
                    ->where('request_key', $data['request_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    return $this->replayOrReject($existing, $requestHash);
                }

                $item = TenantDatabase::table('inventory_items')
                    ->where('id', $canonical['item_id'])
                    ->lockForUpdate()
                    ->first();
                abort_if(! $item, 404);
                if (! (bool) $item->is_active) {
                    throw ValidationException::withMessages(['inventory_item_id' => 'الصنف غير نشط.']);
                }

                $supplier = Supplier::query()->whereKey($supplierId)->lockForUpdate()->first();
                abort_if(! $supplier || (int) $supplier->tenant_id !== $tenantId, 404);
                if (! (bool) $supplier->status) {
                    throw ValidationException::withMessages([
                        'supplier_id' => 'لا يمكن تسجيل شراء آجل لمورد غير نشط.',
                    ]);
                }
                if (! $supplier->account_id) {
                    throw ValidationException::withMessages([
                        'supplier_id' => 'حساب المورد غير مربوط بدليل الحسابات.',
                    ]);
                }

                $inventoryAccount = $this->assertInventoryAccount();
                $this->assertActiveRegion((string) $canonical['region']);
                $totalCents = $this->multiplyQuantityAndUnitCost($quantityMilli, $unitCostCents);

                $supplierTransaction = $this->suppliers->postTransaction($supplier, 'liability', [
                    'amount' => $this->formatMoney($totalCents),
                    'transaction_date' => $canonical['transaction_date'],
                    'currency_code' => 'EGP',
                    'counterpart_account_id' => $inventoryAccount->id,
                    'reference_number' => $canonical['reference_number'],
                    'notes' => 'شراء مخزون آجل'.($canonical['notes'] ? ' — '.$canonical['notes'] : ''),
                    'region' => $canonical['region'],
                    'request_key' => $data['request_key'],
                ]);

                $currentQuantity = $this->quantityToMilli((string) $item->quantity_on_hand, true);
                $currentValue = $this->moneyToCents((string) $item->carrying_value, true);
                $newQuantity = $currentQuantity + $quantityMilli;
                $newValue = $currentValue + $totalCents;
                if ($newQuantity > self::MAX_QUANTITY_MILLI || $newValue > self::MAX_MONEY_CENTS) {
                    throw ValidationException::withMessages([
                        'quantity' => 'قيمة حركة الشراء تتجاوز الحد الأقصى المسموح به.',
                    ]);
                }

                $now = now();
                $movementId = TenantDatabase::table('inventory_movements')->insertGetId([
                    'tenant_id' => $tenantId,
                    'inventory_item_id' => $item->id,
                    'journal_entry_id' => $supplierTransaction->journal_entry_id,
                    'counter_account_id' => $supplier->account_id,
                    'supplier_id' => $supplier->id,
                    'created_by' => auth()->id(),
                    'movement_type' => 'purchase',
                    'payment_method' => 'credit',
                    'quantity' => $this->formatQuantity($quantityMilli),
                    'unit_cost' => $this->formatMoney($unitCostCents),
                    'total_cost' => $this->formatMoney($totalCents),
                    'transaction_date' => $canonical['transaction_date'],
                    'region' => $canonical['region'],
                    'reference_number' => $canonical['reference_number'],
                    'notes' => $canonical['notes'],
                    'request_key' => $data['request_key'],
                    'request_hash' => $requestHash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                TenantDatabase::table('inventory_items')->where('id', $item->id)->update([
                    'quantity_on_hand' => $this->formatQuantity($newQuantity),
                    'carrying_value' => $this->formatMoney($newValue),
                    'updated_at' => $now,
                ]);
                $this->audit(
                    'توريد مخزون آجل',
                    $item->name.' — '.$this->formatQuantity($quantityMilli).' '.$item->unit.' — '.$supplier->name,
                );

                return TenantDatabase::table('inventory_movements')->where('id', $movementId)->first();
            });
        } catch (QueryException $exception) {
            $existing = TenantDatabase::table('inventory_movements')
                ->where('request_key', $data['request_key'])
                ->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replayOrReject($existing, $requestHash);
        }
    }

    private function replayOrReject(object $existing, string $requestHash): object
    {
        if (! hash_equals((string) $existing->request_hash, $requestHash)) {
            throw ValidationException::withMessages([
                'request_key' => 'مفتاح العملية مستخدم لحركة مخزون مختلفة.',
            ]);
        }

        return $existing;
    }

    private function assertInventoryAccount(): object
    {
        $account = TenantDatabase::table('accounts')
            ->where('acc_no', self::INVENTORY_ACCOUNT_NUMBER)
            ->lockForUpdate()
            ->first();

        if (! $account || $account->type !== 'أصول' || ! (bool) $account->is_active) {
            throw ValidationException::withMessages([
                'inventory' => 'يجب توفر حساب مخزون نشط من نوع أصول برقم 1301 في دليل حسابات الشركة.',
            ]);
        }

        return $account;
    }

    private function assertCounterAccount(int $accountId, string $movementType): object
    {
        $account = TenantDatabase::table('accounts')
            ->where('id', $accountId)
            ->lockForUpdate()
            ->first();
        $allowedTypes = $movementType === 'purchase'
            ? ['أصول', 'خصوم']
            : ['مصروفات'];
        $isSupplierAccount = Schema::hasColumn('accounts', 'is_supplier_account')
            && (bool) ($account->is_supplier_account ?? false);
        $isSupplierParent = Schema::hasColumn('accounts', 'is_supplier_payables_parent')
            && (bool) ($account->is_supplier_payables_parent ?? false);
        $isSupplierLinked = Schema::hasTable('suppliers')
            && Schema::hasColumn('suppliers', 'account_id')
            && TenantDatabase::table('suppliers')->where('account_id', $accountId)->exists();

        if (! $account || ! (bool) $account->is_active
            || ! in_array($account->type, $allowedTypes, true)
            || (string) $account->acc_no === self::INVENTORY_ACCOUNT_NUMBER
            || in_array((string) $account->acc_no, ['1201'], true)
            || str_starts_with((string) $account->acc_no, 'COM-')
            || str_starts_with((string) $account->acc_no, 'EMP-')
            || $isSupplierAccount
            || $isSupplierParent
            || $isSupplierLinked) {
            throw ValidationException::withMessages([
                'counter_account_id' => $movementType === 'purchase'
                    ? 'اختر حساب أصل أو خصم نشطًا وغير مخصص للمخزون أو الذمم المحمية.'
                    : 'اختر حساب مصروفات نشطًا تابعًا للشركة.',
            ]);
        }

        return $account;
    }

    private function assertActiveRegion(string $region): void
    {
        if (! TenantDatabase::table('regions')->where('name', $region)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'region' => 'المنطقة المختارة غير نشطة أو لا تتبع الشركة الحالية.',
            ]);
        }
    }

    private function assertTenantContext(): int
    {
        $tenantId = TenantContext::id();
        if (! TenantContext::isInitialized() || $tenantId === null || $tenantId < 1
            || ! DB::table('tenants')->where('id', $tenantId)->where('status', true)->exists()) {
            abort(403, 'تعذر تحديد الشركة الحالية.');
        }

        return $tenantId;
    }

    private function quantityToMilli(string $quantity, bool $allowZero = false): int
    {
        if (! preg_match('/^\d{1,12}(?:\.\d{1,3})?$/D', $quantity)) {
            throw ValidationException::withMessages(['quantity' => 'أدخل كمية موجبة حتى ثلاث خانات عشرية.']);
        }

        [$whole, $fraction] = array_pad(explode('.', $quantity, 2), 2, '');
        $milli = ((int) $whole * 1000) + (int) str_pad($fraction, 3, '0');
        if ($milli < ($allowZero ? 0 : 1) || $milli > self::MAX_QUANTITY_MILLI) {
            throw ValidationException::withMessages(['quantity' => 'الكمية خارج النطاق المسموح.']);
        }

        return $milli;
    }

    private function moneyToCents(string $amount, bool $allowZero = false): int
    {
        if (! preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $amount)) {
            throw ValidationException::withMessages(['unit_cost' => 'أدخل تكلفة موجبة حتى منزلتين عشريتين.']);
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $cents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($cents < ($allowZero ? 0 : 1) || $cents > self::MAX_MONEY_CENTS) {
            throw ValidationException::withMessages(['unit_cost' => 'التكلفة خارج النطاق المسموح.']);
        }

        return $cents;
    }

    private function multiplyQuantityAndUnitCost(int $quantityMilli, int $unitCostCents): int
    {
        if ($quantityMilli > intdiv(PHP_INT_MAX, $unitCostCents)) {
            throw ValidationException::withMessages(['quantity' => 'إجمالي تكلفة الشراء يتجاوز الحد المسموح.']);
        }

        $product = $quantityMilli * $unitCostCents;
        $total = intdiv($product, 1000);
        if (($product % 1000) >= 500) {
            $total++;
        }
        if ($total < 1 || $total > self::MAX_MONEY_CENTS) {
            throw ValidationException::withMessages(['unit_cost' => 'إجمالي تكلفة الشراء خارج النطاق المسموح.']);
        }

        return $total;
    }

    private function proportionalCents(int $totalCents, int $quantityMilli, int $availableMilli): int
    {
        $wholeCents = intdiv($totalCents, $availableMilli) * $quantityMilli;
        $remainderCents = $totalCents % $availableMilli;

        return $wholeCents + $this->multiplyDivideRounded($remainderCents, $quantityMilli, $availableMilli);
    }

    private function multiplyDivideRounded(int $numerator, int $multiplier, int $denominator): int
    {
        $quotient = 0;
        $remainder = 0;
        foreach (str_split(decbin($multiplier)) as $bit) {
            $quotient *= 2;
            $remainder *= 2;
            if ($remainder >= $denominator) {
                $remainder -= $denominator;
                $quotient++;
            }
            if ($bit === '1') {
                $remainder += $numerator;
                if ($remainder >= $denominator) {
                    $remainder -= $denominator;
                    $quotient++;
                }
            }
        }

        if ($remainder >= intdiv($denominator, 2) + ($denominator % 2)) {
            $quotient++;
        }

        return $quotient;
    }

    private function formatQuantity(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function formatMoney(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function journalDescription(string $type, string $itemName, ?string $reference): string
    {
        $description = ($type === 'purchase' ? 'توريد مخزون: ' : 'صرف مخزون: ').$itemName;

        return $reference ? $description.' — '.$reference : $description;
    }

    private function audit(string $action, string $details): void
    {
        TenantDatabase::table('audit_log')->insert([
            'user' => auth()->user()?->name,
            'action' => $action,
            'details' => $details,
            'at' => now(),
        ]);
    }
}
