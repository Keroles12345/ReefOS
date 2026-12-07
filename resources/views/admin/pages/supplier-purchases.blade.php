@extends('admin.layouts.app')
@section('title')مشتريات الموردين@endsection
@section('page_title')مشتريات الموردين@endsection
@section('content')
<div class="reef-dashboard">
  @if(session('status'))<div class="alert ok">{{ session('status') }}</div>@endif

  <div class="panel">
    <div class="panel-head">
      <div>
        <h3>مشتريات الموردين</h3>
        <p>تُسجل المشتريات الآجلة في كشف حساب المورد، وتُخفّض دفعات السداد رصيده المستحق.</p>
      </div>
      @systemPermission('supplier_purchases', 'create')
      <button class="btn btn-gold" type="button" onclick="openPurchaseModal()">＋ شراء جديد</button>
      @endsystemPermission
    </div>
    <form method="GET" class="grid-2">
      <div class="field">
        <label for="purchase-supplier-filter">المورد</label>
        <select id="purchase-supplier-filter" name="supplier_id">
          <option value="">كل الموردين</option>
          @foreach($suppliers as $supplier)
            <option value="{{ $supplier->id }}" @selected((string) ($filters['supplier_id'] ?? '') === (string) $supplier->id)>{{ $supplier->name }}</option>
          @endforeach
        </select>
      </div>
      <div class="field">
        <label for="purchase-method-filter">طريقة الدفع</label>
        <select id="purchase-method-filter" name="payment_method">
          <option value="">الكل</option>
          <option value="credit" @selected(($filters['payment_method'] ?? '') === 'credit')>آجل</option>
          <option value="cash" @selected(($filters['payment_method'] ?? '') === 'cash')>نقدي</option>
        </select>
      </div>
      <div class="j-actions">
        <button class="btn btn-gold" type="submit">تصفية</button>
        <a class="btn btn-dark" href="{{ route('accounting.suppliers.purchases') }}">مسح</a>
      </div>
    </form>
  </div>

  <div class="panel">
    <div class="tbl-wrap">
      <table class="tbl">
        <thead>
          <tr><th>التاريخ</th><th>المورد</th><th>المرجع</th><th>طريقة الدفع</th><th>الإجمالي</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th><th>الإجراء</th></tr>
        </thead>
        <tbody>
          @forelse($purchases as $purchase)
            <tr>
              <td>{{ $purchase->purchase_date->toDateString() }}</td>
              <td>{{ $purchase->supplier->name }}</td>
              <td dir="ltr">{{ $purchase->reference_number ?: '—' }}</td>
              <td>{{ $purchase->payment_method === 'credit' ? 'آجل' : 'نقدي' }}</td>
              <td class="num">{{ number_format((float) $purchase->amount, 2) }} {{ $purchase->currency_code }}</td>
              <td class="num">{{ number_format((float) $purchase->paid_amount, 2) }} {{ $purchase->currency_code }}</td>
              <td class="num">{{ number_format(max(0, (float) $purchase->amount - (float) $purchase->paid_amount), 2) }} {{ $purchase->currency_code }}</td>
              <td>
                @if($purchase->status === 'paid') مدفوعة
                @elseif($purchase->status === 'partial') مدفوعة جزئيًا
                @else غير مدفوعة
                @endif
              </td>
              <td>
                @if($purchase->payment_method === 'credit' && $purchase->status !== 'paid')
                  @systemPermission('supplier_purchases', 'create')
                  <button class="btn btn-gold btn-sm" type="button"
                    data-pay-purchase="{{ $purchase->id }}"
                    data-name="{{ $purchase->supplier->name }}"
                    data-currency="{{ $purchase->currency_code }}"
                    data-remaining="{{ number_format(max(0, (float) $purchase->amount - (float) $purchase->paid_amount), 2, '.', '') }}"
                    onclick="openPaymentModal(this)">تسجيل دفعة</button>
                  @endsystemPermission
                @else
                  —
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="9" class="empty-state">لا توجد مشتريات مسجلة.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</div>

