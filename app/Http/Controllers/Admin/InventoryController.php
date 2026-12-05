<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\InventoryAccountingService;
use App\Support\TenantContext;
use App\Support\TenantDatabase;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(private InventoryAccountingService $inventory)
    {
    }

    public function index()
    {
        $this->inventory->assertSchemaReady();
        $items = TenantDatabase::table('inventory_items')
            ->where('is_active', true)
            ->orderBy('name')
            ->paginate(50);
        $items->getCollection()->transform(function (object $item): object {
            $quantity = (float) $item->quantity_on_hand;
            $item->average_unit_cost = $quantity > 0
                ? (float) $item->carrying_value / $quantity
                : 0.0;

            return $item;
        });
        $itemOptions = TenantDatabase::table('inventory_items')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'quantity_on_hand']);

        $purchaseAccounts = TenantDatabase::table('accounts')
            ->where('is_active', true)
            ->whereIn('type', ['أصول', 'خصوم'])
            ->whereNotIn('acc_no', ['1201', '1301'])
            ->where('acc_no', 'not like', 'COM-%')
            ->where('acc_no', 'not like', 'EMP-%')
            ->when(
                Schema::hasColumn('accounts', 'is_supplier_account'),
                fn ($query) => $query->where('is_supplier_account', false),
            )
            ->when(
                Schema::hasColumn('accounts', 'is_supplier_payables_parent'),
                fn ($query) => $query->where('is_supplier_payables_parent', false),
            )
            ->when(
                Schema::hasTable('suppliers') && Schema::hasColumn('suppliers', 'account_id'),
                fn ($query) => $query->whereNotIn(
                    'id',
                    TenantDatabase::table('suppliers')->select('account_id')->whereNotNull('account_id'),
                ),
            )
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name', 'type']);
        $cashAccounts = TenantDatabase::table('accounts')
            ->where('is_active', true)
            ->where('type', 'أصول')
            ->when(
                Schema::hasColumn('accounts', 'is_cashbox'),
                fn ($query) => $query->where('is_cashbox', true),
            )
            ->whereNotIn('acc_no', ['1301', '1201'])
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name']);
        $suppliers = Supplier::query()
            ->where('status', true)
            ->whereNotNull('account_id')
            ->with('account')
            ->orderBy('name')
            ->get(['id', 'name', 'account_id']);
        $expenseAccounts = TenantDatabase::table('accounts')
            ->where('is_active', true)
            ->where('type', 'مصروفات')
            ->orderBy('acc_no')
            ->get(['id', 'acc_no', 'name']);
        $regions = TenantDatabase::table('regions')
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name');

        $movements = TenantDatabase::table('inventory_movements as im')
            ->join('inventory_items as ii', function ($join): void {
                $join->on('ii.id', '=', 'im.inventory_item_id')
                    ->on('ii.tenant_id', '=', 'im.tenant_id');
            })
            ->join('journal_entries as je', function ($join): void {
                $join->on('je.id', '=', 'im.journal_entry_id')
                    ->on('je.tenant_id', '=', 'im.tenant_id');
            })
            ->join('accounts as a', function ($join): void {
                $join->on('a.id', '=', 'im.counter_account_id')
                    ->on('a.tenant_id', '=', 'im.tenant_id');
            })
            ->orderByDesc('im.transaction_date')
            ->orderByDesc('im.id')
            ->limit(25)
            ->get([
                'im.id',
                'im.movement_type',
                'im.quantity',
                'im.total_cost',
                'im.transaction_date',
                'im.reference_number',
                'ii.name as item_name',
                'ii.unit',
                'je.movement_no',
                'a.acc_no as counter_account_number',
                'a.name as counter_account_name',
            ]);

        return view('admin.pages.inventory', [
            'user' => auth()->user(),
            'roleName' => [
                'admin' => 'مدير النظام',
                'accountant' => 'محاسب',
                'viewer' => 'مشاهدة فقط',
                'account_user' => 'موظف حسابات',
            ][auth()->user()->role] ?? '',
            'items' => $items,
            'itemOptions' => $itemOptions,
            'movements' => $movements,
            'purchaseAccounts' => $purchaseAccounts,
            'cashAccounts' => $cashAccounts,
            'suppliers' => $suppliers,
            'expenseAccounts' => $expenseAccounts,
            'regions' => $regions,
            'inventoryAccountReady' => $this->inventory->inventoryAccountIsReady(),
            'today' => now()->toDateString(),
        ]);
    }

    public function storeItem(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'unit' => ['required', 'string', 'max:40'],
        ]);

        $this->inventory->createItem($data['name'], $data['unit']);

        return redirect()->route('inventory.index')->with('status', 'تمت إضافة الصنف إلى المخزون.');
    }

    public function updateItem(Request $request, int $item): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'unit' => ['required', 'string', 'max:40'],
        ]);

        $this->inventory->updateItem($item, $data['name'], $data['unit']);

        return redirect()->route('inventory.index')->with('status', 'تم تحديث بيانات الصنف.');
    }

    public function purchase(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'inventory_item_id' => [
                'required',
                'integer',
                Rule::exists('inventory_items', 'id')->where('tenant_id', TenantContext::id()),
            ],
            'quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,3})?$/D'],
            'unit_cost' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
            'payment_method' => ['required', 'in:cash,credit'],
            'supplier_id' => ['nullable', 'required_if:payment_method,credit', 'integer'],
            'cash_account_id' => ['nullable', 'required_if:payment_method,cash', 'integer'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'region' => [
                'required',
                'string',
                'max:100',
                Rule::exists('regions', 'name')->where('tenant_id', TenantContext::id())->where('is_active', true),
            ],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'request_key' => ['required', 'uuid'],
        ]);

        if ($data['payment_method'] === 'credit') {
            $supplier = Supplier::query()->whereKey($data['supplier_id'])
                ->where('status', true)
                ->whereNotNull('account_id')
                ->with('account')
                ->first();
            abort_unless($supplier, 422, 'المورد أو حسابه غير صالح.');
            $data['supplier_id'] = (int) $supplier->id;
            $data['counter_account_id'] = (int) $supplier->account_id;
        } else {
            $cashAccount = TenantDatabase::table('accounts')
                ->where('id', $data['cash_account_id'])
                ->where('type', 'أصول')
                ->where('is_active', true)
                ->when(
                    Schema::hasColumn('accounts', 'is_cashbox'),
                    fn ($query) => $query->where('is_cashbox', true),
                )
                ->first();
            abort_unless($cashAccount, 422, 'اختر صندوقًا أو بنكًا نشطًا صالحًا.');
            $data['counter_account_id'] = (int) $cashAccount->id;
        }

        $this->inventory->purchase($data);

        return redirect()->route('inventory.index')->with('status', 'تم تسجيل شراء المخزون وترحيل القيد.');
    }

    public function withdraw(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'inventory_item_id' => [
                'required',
                'integer',
                Rule::exists('inventory_items', 'id')->where('tenant_id', TenantContext::id()),
            ],
            'quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,3})?$/D'],
            'counter_account_id' => ['required', 'integer'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'region' => [
                'required',
                'string',
                'max:100',
                Rule::exists('regions', 'name')->where('tenant_id', TenantContext::id())->where('is_active', true),
            ],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'request_key' => ['required', 'uuid'],
        ]);

        $this->inventory->withdraw($data);

        return redirect()->route('inventory.index')->with('status', 'تم صرف الكمية وتسجيل تكلفتها محاسبيًا.');
    }
}
