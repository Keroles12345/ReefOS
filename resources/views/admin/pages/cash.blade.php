@extends('admin.layouts.app')
@section('title'){{ __('النقدية') }}@endsection
@section('page_title'){{ __('النقدية') }}@endsection
@section('content')

@php
  $cashTransferAccounts = $cashTransferAccounts ?? collect();
  $transferRegions = $transferRegions ?? collect();
  $canCreateCashTransfer = $canCreateCashTransfer ?? false;
  $hasTransferablePair = collect($cashTransferAccounts)
      ->groupBy('currency_code')
      ->contains(fn ($accounts) => $accounts->count() > 1);
  $currencyNames = [
      'EGP' => __('جنيه مصري'),
      'USD' => __('دولار أمريكي'),
      'EUR' => __('يورو'),
      'GBP' => __('جنيه إسترليني'),
  ];
  $egpSymbol = __('ج.م');
@endphp

<div class="reef-dashboard">
  @if(session('status'))
    <div class="alert success" role="status">{{ session('status') }}</div>
  @endif
  @if($errors->any())
    <div class="alert err" role="alert">
      <strong>{{ __('تعذر تنفيذ التحويل.') }}</strong>
      <ul>
        @foreach($errors->all() as $error)
          <li>{{ $error }}</li>
        @endforeach
      </ul>
    </div>
  @endif
  <header class="reef-page-intro">
    <div>
      <p class="reef-page-eyebrow">{{ __('الحسابات') }}</p>
      <h2>{{ __('النقدية') }}</h2>
      <p class="reef-page-description">{{ __('أرصدة حسابات الصندوق والبنك حسب العملة، مع ما يعادلها بالجنيه المصري.') }}</p>
    </div>
  </header>

  @systemPermission('journal','create')
    <section class="panel" aria-labelledby="cash-transfer-heading">
      <div class="panel-head">
        <h3 id="cash-transfer-heading">{{ __('تحويل بين حسابات النقدية والبنك') }}</h3>
      </div>
      <form id="cash-transfer-form">
        <div class="filters">
          <div class="field">
            <label for="cash-transfer-source">{{ __('من الحساب') }}</label>
            <select id="cash-transfer-source" name="source_account_id" required>
              <option value="">{{ __('اختر الحساب المصدر') }}</option>
              @foreach($cashTransferAccounts as $account)
                <option value="{{ $account['id'] }}" data-currency="{{ $account['currency_code'] }}">
                  {{ $account['acc_no'] }} — {{ $account['name'] }} ({{ number_format($account['balance'], 2) }} {{ $account['currency_code'] }})
                </option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="cash-transfer-destination">{{ __('إلى الحساب') }}</label>
            <select id="cash-transfer-destination" name="destination_account_id" required>
              <option value="">{{ __('اختر الحساب الوجهة') }}</option>
              @foreach($cashTransferAccounts as $account)
                <option value="{{ $account['id'] }}" data-currency="{{ $account['currency_code'] }}">
                  {{ $account['acc_no'] }} — {{ $account['name'] }} ({{ $account['currency_code'] }})
                </option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="cash-transfer-amount">{{ __('المبلغ') }} <span id="cash-transfer-currency"></span></label>
            <input id="cash-transfer-amount" name="amount" type="number" min="0.01" step="0.01" required inputmode="decimal">
          </div>
          <div class="field">
            <label for="cash-transfer-date">{{ __('التاريخ') }}</label>
            <input id="cash-transfer-date" name="date" type="date" value="{{ now()->toDateString() }}" required>
          </div>
          <div class="field">
            <label for="cash-transfer-region">{{ __('المنطقة') }}</label>
            <select id="cash-transfer-region" name="region" required>
              <option value="">{{ __('اختر المنطقة') }}</option>
              @foreach($transferRegions as $region)
                <option value="{{ $region }}">{{ $region }}</option>
              @endforeach
            </select>
          </div>
          <div class="field">
            <label for="cash-transfer-description">{{ __('الوصف (اختياري)') }}</label>
            <input id="cash-transfer-description" name="description" type="text" maxlength="255">
          </div>
        </div>
        <div id="cash-transfer-feedback" role="status" aria-live="polite" tabindex="-1"></div>
        <button id="cash-transfer-submit" class="btn btn-gold" type="submit">{{ __('تنفيذ التحويل') }}</button>
      </form>
    </section>
  @endsystemPermission

  @if($cashCurrencyExceptions->isNotEmpty())
    <div class="alert warn" role="alert">
      <strong>{{ __('تنبيه: توجد حركات ببيانات عملة غير متوافقة') }}</strong>
      <p>{{ __('الحركات التالية مشمولة في إجمالي الصفحة بالقيمة الأساسية بالجنيه المصري، ومستثناة من أرصدة الحسابات بعملتها الأصلية، وتتطلب المطابقة.') }}</p>
      <ul>
        @foreach($cashCurrencyExceptions as $exception)
          @php
            $exceptionAmount = (float) data_get($exception, 'egp_amount');
          @endphp
          <li>
            {{ __('الحساب: :name (رقم :number)', ['name' => data_get($exception, 'account_name'), 'number' => data_get($exception, 'account_number')]) }}
            — {{ __('عدد الحركات: :count', ['count' => data_get($exception, 'count')]) }}
            — {{ __('القيمة بالجنيه المصري: :amount :currency', ['amount' => ($exceptionAmount > 0 ? '+' : '') . number_format($exceptionAmount, 2), 'currency' => $egpSymbol]) }}
          </li>
        @endforeach
      </ul>
    </div>
  @endif

  <div class="panel">
    <div class="panel-head">
      <h3>{{ __('إجمالي الصندوق بالجنيه المصري') }}</h3>
      <strong class="num">{{ number_format($cashTotalEgp, 2) }} {{ $egpSymbol }}</strong>
    </div>
    <div class="tbl-wrap">
      <table class="tbl">
        <thead>
          <tr>
            <th>{{ __('العملة') }}</th>
            <th>{{ __('حسابات الصندوق') }}</th>
            <th class="num">{{ __('الرصيد بالعملة') }}</th>
            <th class="num">{{ __('سعر الصرف بالجنيه') }}</th>
            <th class="num">{{ __('القيمة بالجنيه المصري') }}</th>
          </tr>
        </thead>
        <tbody>
          @forelse($cashBalances as $balance)
            <tr>
              <td>{{ $currencyNames[$balance['currency_code']] ?? $balance['currency_name'] }} ({{ $balance['currency_code'] }})</td>
              <td>
                @foreach($balance['accounts'] as $account)
                  <div>{{ $account->name }} <span class="hint">({{ $account->acc_no }})</span></div>
                @endforeach
              </td>
              <td class="num">{{ number_format($balance['amount'], 2) }} {{ $balance['currency_code'] === 'EGP' ? $egpSymbol : $balance['currency_symbol'] }}</td>
              <td class="num">{{ number_format($balance['exchange_rate'], 6) }}</td>
              <td class="num">{{ number_format($balance['egp_amount'], 2) }} {{ $egpSymbol }}</td>
            </tr>
          @empty
            <tr>
              <td colspan="5" class="empty-state">
                <div class="big">💵</div>
                {{ __('لا توجد حسابات نشطة معتمدة كصندوق أو بنك.') }}
              </td>
            </tr>
          @endforelse
        </tbody>
        @if($cashBalances->isNotEmpty())
          <tfoot>
            <tr>
              <th colspan="4">{{ __('إجمالي الصندوق بالجنيه المصري') }}</th>
              <th class="num">{{ number_format($cashTotalEgp, 2) }} {{ $egpSymbol }}</th>
            </tr>
          </tfoot>
        @endif
      </table>
    </div>
  </div>