@systemPermission('supplier_purchases', 'create')
<div class="modal-overlay" id="purchase-create-modal" role="dialog" aria-modal="true">
  <div class="modal">
    <div class="modal-head">
      <h3>تسجيل شراء جديد</h3>
      <button class="modal-close" type="button" onclick="closePurchaseModal('purchase-create-modal')">×</button>
    </div>
    <form method="POST" action="{{ route('accounting.suppliers.purchases.store') }}">
      @csrf
      <input type="hidden" name="request_key" value="{{ $requestKey }}">
      <div class="modal-body">
        @if($errors->any())<div class="alert err">{{ $errors->first() }}</div>@endif
        <div class="grid-2">
          <div class="field">
            <label for="purchase-supplier">المورد *</label>
            <select id="purchase-supplier" name="supplier_id" required>
              <option value="">اختر المورد</option>
              @foreach($suppliers as $supplier)
                <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="purchase-expense">حساب المصروف / المشتريات *</label>
            <select id="purchase-expense" name="expense_account_id" required>
              <option value="">اختر الحساب</option>
              @foreach($expenseAccounts as $account)
                <option value="{{ $account->id }}" data-currency-id="{{ $account->currency_id ?? '' }}">{{ $account->acc_no }} — {{ $account->name }}</option>
              @endforeach
            </select>
          </div>
          <div class="field"><label for="purchase-date">التاريخ *</label><input id="purchase-date" type="date" name="purchase_date" value="{{ now()->toDateString() }}" required></div>
          <div class="field">
            <label for="purchase-currency">العملة *</label>
            <select id="purchase-currency" name="currency_code" required>
              @foreach($currencies as $currency)
                <option value="{{ $currency->code }}">{{ $currency->code }} — {{ $currency->name ?? $currency->code }}</option>
              @endforeach
            </select>
          </div>
          <div class="field"><label for="purchase-amount">المبلغ <span id="purchase-currency-label">(EGP)</span> *</label><input id="purchase-amount" type="number" name="amount" min="0.01" step="0.01" required></div>
          <div class="field">
            <label for="purchase-method">طريقة الدفع *</label>
            <select id="purchase-method" name="payment_method" required onchange="togglePurchasePaymentFields()">
              <option value="credit">آجل</option>
              <option value="cash">نقدي</option>
            </select>
          </div>
          <div class="field" id="purchase-paid-field"><label for="purchase-paid">المدفوع الآن (للآجل)</label><input id="purchase-paid" type="number" name="paid_amount" min="0" step="0.01" value="0"></div>
          <div class="field" id="purchase-cash-field">
            <label for="purchase-cash">الصندوق / البنك *</label>
            <select id="purchase-cash" name="cash_account_id">
              <option value="">اختر حسابًا</option>
              @foreach($cashAccounts as $account)
                <option value="{{ $account->id }}" data-currency-id="{{ $account->currency_id ?? '' }}">{{ $account->acc_no }} — {{ $account->name }}</option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="purchase-region">المنطقة *</label>
            <select id="purchase-region" name="region" required>
              @foreach($regions as $region)<option value="{{ $region }}">{{ $region }}</option>@endforeach
            </select>
          </div>
          <div class="field"><label for="purchase-reference">رقم فاتورة المورد</label><input id="purchase-reference" name="reference_number" maxlength="120"></div>
          <div class="field"><label for="purchase-notes">البيان</label><textarea id="purchase-notes" name="notes" maxlength="2000" rows="3"></textarea></div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn btn-gold" type="submit">تسجيل الشراء</button>
        <button class="btn btn-dark" type="button" onclick="closePurchaseModal('purchase-create-modal')">إلغاء</button>
      </div>
    </form>
  </div>
</div>

