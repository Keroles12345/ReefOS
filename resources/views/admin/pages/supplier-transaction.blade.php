@extends('admin.layouts.app')
@section('title')حركة مورد@endsection
@section('page_title')حركة مورد@endsection
@section('content')
@php
  $titles = [
    'liability' => 'إثبات مبلغ مستحق',
    'payment' => 'تسجيل دفعة للمورد',
    'opening' => 'تسجيل الرصيد الافتتاحي',
    'adjustment' => 'تسوية حساب المورد',
  ];
@endphp
<div class="reef-dashboard">
  <div class="panel">
    <div class="panel-head">
      <div>
        <h3>{{ $titles[$type] }} — {{ $supplier->name }}</h3>
        <p>الرصيد المستحق الحالي: {{ number_format($currentPayable, 2) }} EGP</p>
      </div>
      <a class="btn btn-dark" href="{{ route('accounting.suppliers.statement', $supplier) }}">كشف الحساب</a>
    </div>
    @if($errors->any())<div class="alert err">{{ $errors->first() }}</div>@endif
    @if($accounts->isEmpty() || $regions->isEmpty())
      <div class="alert err">
        @if($accounts->isEmpty())
          لا يوجد حساب مقابل صالح لهذه الحركة. أنشئ أو فعّل الحساب المناسب في دليل الحسابات أولًا.
        @else
          لا توجد منطقة نشطة في الشركة. أنشئ منطقة قبل تسجيل القيد.
        @endif
      </div>
    @else
      <form method="POST" action="{{ route('accounting.suppliers.transactions.store', [$supplier, $type]) }}">
        @csrf
        <input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
        <div class="grid-2">
          <div class="field">
            <label for="supplier-currency">العملة *</label>
            <select id="supplier-currency" name="currency_code" required>
              @foreach($currencies as $currency)
                <option value="{{ $currency->code }}" @selected(old('currency_code', 'EGP') === $currency->code)>
                  {{ $currency->code }} — {{ $currency->name ?? $currency->code }}
                </option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="supplier-amount">المبلغ <span id="supplier-currency-label">(EGP)</span> *</label>
            <input id="supplier-amount" type="number" name="amount" min="0.01" step="0.01" max="9999999999999.99" value="{{ old('amount') }}" required>
          </div>
          <div class="field">
            <label for="supplier-date">تاريخ القيد *</label>
            <input id="supplier-date" type="date" name="transaction_date" value="{{ old('transaction_date', now()->toDateString()) }}" required>
          </div>
          <script>
            (() => {
              const currencySelect = document.getElementById('supplier-currency');
              const currencyLabel = document.getElementById('supplier-currency-label');
              const counterpart = document.getElementById('counterpart-account');
              if (!currencySelect) return;
              const currencyIds = @json($currencies->mapWithKeys(fn ($currency) => [$currency->code => (int) $currency->id]));
              const syncCurrency = () => {
                const code = currencySelect.value || 'EGP';
                if (currencyLabel) currencyLabel.textContent = `(${code})`;
                if (!counterpart) return;
                const selectedCurrencyId = String(currencyIds[code] || '');
                Array.from(counterpart.options).forEach((option) => {
                  if (!option.value) return;
                  const accountCurrencyId = option.dataset.currencyId || '';
                  option.disabled = code === 'EGP'
                    ? accountCurrencyId !== '' && accountCurrencyId !== selectedCurrencyId
                    : accountCurrencyId === '' || accountCurrencyId !== selectedCurrencyId;
                });
                if (counterpart.selectedOptions[0]?.disabled) counterpart.value = '';
              };
              currencySelect.addEventListener('change', syncCurrency);
              syncCurrency();
            })();
          </script>
          @if($type === 'adjustment')
            <div class="field">
              <label for="supplier-direction">اتجاه التسوية *</label>
              <select id="supplier-direction" name="direction" required>
                <option value="increase" @selected(old('direction') === 'increase')>زيادة المبلغ المستحق</option>
                <option value="decrease" @selected(old('direction') === 'decrease')>تخفيض المبلغ المستحق</option>
              </select>
            </div>
          @endif
          <div class="field">
            <label for="counterpart-account">الحساب المقابل *</label>
            <select id="counterpart-account" name="counterpart_account_id" required>
              <option value="">اختر حسابًا</option>
              @foreach($accounts as $account)
                <option value="{{ $account->id }}" data-account-type="{{ $account->type }}" data-currency-id="{{ $account->currency_id ?? '' }}" @selected((string) old('counterpart_account_id') === (string) $account->id)>
                  {{ $account->acc_no }} — {{ $account->name }} ({{ $account->type }})
                </option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="supplier-region">المنطقة *</label>
            <select id="supplier-region" name="region" required>
              @forelse($regions as $region)
                <option value="{{ $region }}" @selected(old('region', $regions->first()) === $region)>{{ $region }}</option>
              @empty
                <option value="موردون">موردون</option>
              @endforelse
            </select>
          </div>
          <div class="field">
            <label for="supplier-reference">رقم المرجع</label>
            <input id="supplier-reference" name="reference_number" maxlength="120" value="{{ old('reference_number') }}">
          </div>
          <div class="field">
            <label for="supplier-notes">البيان / المبرر</label>
            <textarea id="supplier-notes" name="notes" maxlength="2000" rows="3">{{ old('notes') }}</textarea>
          </div>
        </div>
        <p class="hint">تُسجل الحركة بالجنيه المصري فقط، وتُرحّل ذريًا كقيد مزدوج. لا يمكن تعديل القيد بعد ترحيله؛ استخدم العكس عند الحاجة.</p>
        <div class="j-actions">
          <button class="btn btn-gold" type="submit">ترحيل الحركة</button>
          <a class="btn btn-dark" href="{{ route('accounting.suppliers.statement', $supplier) }}">إلغاء</a>
        </div>
      </form>
    @endif
  </div>
</div>
@if($type === 'adjustment')
<script>
  (() => {
    const direction = document.getElementById('supplier-direction');
    const counterpart = document.getElementById('counterpart-account');
    if (!direction || !counterpart) return;
    const syncCounterpartOptions = () => {
      Array.from(counterpart.options).forEach((option) => {
        const incompatible = direction.value !== 'decrease' && option.dataset.accountType === 'إيرادات';
        option.disabled = incompatible;
        option.hidden = incompatible;
      });
      if (counterpart.selectedOptions[0]?.disabled) counterpart.value = '';
    };
    direction.addEventListener('change', syncCounterpartOptions);
    syncCounterpartOptions();
  })();
</script>
@endif
@endsection
