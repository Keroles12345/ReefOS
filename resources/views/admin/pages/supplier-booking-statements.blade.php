@extends('admin.layouts.app')
@section('title'){{ __('كشف أرصدة حجوزات الموردين') }}@endsection
@section('page_title'){{ __('كشف أرصدة حجوزات الموردين') }}@endsection
@section('content')
<div class="reef-dashboard supplier-booking-statements">
  <style>
    .supplier-booking-statements .statement-panel,.supplier-booking-statements .summary-card{margin-top:16px;padding:16px;background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
    .supplier-booking-statements .selector-form{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:end}
    .supplier-booking-statements .selector-field{display:grid;gap:7px;max-width:620px;font-weight:700}
    .supplier-booking-statements .statement-select{width:100%;min-height:44px;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink)}
    .supplier-booking-statements .statement-button{min-height:44px;border:0;border-radius:10px;background:linear-gradient(100deg,var(--reef-teal),var(--reef-cyan));color:#fff;padding:10px 16px;font-weight:700;cursor:pointer}
    .supplier-booking-statements .payment-form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:12px}
    .supplier-booking-statements .payment-field{display:grid;gap:7px;font-weight:700}
    .supplier-booking-statements .payment-field input,.supplier-booking-statements .payment-field select,.supplier-booking-statements .payment-field textarea{width:100%;min-height:44px;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink);font:inherit}
    .supplier-booking-statements .payment-field textarea{resize:vertical}
    .supplier-booking-statements .payment-actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}
    .supplier-booking-statements .payment-form-grid input:focus-visible,.supplier-booking-statements .payment-form-grid select:focus-visible,.supplier-booking-statements .payment-form-grid textarea:focus-visible,.supplier-booking-statements .statement-button:focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
    .supplier-booking-statements .reversed-marker{display:inline-block;padding:3px 8px;border-radius:999px;background:#fff0f0;color:#9a3030;font-size:12px;font-weight:700}
    .supplier-booking-statements .summary-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:12px;margin-top:16px}
    .supplier-booking-statements .metric-label{display:block;color:var(--reef-muted);font-size:13px}
    .supplier-booking-statements .metric-value{display:block;margin-top:7px;color:var(--reef-ink);font-size:21px;font-weight:750;font-variant-numeric:tabular-nums}
    .supplier-booking-statements .supplier-heading{display:flex;flex-wrap:wrap;align-items:baseline;gap:8px 14px}
    .supplier-booking-statements .supplier-heading h3{margin:0}
    .supplier-booking-statements .supplier-status{padding:3px 8px;border-radius:999px;background:#f1f5f9;color:#526579;font-size:12px;font-weight:700}
    .supplier-booking-statements .table-scroll{max-width:100%;overflow-x:auto}
    .supplier-booking-statements .statement-table{width:100%;border-collapse:collapse;color:var(--reef-ink)}
    .supplier-booking-statements .statement-table th,.supplier-booking-statements .statement-table td{padding:10px;border-bottom:1px solid var(--reef-line);text-align:start;vertical-align:top;white-space:nowrap}
    .supplier-booking-statements .statement-table th{background:#f1f5f8;color:#526579;font-size:12px}
    .supplier-booking-statements .amount{font-variant-numeric:tabular-nums}
    .supplier-booking-statements .statement-note{margin-top:12px;padding:12px 14px;border:1px solid #f1dfb6;border-radius:10px;background:#fff8e8;color:#704d13;line-height:1.6}
    .supplier-booking-statements .empty-state{padding:22px;text-align:center;color:var(--reef-muted)}
    .supplier-booking-statements .pagination-wrap{margin-top:16px;overflow-x:auto}
    .supplier-booking-statements .statement-select:focus-visible,.supplier-booking-statements .statement-button:focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
    @media(max-width:600px){.supplier-booking-statements .selector-form{grid-template-columns:1fr}.supplier-booking-statements .statement-button{width:100%}.supplier-booking-statements .statement-panel,.supplier-booking-statements .summary-card{padding:13px}}
  </style>

  <header class="reef-page-intro">
    <div>
      <p class="reef-page-eyebrow">{{ __('التقارير التشغيلية') }}</p>
      <h2>{{ __('كشف أرصدة حجوزات الموردين') }}</h2>
      <p class="reef-page-description">{{ __('اعرض تكاليف الموارد المسجلة على حجوزات المورد والرصيد الدائن الحالي من القيود المرحلة.') }}</p>
    </div>
  </header>

  <section class="statement-panel" aria-labelledby="supplier-selector-title">
    <form class="selector-form" method="GET" action="{{ route('accounting.suppliers.booking-statements') }}">
      <label class="selector-field" for="booking-statement-supplier">
        <span id="supplier-selector-title">{{ __('اختر المورد') }}</span>
        <select class="statement-select" id="booking-statement-supplier" name="supplier_id" required>
          <option value="">{{ __('اختر موردًا لعرض حجوزاته') }}</option>
          @foreach($suppliers as $supplier)
            <option value="{{ $supplier->id }}" @selected($selectedSupplier && (string) $selectedSupplier->id === (string) $supplier->id)>
              {{ $supplier->name }} — {{ $supplier->status ? __('نشط') : __('مؤرشف') }}
            </option>
          @endforeach
        </select>
      </label>
      <button class="statement-button" type="submit">{{ __('عرض التقرير') }}</button>
    </form>
    @if($suppliers->isEmpty())
      <p class="empty-state" role="status">{{ __('لا يوجد موردون ضمن هذا الحساب.') }}</p>
    @endif
  </section>

  @if($selectedSupplier)
    @if(session('status'))
      <p class="statement-note" role="status" aria-live="polite">{{ session('status') }}</p>
    @endif
    <section class="statement-panel" aria-labelledby="selected-supplier-title">
      <div class="supplier-heading">
        <h3 id="selected-supplier-title">{{ $selectedSupplier->name }}</h3>
        @unless($selectedSupplier->status)
          <span class="supplier-status">{{ __('مؤرشف') }}</span>
        @endunless
      </div>

      <section class="statement-panel" aria-labelledby="supplier-general-payments-title">
        <h3 id="supplier-general-payments-title">{{ __('دفعات المورد العامة') }}</h3>
        <p class="hint">{{ __('تُسجل الدفعة على حساب المورد إجمالًا ولا تُوزع على حجز محدد. إذا تجاوزت الدفعة المستحق، يظهر الفرق كسلفة للمورد.') }}</p>

        @unless($paymentPanelReady)
          <p class="statement-note" role="status">{{ $paymentReadinessMessage ?: __('تسجيل الدفعات غير متاح حاليًا.') }}</p>
        @else
          @php
            $availablePaymentAccounts = collect($paymentAccounts);
            $availablePaymentRegions = collect($paymentRegions);
          @endphp
          @if($availablePaymentAccounts->isEmpty())
            <p class="statement-note" role="status">{{ __('لا يوجد صندوق أو حساب نقدي نشط متاح لتسجيل دفعة المورد.') }}</p>
          @endif
          @if($availablePaymentRegions->isEmpty())
            <p class="statement-note" role="status">{{ __('لا توجد منطقة نشطة متاحة لتسجيل القيد.') }}</p>
          @endif

          @systemPermission('supplier_payments', 'create')
            @if($availablePaymentAccounts->isNotEmpty() && $availablePaymentRegions->isNotEmpty())
              <form method="POST" action="{{ route('accounting.suppliers.transactions.store', [$selectedSupplier->id, 'payment']) }}">
                @csrf
                <input type="hidden" name="request_key" value="{{ old('request_key', $paymentRequestKey) }}">
                <input type="hidden" name="return_to" value="booking_statement">
                <div class="payment-form-grid">
                  <div class="payment-field">
                    <label for="supplier-payment-currency">{{ __('العملة *') }}</label>
                    <select id="supplier-payment-currency" name="currency_code" required>
                      @foreach($currencies as $currency)
                        <option value="{{ $currency->code }}">{{ $currency->code }} — {{ $currency->name ?? $currency->code }}</option>
                      @endforeach
                    </select>
                  </div>
                  <div class="payment-field">
                    <label for="supplier-payment-amount">{{ __('المبلغ') }} <span id="supplier-payment-currency-label">(EGP)</span> *</label>
                    <input id="supplier-payment-amount" type="number" name="amount" min="0.01" step="0.01" max="9999999999999.99" value="{{ old('amount') }}" required>
                  </div>
                  <div class="payment-field">
                    <label for="supplier-payment-date">{{ __('تاريخ الدفعة *') }}</label>
                    <input id="supplier-payment-date" type="date" name="transaction_date" value="{{ old('transaction_date', now()->toDateString()) }}" required>
                  </div>
                  <div class="payment-field">
                    <label for="supplier-payment-account">{{ __('الصندوق / الحساب النقدي *') }}</label>
                    <select id="supplier-payment-account" name="counterpart_account_id" required>
                      <option value="">{{ __('اختر حسابًا نقديًا') }}</option>
                      @foreach($availablePaymentAccounts as $account)
                        <option value="{{ $account->id }}" data-currency-id="{{ $account->currency_id ?? '' }}" @selected((string) old('counterpart_account_id') === (string) $account->id)>
                          {{ $account->acc_no }} — {{ $account->name }}
                        </option>
                      @endforeach
                    </select>
                  </div>
                  <div class="payment-field">
                    <label for="supplier-payment-region">{{ __('المنطقة *') }}</label>
                    <select id="supplier-payment-region" name="region" required>
                      @foreach($availablePaymentRegions as $region)
                        <option value="{{ $region }}" @selected(old('region', $availablePaymentRegions->first()) === $region)>{{ $region }}</option>
                      @endforeach
                    </select>
                  </div>
                  <div class="payment-field">
                    <label for="supplier-payment-reference">{{ __('رقم المرجع') }}</label>
                    <input id="supplier-payment-reference" name="reference_number" maxlength="120" value="{{ old('reference_number') }}">
                  </div>
                  <div class="payment-field">
                    <label for="supplier-payment-notes">{{ __('البيان / الملاحظات') }}</label>
                    <textarea id="supplier-payment-notes" name="notes" maxlength="2000" rows="3">{{ old('notes') }}</textarea>
                  </div>
                </div>
                @if($errors->any())
                  <p class="statement-note" role="alert">{{ $errors->first() }}</p>
                @endif
                <div class="payment-actions">
                  <button class="statement-button" type="submit">{{ __('تسجيل الدفعة') }}</button>
                </div>
              </form>
            @endif
          @endsystemPermission
        @endunless

        @if($paymentPanelReady)
          <section class="statement-panel" aria-labelledby="supplier-payment-history-title">
            <h4 id="supplier-payment-history-title">{{ __('سجل الدفعات العامة') }}</h4>
            <div class="table-scroll" role="region" aria-label="{{ __('سجل دفعات المورد قابل للتمرير أفقيًا') }}" tabindex="0">
              <table class="statement-table">
                <thead>
                  <tr>
                    <th scope="col">{{ __('التاريخ') }}</th>
                    <th scope="col">{{ __('المبلغ') }}</th>
                    <th scope="col">{{ __('الحساب المقابل') }}</th>
                    <th scope="col">{{ __('رقم المرجع') }}</th>
                    <th scope="col">{{ __('مرجع القيد') }}</th>
                    <th scope="col">{{ __('سجلها') }}</th>
                    <th scope="col">{{ __('البيان') }}</th>
                    <th scope="col">{{ __('الحالة') }}</th>
                  </tr>
                </thead>
                <tbody>
                  @forelse($paymentHistory as $payment)
                    <tr>
                      <td>{{ data_get($payment, 'date') }}</td>
                      <td class="amount">{{ number_format((float) data_get($payment, 'amount'), 2) }} EGP</td>
                      <td>
                        {{ data_get($payment, 'counterpart_account_number') ?: '—' }}
                        @if(data_get($payment, 'counterpart_account_name'))
                          — {{ data_get($payment, 'counterpart_account_name') }}
                        @endif
                      </td>
                      <td>{{ data_get($payment, 'reference_number') ?: '—' }}</td>
                      <td dir="ltr">{{ data_get($payment, 'movement_no') ?: '—' }}</td>
                      <td>{{ data_get($payment, 'created_by_name') ?: '—' }}</td>
                      <td>{{ data_get($payment, 'notes') ?: '—' }}</td>
                      <td>
                        @if(data_get($payment, 'is_reversed'))
                          <span class="reversed-marker">{{ __('معكوسة') }}</span>
                        @else
                          {{ __('مرحلة') }}
                        @endif
                      </td>
                    </tr>
                  @empty
                    <tr><td colspan="8" class="empty-state">{{ __('لا توجد دفعات عامة مسجلة لهذا المورد.') }}</td></tr>
                  @endforelse
                </tbody>
              </table>
            </div>
            @if($paymentHistory->hasPages())
              @php($paymentHistory->setPageName('payment_page'))
              <nav class="pagination-wrap" aria-label="{{ __('صفحات سجل دفعات المورد') }}">
                {{ $paymentHistory->withQueryString()->links() }}
              </nav>
            @endif
          </section>
        @endif
      </section>

      @unless($operationCostsAvailable)
        <p class="statement-note" role="status">{{ __('بيانات التكلفة المحاسبية غير متاحة حتى تطبيق ترحيلات تكاليف العمليات. الحجوزات المسندة أدناه للعرض فقط ولا تمثل مبالغ مستحقة.') }}</p>
      @endunless

      @if($paymentPanelReady)
        <div class="summary-grid" aria-label="{{ __('ملخص حساب المورد') }}">
          <div class="summary-card">
            <span class="metric-label">{{ __('إجمالي المستحقات المرحلة') }}</span>
            <strong class="metric-value">{{ number_format((float) $totalPostedSupplierCredits, 2) }} EGP</strong>
          </div>
          <div class="summary-card">
            <span class="metric-label">{{ __('إجمالي المدفوع والمخصوم من الحساب') }}</span>
            <strong class="metric-value">{{ number_format((float) $totalPostedSupplierDebits, 2) }} EGP</strong>
          </div>
          <div class="summary-card">
            <span class="metric-label">{{ __('المتبقي للمورد') }}</span>
            <strong class="metric-value">
              @if((float) $currentPayable < 0)
                {{ __('سلفة للمورد') }}: {{ number_format(abs((float) $currentPayable), 2) }} EGP
              @elseif((float) $currentPayable > 0)
                {{ __('مستحق للمورد') }}: {{ number_format((float) $currentPayable, 2) }} EGP
              @else
                {{ __('لا يوجد مستحق أو سلفة') }}: 0.00 EGP
              @endif
            </strong>
          </div>
        </div>
        <p class="statement-note" role="note">{{ __('الملخص من القيود المرحلة على حساب المورد: المدين يشمل الدفعات والتخفيضات، والمتبقي هو صافي الحساب. السداد من الصندوق يخفض المستحق ولا يخفض الإيراد مباشرة.') }}</p>
      @endif

      <section class="statement-panel" aria-labelledby="supplier-assigned-bookings-title">
        <h3 id="supplier-assigned-bookings-title">{{ __('الحجوزات المسندة إلى موارد المورد') }}</h3>
        <p class="hint">{{ __('هذه قائمة تشغيلية بالإسنادات الحالية للمركب أو السيارة، ولا تنشئ قيدًا أو تكلفة على حساب المورد.') }}</p>
        <div class="table-scroll" role="region" aria-label="{{ __('جدول الحجوزات المسندة للمورد قابل للتمرير أفقيًا') }}" tabindex="0">
          <table class="statement-table">
            <thead>
              <tr>
                <th scope="col">{{ __('رقم الحجز') }}</th>
                <th scope="col">{{ __('تاريخ الرحلة') }}</th>
                <th scope="col">{{ __('الرحلة') }}</th>
                <th scope="col">{{ __('نوع المورد') }}</th>
                <th scope="col">{{ __('المورد المسند') }}</th>
              </tr>
            </thead>
            <tbody>
              @forelse($assignedBookings as $booking)
                <tr>
                  <td dir="ltr">{{ $booking->booking_id }}</td>
                  <td>{{ $booking->trip_date }}</td>
                  <td>{{ $booking->trip_name ?: '—' }}</td>
                  <td>{{ $booking->resource_type === 'boat' ? __('مركب') : __('سيارة') }}</td>
                  <td>{{ $booking->resource_name }}</td>
                </tr>
              @empty
                <tr><td colspan="5" class="empty-state">{{ __('لا توجد حجوزات مسندة حاليًا إلى موارد هذا المورد.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        @if($assignedBookings->hasPages())
          <nav class="pagination-wrap" aria-label="{{ __('صفحات حجوزات المورد') }}">
            {{ $assignedBookings->withQueryString()->links() }}
          </nav>
        @endif
      </section>

      @if($operationCostsAvailable)
        <div class="summary-grid" aria-label="{{ __('ملخص أرصدة المورد') }}">
          <div class="summary-card">
            <span class="metric-label">{{ __('عدد الحجوزات المرتبطة بتكاليف المورد') }}</span>
            <strong class="metric-value">{{ number_format($bookingCount) }}</strong>
          </div>
          <div class="summary-card">
            <span class="metric-label">{{ __('عدد بنود تكلفة الموارد') }}</span>
            <strong class="metric-value">{{ number_format($costEntryCount) }}</strong>
          </div>
          <div class="summary-card">
            <span class="metric-label">{{ __('إجمالي تكاليف المورد على الحجوزات') }}</span>
            <strong class="metric-value">{{ number_format($totalBookingCosts, 2) }} EGP</strong>
          </div>
        </div>
        @if($costEntryCount === 0)
          <p class="statement-note" role="status">{{ __('لا توجد تكاليف عمليات مرحلة لهذا المورد. الإسناد وحده لا ينشئ تكلفة؛ تُسجل التكلفة عند ترحيل العملية، ولا تُعبأ تكاليف العمليات التاريخية تلقائيًا.') }}</p>
        @endif
        <p class="statement-note" role="note">{{ __('تكلفة الحجز معروضة لكل مورد/مورد خارجي مُسند. دفعات المورد مسجلة على حسابه إجمالًا ولا توزع على حجوزات منفردة؛ لذلك يعرض الجدول التكلفة المسجلة ولا ينسب دفعة إلى حجز بعينه.') }}</p>

        <section class="statement-panel" aria-labelledby="supplier-bookings-title">
          <h3 id="supplier-bookings-title">{{ __('تفاصيل تكاليف الحجوزات المرحلة') }}</h3>
          <div class="table-scroll" role="region" aria-label="{{ __('جدول تكاليف حجوزات المورد قابل للتمرير أفقيًا') }}" tabindex="0">
            <table class="statement-table">
              <thead>
                <tr>
                  <th scope="col">{{ __('مرجع الحجز') }}</th>
                  <th scope="col">{{ __('تاريخ الرحلة') }}</th>
                  <th scope="col">{{ __('الرحلة') }}</th>
                  <th scope="col">{{ __('الركاب') }}</th>
                  <th scope="col">{{ __('المورد / المورد الخارجي') }}</th>
                  <th scope="col">{{ __('طريقة التكلفة') }}</th>
                  <th scope="col">{{ __('تكلفة الوحدة') }}</th>
                  <th scope="col">{{ __('إجمالي التكلفة') }}</th>
                  <th scope="col">{{ __('تاريخ الترحيل') }}</th>
                  <th scope="col">{{ __('مرجع القيد') }}</th>
                </tr>
              </thead>
              <tbody>
                @forelse($bookingCosts as $cost)
                  <tr>
                    <td dir="ltr">{{ $cost->booking_id }}</td>
                    <td>{{ $cost->trip_date }}</td>
                    <td>{{ $cost->trip_name ?: '—' }}</td>
                    <td>{{ number_format((int) $cost->adults + (int) $cost->children + (int) $cost->infants) }}</td>
                    <td>
                      {{ $cost->resource_name_snapshot ?: '—' }}
                      @if($cost->resource_code_snapshot)
                        <span dir="ltr">({{ $cost->resource_code_snapshot }})</span>
                      @endif
                    </td>
                    <td>{{ $cost->cost_mode === 'per_participant' ? __('لكل مشارك (:count)', ['count' => number_format((int) $cost->participant_count)]) : __('تكلفة ثابتة') }}</td>
                    <td class="amount">{{ number_format((float) $cost->unit_cost, 2) }} EGP</td>
                    <td class="amount">{{ number_format((float) $cost->total_cost, 2) }} EGP</td>
                    <td>{{ $cost->posted_date }}</td>
                    <td dir="ltr">{{ $cost->liability_reference }}</td>
                  </tr>
                @empty
                  <tr><td colspan="10" class="empty-state">{{ __('لا توجد تكاليف حجوزات مرحلة لهذا المورد.') }}</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
          @if($bookingCosts->hasPages())
            <nav class="pagination-wrap" aria-label="{{ __('صفحات تكاليف حجوزات المورد') }}">
              {{ $bookingCosts->withQueryString()->links() }}
            </nav>
          @endif
        </section>
      @endif

    </section>
  @else
    <section class="statement-panel">
      <p class="empty-state" role="status">{{ __('اختر موردًا لعرض ملخص أرصدته والحجوزات المرتبطة به.') }}</p>
    </section>
  @endif
</div>
<script>
  (() => {
    const currencySelect = document.getElementById('supplier-payment-currency');
    const currencyLabel = document.getElementById('supplier-payment-currency-label');
    const accountSelect = document.getElementById('supplier-payment-account');
    if (!currencySelect || !accountSelect) return;
    const currencyIds = @json($currencies->mapWithKeys(fn ($currency) => [$currency->code => (int) $currency->id]));
    const sync = () => {
      const code = currencySelect.value || 'EGP';
      if (currencyLabel) currencyLabel.textContent = `(${code})`;
      const currencyId = String(currencyIds[code] || '');
      Array.from(accountSelect.options).forEach((option) => {
        if (!option.value) return;
        const accountCurrencyId = option.dataset.currencyId || '';
        option.disabled = code === 'EGP'
          ? accountCurrencyId !== '' && accountCurrencyId !== currencyId
          : accountCurrencyId === '' || accountCurrencyId !== currencyId;
      });
      if (accountSelect.selectedOptions[0]?.disabled) accountSelect.value = '';
    };
    currencySelect.addEventListener('change', sync);
    sync();
  })();
</script>
@endsection
