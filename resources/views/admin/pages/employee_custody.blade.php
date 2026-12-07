@extends('admin.layouts.app')
@section('title')عهد الموظفين@endsection
@section('page_title')عهد الموظفين@endsection
@section('content')
<div class="reef-dashboard">
<style>
  .reef-dashboard .custody-select,.reef-dashboard .custody-input{width:100%;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink)}
  .reef-dashboard .custody-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,175px),1fr));gap:14px;margin:18px 0}
  .reef-dashboard .custody-card,.reef-dashboard .custody-panel{background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;padding:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
  .reef-dashboard .custody-label{color:var(--reef-muted);font-size:13px;margin-bottom:8px}
  .reef-dashboard .custody-value{font-size:22px;font-weight:700;color:var(--reef-ink);font-variant-numeric:tabular-nums}
  .reef-dashboard .custody-panel{margin-top:18px}
  .reef-dashboard .custody-panel h3{margin:0 0 14px}
  .reef-dashboard .custody-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));gap:12px;align-items:end}
  .reef-dashboard .custody-form label{display:grid;gap:6px;font-size:13px;font-weight:600}
  .reef-dashboard .custody-submit{border:0;border-radius:10px;background:linear-gradient(100deg,var(--reef-teal),var(--reef-cyan));color:#fff;padding:11px 16px;font-weight:700;cursor:pointer}
  .reef-dashboard .custody-table{width:100%;border-collapse:collapse;color:var(--reef-ink)}
  .reef-dashboard .custody-table th,.reef-dashboard .custody-table td{padding:10px;border-bottom:1px solid var(--reef-line);text-align:start;white-space:nowrap}
  .reef-dashboard .custody-table th{background:#f1f5f8;color:#526579;font-size:12px}
  .reef-dashboard .custody-scroll{max-width:100%;overflow-x:auto;border-radius:0 0 15px 15px}
  .reef-dashboard .custody-alert{padding:12px 14px;border-radius:10px;margin:12px 0}
  .reef-dashboard .custody-error{background:#fef2f2;color:#a61b1b}
  .reef-dashboard .custody-success{background:#f0fdf4;color:#176b3a}
  .reef-dashboard :is(.custody-select,.custody-input):focus-visible,.reef-dashboard .custody-submit:focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
</style>

<header class="reef-page-intro">
  <div>
    <p class="reef-page-eyebrow">المتابعة المالية</p>
    <h2>عهد الموظفين</h2>
    <p class="reef-page-description">تابع مبيعات كل موظف والمبالغ المحصلة في عهدته، وسجّل ما يستلمه المحاسب في الصندوق.</p>
  </div>
</header>
@if(session('status'))<div class="custody-alert custody-success">{{ session('status') }}</div>@endif
@if($errors->any())<div class="custody-alert custody-error"><ul style="margin:0;padding-right:20px">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

<div class="custody-panel">
  <form method="GET" action="{{ route('employee-custody.index') }}">
    <label style="display:grid;gap:8px;max-width:520px;font-weight:700">اختار الموظف
      <select class="custody-select" name="employee_id" onchange="this.form.submit()">
        <option value="">اختار موظف لعرض التفاصيل</option>
        @foreach($employees as $item)
          <option value="{{ $item->id }}" @selected((string) $selectedEmployeeId === (string) $item->id)>{{ $item->name }}{{ $item->position ? ' — '.$item->position : '' }}</option>
        @endforeach
      </select>
    </label>
  </form>
</div>

@if($employee)
  <div class="custody-panel">
    <h3>{{ $employee->name }}</h3>
    <p class="hint" style="margin:0">
      {{ $employeeProfile->position ?? 'المسمى الوظيفي غير محدد' }}
      · {{ $employeeProfile->department_name ?? 'القسم غير محدد' }}
      · {{ $employeeProfile->phone ?? 'لا يوجد هاتف مسجل' }}
      · {{ $employee->email ?: $employee->username }}
    </p>
  </div>
  <div class="custody-grid">
    @foreach($currencyBalances as $balance)
      <div class="custody-card">
        <div class="custody-label">{{ $balance['currency']->name }} ({{ $balance['currency']->code }})</div>
        <div class="custody-value">الرصيد المتاح: {{ number_format($balance['balance'], 2) }} {{ $balance['currency']->symbol }}</div>
        <div class="hint">المبيعات: {{ number_format($balance['sales_total'], 2) }} · المحصل: {{ number_format($balance['collected'], 2) }} · المورّد: {{ number_format($balance['deposited'], 2) }}</div>
      </div>
    @endforeach
  </div>

  <div class="custody-panel">
    <h3>تسجيل استلام عهدة من {{ $employee->name }}</h3>
    <form class="custody-form" method="POST" action="{{ route('employee-custody.deposit') }}">
      @csrf
      <input type="hidden" name="employee_id" value="{{ $employee->id }}">
      <label>العملة
        <select class="custody-select" id="custody-currency" name="currency_id" required>
          <option value="">اختر العملة</option>
          @foreach($currencies as $currency)
            <option value="{{ $currency->id }}" data-balance="{{ $currencyBalances[$currency->id]['balance'] ?? 0 }}" data-code="{{ $currency->code }}" data-symbol="{{ $currency->symbol }}" @selected((string) old('currency_id') === (string) $currency->id)>
              {{ $currency->name }} ({{ $currency->code }}) — المتاح {{ number_format($currencyBalances[$currency->id]['balance'] ?? 0, 2) }} {{ $currency->symbol }}
            </option>
          @endforeach
        </select>
      </label>
      <label>حساب الصندوق أو البنك
        <select class="custody-select" id="custody-cash-account" name="cash_account_id" required>
          <option value="">اختر حسابًا مطابقًا للعملة</option>
          @foreach($cashAccounts as $account)
            <option value="{{ $account->id }}" data-currency-id="{{ $account->denomination_currency_id }}" @selected((string) old('cash_account_id') === (string) $account->id)>
              {{ $account->acc_no }} — {{ $account->name }}
            </option>
          @endforeach
        </select>
      </label>
      <label>المبلغ <span id="custody-amount-currency"></span>
        <input class="custody-input" id="custody-amount" type="number" name="amount" min="0.01" max="0" step="0.01" value="{{ old('amount') }}" required>
      </label>
      <label>تاريخ الاستلام
        <input class="custody-input" type="date" name="deposit_date" value="{{ old('deposit_date', today()->toDateString()) }}" required>
      </label>
      <label>المنطقة
        <select class="custody-select" name="region" required>
          <option value="">اختار المنطقة</option>
          @foreach($regions as $region)<option value="{{ $region }}" @selected(old('region') === $region)>{{ $region }}</option>@endforeach
        </select>
      </label>
      <label>ملاحظات
        <input class="custody-input" type="text" name="notes" maxlength="1000" value="{{ old('notes') }}">
      </label>
      <button class="custody-submit" id="custody-submit" type="submit" @disabled($currencies->isEmpty() || $cashAccounts->isEmpty() || $regions->isEmpty())>تسجيل التوريد للصندوق</button>
    </form>
    @if($regions->isEmpty())<p class="hint">لا توجد منطقة مفعّلة. فعّل منطقة من صفحة إدارة المناطق قبل تسجيل التوريد.</p>@endif
    @if($cashAccounts->isEmpty())<p class="hint">لا توجد حسابات صندوق أو بنك نشطة ومخصصة بعملة. راجع دليل الحسابات وإعداد العملات قبل تسجيل التوريد.</p>@endif
  </div>

  <div class="custody-panel">
    <h3>مبيعات الموظف</h3>
    <div class="custody-scroll"><table class="custody-table">
      <thead><tr><th>رقم الحجز</th><th>العميل</th><th>الرحلة</th><th>تاريخ العملية</th><th>العملة</th><th>إجمالي البيع</th><th>المبلغ المحصل</th><th>حالة السداد</th><th>الترحيل</th></tr></thead>
      <tbody>
        @forelse($sales as $sale)
          <tr>
            <td>{{ $sale->booking_id }}</td><td>{{ $sale->customer_name ?? '—' }}</td><td>{{ $sale->trip_name ?? '—' }}</td><td>{{ $sale->trip_date }}</td>
            <td>{{ $sale->currency_code ?? 'EGP' }}</td>
            <td>{{ number_format($sale->totalamount, 2) }} {{ $sale->currency_symbol ?? 'ج.م' }}</td>
            <td>{{ number_format($sale->collected_amount, 2) }} {{ $sale->currency_symbol ?? 'ج.م' }}</td>
            <td>{{ $sale->status_payment }}</td><td>{{ $sale->accounting_entry_id ? 'مرحل' : 'بانتظار الترحيل' }}</td>
          </tr>
        @empty
          <tr><td colspan="9" class="hint">لا توجد عمليات مكتملة لهذا الموظف.</td></tr>
        @endforelse
      </tbody>
    </table></div>
  </div>

  <div class="custody-panel">
    <h3>سجل التوريد للصندوق</h3>
    <div class="custody-scroll"><table class="custody-table">
      <thead><tr><th>التاريخ</th><th>المبلغ</th><th>العملة</th><th>المنطقة</th><th>استلمه</th><th>ملاحظات</th></tr></thead>
      <tbody>
        @forelse($deposits as $deposit)
          <tr><td>{{ $deposit->deposit_date }}</td><td>{{ number_format((float) $deposit->amount, 2) }}</td><td>{{ $deposit->currency_code ?? 'EGP' }}</td><td>{{ $deposit->region }}</td><td>{{ $deposit->receiver_name ?? '—' }}</td><td>{{ $deposit->notes ?: '—' }}</td></tr>
        @empty
          <tr><td colspan="6" class="hint">لم يتم تسجيل توريدات لهذا الموظف.</td></tr>
        @endforelse
      </tbody>
    </table></div>
  </div>
  <script>
    (() => {
      const currency = document.getElementById('custody-currency');
      const cashAccount = document.getElementById('custody-cash-account');
      const amount = document.getElementById('custody-amount');
      const amountCurrency = document.getElementById('custody-amount-currency');
      const submit = document.getElementById('custody-submit');
      if (!currency || !cashAccount || !amount || !amountCurrency || !submit) return;

      const updateCustodyForm = () => {
        const selected = currency.options[currency.selectedIndex];
        const selectedCurrencyId = selected?.value || '';
        const balance = Number(selected?.dataset.balance || 0);
        amount.max = balance.toFixed(2);
        amountCurrency.textContent = selected?.dataset.code ? `(${selected.dataset.code} ${selected.dataset.symbol || ''})` : '';
        Array.from(cashAccount.options).forEach((option, index) => {
          if (index === 0) return;
          option.hidden = option.dataset.currencyId !== selectedCurrencyId;
          option.disabled = option.hidden;
        });
        if (cashAccount.selectedOptions.length && cashAccount.selectedOptions[0].disabled) cashAccount.value = '';
        submit.disabled = balance <= 0 || !selectedCurrencyId || cashAccount.value === '' || {{ $regions->isEmpty() || $currencies->isEmpty() || $cashAccounts->isEmpty() ? 'true' : 'false' }};
      };

      currency.addEventListener('change', updateCustodyForm);
      cashAccount.addEventListener('change', updateCustodyForm);
      updateCustodyForm();
    })();
  </script>
@endif
</div>
@endsection
