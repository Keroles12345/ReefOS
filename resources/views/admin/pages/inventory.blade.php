@extends('admin.layouts.app')
@section('title')المخزون@endsection
@section('page_title')المخزون@endsection
@section('content')
<div class="reef-dashboard">
  @if(session('status'))<div class="alert ok" role="status">{{ session('status') }}</div>@endif
  @if($errors->any())<div class="alert err" role="alert">{{ $errors->first() }}</div>@endif

  <section class="reef-page-intro">
    <div>
      <p class="reef-page-eyebrow">إدارة الموارد</p>
      <h2>المخزون</h2>
      <p class="reef-page-description">الأرصدة والتكلفة محسوبة من حركات الشراء والصرف المرحّلة على حساب المخزون 1301.</p>
    </div>
  </section>

  @unless($inventoryAccountReady)
    <div class="alert err" role="alert">
      لا يمكن ترحيل حركات المخزون حتى يتوفر حساب نشط من نوع أصول برقم 1301 في دليل حسابات الشركة.
    </div>
  @endunless

  @systemPermission('inventory', 'create')
  <section class="grid-2" aria-label="إدارة المخزون">
    <div class="panel">
      <div class="panel-head"><h3>إضافة صنف</h3></div>
      <form method="post" action="{{ route('inventory.items.store') }}" class="panel-body grid-2">
        @csrf
        <div class="field">
          <label for="inventory-item-name">اسم الصنف</label>
          <input id="inventory-item-name" name="name" maxlength="160" value="{{ old('name') }}" required>
        </div>
        <div class="field">
          <label for="inventory-item-unit">وحدة القياس</label>
          <input id="inventory-item-unit" name="unit" maxlength="40" placeholder="قطعة، كجم، لتر..." value="{{ old('unit') }}" required>
        </div>
        <div class="j-actions"><button class="btn btn-gold" type="submit">إضافة الصنف</button></div>
      </form>
    </div>

    <div class="panel">
      <div class="panel-head"><h3>شراء / توريد مخزون</h3></div>
      @if($inventoryAccountReady && $itemOptions->count() && $regions->count() && (($cashAccounts->count() && $suppliers->count()) || ($cashAccounts->count()) || ($suppliers->count())))
        <form method="post" action="{{ route('inventory.purchases.store') }}" class="panel-body grid-2">
          @csrf
          <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
          <div class="field">
            <label for="purchase-item">الصنف</label>
            <select id="purchase-item" name="inventory_item_id" required>
              @foreach($itemOptions as $item)<option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</option>@endforeach
            </select>
          </div>
          <div class="field">
            <label for="purchase-quantity">الكمية</label>
            <input id="purchase-quantity" name="quantity" type="number" min="0.001" step="0.001" value="{{ old('quantity') }}" required>
          </div>
          <div class="field">
            <label for="purchase-unit-cost">تكلفة الوحدة</label>
            <input id="purchase-unit-cost" name="unit_cost" type="number" min="0.01" step="0.01" value="{{ old('unit_cost') }}" required>
          </div>
          <div class="field">
            <label for="purchase-payment-method">طريقة الدفع</label>
            <select id="purchase-payment-method" name="payment_method" required onchange="toggleInventoryPurchaseMethod()">
              <option value="cash">نقدي</option>
              <option value="credit">آجل</option>
            </select>
          </div>
          <div class="field" id="purchase-cash-account-field">
            <label for="purchase-cash-account">الصندوق / البنك</label>
            <select id="purchase-cash-account" name="cash_account_id">
              @foreach($cashAccounts as $account)
                <option value="{{ $account->id }}">{{ $account->acc_no }} — {{ $account->name }}</option>
              @endforeach
            </select>
          </div>
          <div class="field" id="purchase-supplier-field" hidden>
            <label for="purchase-supplier">المورد</label>
            <select id="purchase-supplier" name="supplier_id">
              @foreach($suppliers as $supplier)
                <option value="{{ $supplier->id }}">{{ $supplier->name }}@if($supplier->account) — {{ $supplier->account->acc_no }}@endif</option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="purchase-date">التاريخ</label>
            <input id="purchase-date" name="transaction_date" type="date" value="{{ old('transaction_date', $today) }}" required>
          </div>
          <div class="field">
            <label for="purchase-region">المنطقة</label>
            <select id="purchase-region" name="region" required>
              @foreach($regions as $region)<option value="{{ $region }}">{{ $region }}</option>@endforeach
            </select>
          </div>
          <div class="field">
            <label for="purchase-reference">رقم المرجع (اختياري)</label>
            <input id="purchase-reference" name="reference_number" maxlength="120" value="{{ old('reference_number') }}">
          </div>
          <div class="field">
            <label for="purchase-notes">ملاحظات (اختياري)</label>
            <input id="purchase-notes" name="notes" maxlength="2000" value="{{ old('notes') }}">
          </div>
          <div class="j-actions"><button class="btn btn-gold" type="submit">تسجيل الشراء</button></div>
        </form>
      @else
        <div class="panel-body hint">
          أضف صنفًا، وحسابًا مقابلًا نشطًا، ومنطقة فعالة لبدء تسجيل المشتريات.
        </div>
      @endif
    </div>

    <div class="panel">
      <div class="panel-head"><h3>صرف / استهلاك من المخزون</h3></div>
      @if($inventoryAccountReady && $itemOptions->count() && $expenseAccounts->count() && $regions->count())
        <form method="post" action="{{ route('inventory.withdrawals.store') }}" class="panel-body grid-2">
          @csrf
          <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
          <div class="field">
            <label for="withdraw-item">الصنف</label>
            <select id="withdraw-item" name="inventory_item_id" required>
              @foreach($itemOptions as $item)
                <option value="{{ $item->id }}">{{ $item->name }} — المتاح {{ number_format((float) $item->quantity_on_hand, 3) }} {{ $item->unit }}</option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="withdraw-quantity">الكمية</label>
            <input id="withdraw-quantity" name="quantity" type="number" min="0.001" step="0.001" value="{{ old('quantity') }}" required>
          </div>
          <div class="field">
            <label for="withdraw-counter-account">حساب المصروف المدين</label>
            <select id="withdraw-counter-account" name="counter_account_id" required>
              @foreach($expenseAccounts as $account)
                <option value="{{ $account->id }}">{{ $account->acc_no }} — {{ $account->name }}</option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="withdraw-date">التاريخ</label>
            <input id="withdraw-date" name="transaction_date" type="date" value="{{ old('transaction_date', $today) }}" required>
          </div>
          <div class="field">
            <label for="withdraw-region">المنطقة</label>
            <select id="withdraw-region" name="region" required>
              @foreach($regions as $region)<option value="{{ $region }}">{{ $region }}</option>@endforeach
            </select>
          </div>
          <div class="field">
            <label for="withdraw-reference">رقم المرجع (اختياري)</label>
            <input id="withdraw-reference" name="reference_number" maxlength="120" value="{{ old('reference_number') }}">
          </div>
          <div class="field">
            <label for="withdraw-notes">ملاحظات (اختياري)</label>
            <input id="withdraw-notes" name="notes" maxlength="2000" value="{{ old('notes') }}">
          </div>
          <div class="j-actions"><button class="btn btn-gold" type="submit">تسجيل الصرف</button></div>
        </form>
      @else
        <div class="panel-body hint">
          أضف صنفًا، وحساب مصروف نشطًا، ومنطقة فعالة لبدء تسجيل الصرف.
        </div>
      @endif
    </div>
  </section>
  @endsystemPermission

  <script>
  function toggleInventoryPurchaseMethod() {
    const method = document.getElementById('purchase-payment-method')?.value;
    if (!method) return;
    const cashField = document.getElementById('purchase-cash-account-field');
    const supplierField = document.getElementById('purchase-supplier-field');
    const cashSelect = document.getElementById('purchase-cash-account');
    const supplierSelect = document.getElementById('purchase-supplier');
    cashField.hidden = method !== 'cash';
    supplierField.hidden = method !== 'credit';
    cashSelect.required = method === 'cash';
    supplierSelect.required = method === 'credit';
  }
  document.addEventListener('DOMContentLoaded', toggleInventoryPurchaseMethod);
  </script>

  <section class="panel">
    <div class="panel-head"><h3>أرصدة الأصناف</h3></div>
    <div class="tbl-wrap">
      <table class="tbl">
        <caption class="sr-only">رصيد كل صنف ووحدة القياس ومتوسط التكلفة والقيمة الدفترية</caption>
        <thead>
          <tr>
            <th scope="col">الصنف</th>
            <th scope="col">الوحدة</th>
            <th scope="col" class="num">الكمية</th>
            <th scope="col" class="num">متوسط تكلفة الوحدة</th>
            <th scope="col" class="num">إجمالي القيمة</th>
            @if(\App\Support\SystemPermissions::allows($user, 'inventory', 'update'))<th scope="col">تعديل البيانات</th>@endif
          </tr>
        </thead>
        <tbody>
          @forelse($items as $item)
            <tr>
              <td>{{ $item->name }}</td>
              <td>{{ $item->unit }}</td>
              <td class="num">{{ number_format((float) $item->quantity_on_hand, 3) }}</td>
              <td class="num">{{ number_format($item->average_unit_cost, 2) }}</td>
              <td class="num">{{ number_format((float) $item->carrying_value, 2) }}</td>
              @if(\App\Support\SystemPermissions::allows($user, 'inventory', 'update'))
                <td>
                  <details>
                    <summary>تعديل</summary>
                    <form method="post" action="{{ route('inventory.items.update', $item->id) }}" class="grid-2">
                      @csrf
                      @method('put')
                      <div class="field"><label>اسم الصنف</label><input name="name" maxlength="160" value="{{ $item->name }}" required></div>
                      <div class="field"><label>وحدة القياس</label><input name="unit" maxlength="40" value="{{ $item->unit }}" required></div>
                      <button class="btn btn-dark" type="submit">حفظ</button>
                    </form>
                  </details>
                </td>
              @endif
            </tr>
          @empty
            <tr><td colspan="6" class="empty-state">لا توجد أصناف مخزون مسجلة حتى الآن.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="panel-body">{{ $items->links() }}</div>
  </section>

  <section class="panel">
    <div class="panel-head"><h3>آخر حركات المخزون</h3></div>
    <div class="tbl-wrap">
      <table class="tbl">
        <caption class="sr-only">آخر حركات الشراء والصرف المرتبطة بقيود محاسبية</caption>
        <thead>
          <tr>
            <th scope="col">التاريخ</th><th scope="col">الحركة</th><th scope="col">الصنف</th>
            <th scope="col" class="num">الكمية</th><th scope="col" class="num">التكلفة</th>
            <th scope="col">الحساب المقابل</th><th scope="col">رقم القيد</th>
          </tr>
        </thead>
        <tbody>
          @forelse($movements as $movement)
            <tr>
              <td>{{ $movement->transaction_date }}</td>
              <td>{{ $movement->movement_type === 'purchase' ? 'شراء' : 'صرف / استهلاك' }}</td>
              <td>{{ $movement->item_name }}</td>
              <td class="num">{{ number_format((float) $movement->quantity, 3) }} {{ $movement->unit }}</td>
              <td class="num">{{ number_format((float) $movement->total_cost, 2) }}</td>
              <td>{{ $movement->counter_account_number }} — {{ $movement->counter_account_name }}</td>
              <td>{{ $movement->movement_no }}</td>
            </tr>
          @empty
            <tr><td colspan="7" class="empty-state">لا توجد حركات مخزون مسجلة.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </section>
</div>
@endsection