</div>

@systemPermission('journal','create')
<script>
(() => {
  const form = document.getElementById('cash-transfer-form');
  if (!form) return;

  const source = document.getElementById('cash-transfer-source');
  const destination = document.getElementById('cash-transfer-destination');
  const currency = document.getElementById('cash-transfer-currency');
  const feedback = document.getElementById('cash-transfer-feedback');
  const submit = document.getElementById('cash-transfer-submit');
  const allDestinationOptions = Array.from(destination.options).slice(1).map(option => option.cloneNode(true));
  let lastPayload = null;
  let idempotencyKey = null;

  const uuid = () => {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  };

  const clearFeedback = () => {
    feedback.textContent = '';
    feedback.removeAttribute('class');
  };

  const showFeedback = (message, isError) => {
    feedback.textContent = message;
    feedback.setAttribute('role', isError ? 'alert' : 'status');
    feedback.className = isError ? 'alert warn' : 'alert';
  };

  const syncAccounts = () => {
    const selected = source.options[source.selectedIndex];
    const selectedCurrency = selected ? selected.dataset.currency : '';
    currency.textContent = selectedCurrency ? `(${selectedCurrency})` : '';
    const previousDestination = destination.value;
    destination.replaceChildren(new Option(@json(__('اختر الحساب الوجهة')), ''));
    allDestinationOptions.forEach(option => {
      if (selectedCurrency && option.value !== source.value && option.dataset.currency === selectedCurrency) {
        destination.add(option.cloneNode(true));
      }
    });
    if (Array.from(destination.options).some(option => option.value === previousDestination)) {
      destination.value = previousDestination;
    }
    destination.disabled = !selectedCurrency;
    if (!selectedCurrency) destination.value = '';
  };

  source.addEventListener('change', () => {
    syncAccounts();
    clearFeedback();
  });
  destination.addEventListener('change', clearFeedback);
  form.addEventListener('input', clearFeedback);
  form.addEventListener('change', clearFeedback);
  syncAccounts();

  form.addEventListener('submit', async event => {
    event.preventDefault();
    clearFeedback();

    if (source.value === destination.value) {
      showFeedback(@json(__('يجب اختيار حسابين مختلفين.')), true);
      return;
    }
    const sourceCurrency = source.options[source.selectedIndex].dataset.currency;
    const destinationCurrency = destination.options[destination.selectedIndex].dataset.currency;
    if (!sourceCurrency || sourceCurrency !== destinationCurrency) {
      showFeedback(@json(__('يجب أن تكون عملة الحسابين متطابقة.')), true);
      return;
    }

    const payload = {
      source_account_id: source.value,
      destination_account_id: destination.value,
      amount: document.getElementById('cash-transfer-amount').value,
      date: document.getElementById('cash-transfer-date').value,
      region: document.getElementById('cash-transfer-region').value,
      description: document.getElementById('cash-transfer-description').value.trim()
    };
    const payloadFingerprint = JSON.stringify(payload);
    if (payloadFingerprint !== lastPayload || !idempotencyKey) {
      lastPayload = payloadFingerprint;
      idempotencyKey = uuid();
    }
    payload.idempotency_key = idempotencyKey;

    submit.disabled = true;
    submit.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(@json(route('accounting.cash-transfers.store')), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
        },
        body: JSON.stringify(payload)
      });

      if (response.ok) {
        showFeedback(@json(__('تم تنفيذ التحويل بنجاح. جارٍ تحديث الأرصدة...')), false);
        window.location.reload();
        return;
      }

      const result = await response.json().catch(() => ({}));
      if (response.status === 403) {
        showFeedback(result.message || @json(__('ليس لديك صلاحية تنفيذ هذا التحويل.')), true);
      } else if (response.status === 422) {
        const messages = [];
        if (result.message) messages.push(result.message);
        if (result.errors && typeof result.errors === 'object') {
          Object.values(result.errors).forEach(errors => {
            (Array.isArray(errors) ? errors : [errors]).forEach(message => {
              if (message) messages.push(String(message));
            });
          });
        }
        showFeedback(messages.join(' ') || @json(__('تعذر التحقق من بيانات التحويل. راجع الحقول وحاول مجددًا.')), true);
      } else {
        showFeedback(result.message || @json(__('تعذر تنفيذ التحويل. حاول مجددًا.')), true);
      }
    } catch (error) {
      showFeedback(@json(__('تعذر الاتصال بالخادم. يمكنك إعادة المحاولة بأمان.')), true);
    } finally {
      submit.disabled = false;
      submit.removeAttribute('aria-busy');
    }
  });
})();
</script>
@endsystemPermission
@endsection