<div class="modal-overlay" id="purchase-payment-modal" role="dialog" aria-modal="true">
  <div class="modal">
    <div class="modal-head">
      <h3 id="purchase-payment-title">تسجيل دفعة للمورد</h3>
      <button class="modal-close" type="button" onclick="closePurchaseModal('purchase-payment-modal')">×</button>
    </div>
    <form id="purchase-payment-form" method="POST">
      @csrf
      <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
      <div class="modal-body">
        <div class="grid-2">
          <div class="field"><label for="payment-amount">المبلغ <span id="payment-currency-label">(EGP)</span> *</label><input id="payment-amount" type="number" name="amount" min="0.01" step="0.01" required></div>
          <div class="field"><label for="payment-date">التاريخ *</label><input id="payment-date" type="date" name="payment_date" value="{{ now()->toDateString() }}" required></div>
          <div class="field">
            <label for="payment-cash">الصندوق / البنك *</label>
            <select id="payment-cash" name="cash_account_id" required>
              @foreach($cashAccounts as $account)
                <option value="{{ $account->id }}" data-currency-id="{{ $account->currency_id ?? '' }}">{{ $account->acc_no }} — {{ $account->name }}</option>
              @endforeach
            </select>
          </div>
          <div class="field"><label for="payment-reference">المرجع</label><input id="payment-reference" name="reference_number" maxlength="120"></div>
          <div class="field"><label for="payment-notes">البيان</label><textarea id="payment-notes" name="notes" maxlength="2000" rows="3"></textarea></div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn btn-gold" type="submit">تسجيل الدفعة</button>
        <button class="btn btn-dark" type="button" onclick="closePurchaseModal('purchase-payment-modal')">إلغاء</button>
      </div>
    </form>
  </div>
</div>
@endsystemPermission
@endsection

@section('scripts')
<script>
function openPurchaseModal() { document.getElementById('purchase-create-modal').classList.add('open'); togglePurchasePaymentFields(); }
function closePurchaseModal(id) { document.getElementById(id).classList.remove('open'); }
function togglePurchasePaymentFields() {
  const method = document.getElementById('purchase-method')?.value;
  document.getElementById('purchase-paid-field').hidden = method !== 'credit';
  document.getElementById('purchase-cash-field').hidden = false;
  document.getElementById('purchase-cash').required = method === 'cash';
}
const purchaseCurrency = document.getElementById('purchase-currency');
const purchaseCurrencyLabel = document.getElementById('purchase-currency-label');
const purchaseCash = document.getElementById('purchase-cash');
const purchaseExpense = document.getElementById('purchase-expense');
const currencyIds = @json($currencies->mapWithKeys(fn ($currency) => [$currency->code => (int) $currency->id]));
if (purchaseCurrency) {
  const syncPurchaseCurrency = () => {
    const code = purchaseCurrency.value || 'EGP';
    if (purchaseCurrencyLabel) purchaseCurrencyLabel.textContent = `(${code})`;
    const currencyId = String(currencyIds[code] || '');
    [purchaseCash, purchaseExpense].forEach((select) => {
      if (!select) return;
      Array.from(select.options).forEach((option) => {
        if (!option.value) return;
        const accountCurrencyId = option.dataset.currencyId || '';
        option.disabled = code === 'EGP'
          ? accountCurrencyId !== '' && accountCurrencyId !== currencyId
          : accountCurrencyId === '' || accountCurrencyId !== currencyId;
      });
      if (select.selectedOptions[0]?.disabled) select.value = '';
    });
  };
  purchaseCurrency.addEventListener('change', syncPurchaseCurrency);
  syncPurchaseCurrency();
}
function openPaymentModal(button) {
  const id = button.dataset.payPurchase;
  const code = button.dataset.currency || 'EGP';
  const currencyId = String(currencyIds[code] || '');
  document.getElementById('purchase-payment-form').action = @json(url('/operation-resources/suppliers/purchases')) + '/' + id + '/pay';
  document.getElementById('purchase-payment-title').textContent = 'تسجيل دفعة — ' + button.dataset.name;
  document.getElementById('payment-currency-label').textContent = `(${code})`;
  document.getElementById('payment-amount').value = button.dataset.remaining;
  document.getElementById('payment-amount').max = button.dataset.remaining;
  const paymentCash = document.getElementById('payment-cash');
  if (paymentCash) {
    Array.from(paymentCash.options).forEach((option) => {
      if (!option.value) return;
      const accountCurrencyId = option.dataset.currencyId || '';
      option.disabled = code === 'EGP'
        ? accountCurrencyId !== '' && accountCurrencyId !== currencyId
        : accountCurrencyId === '' || accountCurrencyId !== currencyId;
    });
  }
  document.getElementById('purchase-payment-modal').classList.add('open');
}
</script>
@endsection
