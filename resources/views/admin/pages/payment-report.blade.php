@extends('admin.layouts.app')
@section('title'){{ __('تقرير التحصيلات') }}@endsection
@section('page_title'){{ __('تقرير التحصيلات') }}@endsection

@section('content')
@php
    $filters = $filters ?? [];
    $paymentMethods = $paymentMethods ?? [];
    $accounts = $accounts ?? [];
    $rows = collect($rows ?? []);
    $summary = $summary ?? [];
    $fromDate = data_get($filters, 'from', now()->startOfMonth()->format('Y-m-d'));
    $toDate = data_get($filters, 'to', now()->format('Y-m-d'));
    $selectedMethod = (string) data_get($filters, 'method', '');
    $selectedAccount = (string) data_get($filters, 'account_id', data_get($filters, 'account', ''));
    $reconciledRows = $rows->filter(fn ($row) => (bool) data_get($row, 'reconciled', false));
    $unreconciledRows = $rows->reject(fn ($row) => (bool) data_get($row, 'reconciled', false));
    $unreconciledCount = (int) data_get($summary, 'unreconciled_count', $unreconciledRows->count());
    $methodValue = fn ($method) => (string) data_get($method, 'value', data_get($method, 'code', ''));
    $methodLabel = fn ($method) => (string) data_get($method, 'label', data_get($method, 'name', $methodValue($method)));
    $accountLabel = fn ($account) => (string) data_get($account, 'label', trim((string) data_get($account, 'acc_no', '') . ' — ' . (string) data_get($account, 'name', '')));
    $formatNumber = fn ($amount) => number_format((float) $amount, 2);
    $formatUnreconciledEgp = fn ($amount) => $amount === null ? '—' : $formatNumber($amount) . ' EGP';
@endphp

<div class="reef-dashboard payment-report">
  <header class="payment-report-intro">
    <div>
      <p class="payment-report-eyebrow">{{ __('التقارير المالية') }}</p>
      <h2>{{ __('تقرير التحصيلات') }}</h2>
      <p class="payment-report-description">{{ __('راجع التحصيلات الناجحة والمبالغ المستردة حسب طريقة الدفع والحساب وعملة التحصيل.') }}</p>
      <p class="payment-report-note">{{ __('تُرحّل تحصيلات Visa مباشرةً إلى حساب البنك المرتبط بها؛ ولا تشمل هذه الشاشة تسويات البنك أو رسوم معالج الدفع.') }}</p>
    </div>
  </header>

  @if($errors->any())
    <div class="alert err payment-report-errors" role="alert" aria-labelledby="payment-report-errors-title">
      <h3 id="payment-report-errors-title">{{ __('تعذر تطبيق عوامل التصفية') }}</h3>
      <ul>
        @foreach($errors->all() as $error)
          <li>{{ $error }}</li>
        @endforeach
      </ul>
    </div>
  @endif

  <section class="panel payment-report-filter" aria-labelledby="payment-report-filter-title">
    <div class="panel-head">
      <h3 id="payment-report-filter-title">{{ __('تصفية التقرير') }}</h3>
    </div>
    <form method="GET" action="{{ route('accounting.payment-report') }}" class="payment-report-filter-form">
      <div class="payment-report-field">
        <label for="payment-report-from">{{ __('من تاريخ') }}</label>
        <input id="payment-report-from" name="from" type="date" value="{{ $fromDate }}" autocomplete="off">
      </div>
      <div class="payment-report-field">
        <label for="payment-report-to">{{ __('إلى تاريخ') }}</label>
        <input id="payment-report-to" name="to" type="date" value="{{ $toDate }}" autocomplete="off">
      </div>
      <div class="payment-report-field">
        <label for="payment-report-method">{{ __('طريقة الدفع') }}</label>
        <select id="payment-report-method" name="method">
          <option value="">{{ __('كل طرق الدفع') }}</option>
          @foreach($paymentMethods as $method)
            @php($methodOptionValue = $methodValue($method))
            <option value="{{ $methodOptionValue }}" @selected($selectedMethod === $methodOptionValue)>{{ $methodLabel($method) }}</option>
          @endforeach
        </select>
      </div>
      <div class="payment-report-field">
        <label for="payment-report-account">{{ __('الحساب') }}</label>
        <select id="payment-report-account" name="account_id">
          <option value="">{{ __('كل الحسابات') }}</option>
          @foreach($accounts as $account)
            @php($accountId = (string) data_get($account, 'id', ''))
            <option value="{{ $accountId }}" @selected($selectedAccount === $accountId)>{{ $accountLabel($account) }}</option>
          @endforeach
        </select>
      </div>
      <div class="payment-report-filter-actions">
        <button class="btn btn-teal" type="submit">{{ __('تطبيق التصفية') }}</button>
        <a class="btn btn-gold payment-report-clear" href="{{ route('accounting.payment-report') }}">{{ __('مسح التصفية') }}</a>
      </div>
    </form>
  </section>

  <section class="payment-report-summary" aria-labelledby="payment-report-summary-title">
    <h3 id="payment-report-summary-title" class="payment-report-section-title">{{ __('ملخص المبالغ المُطابقة — بالجنيه المصري') }}</h3>
    <article class="payment-report-summary-card">
      <span class="payment-report-card-icon" aria-hidden="true">💰</span>
      <div><p>{{ __('إجمالي التحصيلات') }}</p><strong dir="ltr">{{ $formatNumber(data_get($summary, 'gross_egp', 0)) }} <small>EGP</small></strong></div>
    </article>
    <article class="payment-report-summary-card payment-report-refund-card">
      <span class="payment-report-card-icon" aria-hidden="true">↩️</span>
      <div><p>{{ __('المبالغ المستردة بنجاح') }}</p><strong dir="ltr">{{ $formatNumber(data_get($summary, 'refund_egp', 0)) }} <small>EGP</small></strong></div>
    </article>
    <article class="payment-report-summary-card payment-report-net-card">
      <span class="payment-report-card-icon" aria-hidden="true">🧾</span>
      <div><p>{{ __('صافي التحصيلات') }}</p><strong dir="ltr">{{ $formatNumber(data_get($summary, 'net_egp', 0)) }} <small>EGP</small></strong></div>
    </article>
  </section>
  <p class="payment-report-summary-note">{{ __('تقتصر هذه المجاميع على السجلات ذات لقطات محاسبية مطابقة. لا تتضمن السجلات القديمة غير المطابقة.') }}</p>

  <section class="panel payment-report-table-panel" aria-labelledby="payment-report-rows-title">
    <div class="panel-head">
      <div>
        <h3 id="payment-report-rows-title">{{ __('التحصيلات حسب طريقة الدفع والحساب والعملة') }}</h3>
        <p>{{ __('تُعرض المبالغ لكل عملة على حدة، ولا تُجمع العملات المختلفة.') }}</p>
      </div>
    </div>
    @if($reconciledRows->isEmpty())
      <p class="payment-report-empty" role="status">{{ __('لا توجد تحصيلات مطابقة ضمن الفترة وعوامل التصفية المحددة.') }}</p>
    @else
      <div class="payment-report-table-wrap" role="region" aria-label="{{ __('جدول التحصيلات المطابقة قابل للتمرير أفقيًا') }}" tabindex="0">
        <table class="tbl payment-report-table">
          <thead>
            <tr>
              <th scope="col">{{ __('طريقة الدفع') }}</th>
              <th scope="col">{{ __('الحساب') }}</th>
              <th scope="col">{{ __('العملة') }}</th>
              <th scope="col" class="payment-report-number">{{ __('إجمالي التحصيل') }}</th>
              <th scope="col" class="payment-report-number">{{ __('المسترد بنجاح') }}</th>
              <th scope="col" class="payment-report-number">{{ __('الصافي') }}</th>
              <th scope="col" class="payment-report-number">{{ __('الإجمالي بالجنيه المصري') }}</th>
              <th scope="col" class="payment-report-number">{{ __('المسترد بالجنيه المصري') }}</th>
              <th scope="col" class="payment-report-number">{{ __('الصافي بالجنيه المصري') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach($reconciledRows as $row)
              @php
                $rowCurrencyCode = (string) data_get($row, 'currency_code', '');
                $rowCurrencySymbol = (string) data_get($row, 'currency_symbol', '');
                $currencyLabel = trim($rowCurrencySymbol . ' ' . $rowCurrencyCode);
              @endphp
              <tr>
                <td>{{ data_get($row, 'payment_method_label', data_get($row, 'payment_method', '—')) }}</td>
                <td>{{ data_get($row, 'account_label', '—') }}</td>
                <td dir="ltr">{{ $currencyLabel !== '' ? $currencyLabel : '—' }}</td>
                <td class="payment-report-number" dir="ltr">{{ $formatNumber(data_get($row, 'gross_amount', 0)) }}</td>
                <td class="payment-report-number" dir="ltr">{{ $formatNumber(data_get($row, 'refund_amount', 0)) }}</td>
                <td class="payment-report-number" dir="ltr">{{ $formatNumber(data_get($row, 'net_amount', 0)) }}</td>
                <td class="payment-report-number payment-report-egp" dir="ltr">{{ $formatNumber(data_get($row, 'gross_egp', 0)) }} EGP</td>
                <td class="payment-report-number payment-report-egp" dir="ltr">{{ $formatNumber(data_get($row, 'refund_egp', 0)) }} EGP</td>
                <td class="payment-report-number payment-report-egp" dir="ltr">{{ $formatNumber(data_get($row, 'net_egp', 0)) }} EGP</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <div class="payment-report-cards">
        @foreach($reconciledRows as $row)
          @php
            $rowCurrencyCode = (string) data_get($row, 'currency_code', '');
            $rowCurrencySymbol = (string) data_get($row, 'currency_symbol', '');
            $currencyLabel = trim($rowCurrencySymbol . ' ' . $rowCurrencyCode);
          @endphp
          <article class="payment-report-row-card">
            <h4>{{ data_get($row, 'payment_method_label', data_get($row, 'payment_method', '—')) }}</h4>
            <p class="payment-report-card-account">{{ data_get($row, 'account_label', '—') }} <span dir="ltr">{{ $currencyLabel !== '' ? $currencyLabel : '—' }}</span></p>
            <dl>
              <div><dt>{{ __('إجمالي التحصيل') }}</dt><dd dir="ltr">{{ $formatNumber(data_get($row, 'gross_amount', 0)) }}</dd></div>
              <div><dt>{{ __('المسترد بنجاح') }}</dt><dd dir="ltr">{{ $formatNumber(data_get($row, 'refund_amount', 0)) }}</dd></div>
              <div><dt>{{ __('الصافي') }}</dt><dd dir="ltr">{{ $formatNumber(data_get($row, 'net_amount', 0)) }}</dd></div>
              <div><dt>{{ __('الإجمالي بالجنيه المصري') }}</dt><dd dir="ltr">{{ $formatNumber(data_get($row, 'gross_egp', 0)) }} EGP</dd></div>
              <div><dt>{{ __('المسترد بالجنيه المصري') }}</dt><dd dir="ltr">{{ $formatNumber(data_get($row, 'refund_egp', 0)) }} EGP</dd></div>
              <div><dt>{{ __('الصافي بالجنيه المصري') }}</dt><dd dir="ltr">{{ $formatNumber(data_get($row, 'net_egp', 0)) }} EGP</dd></div>
            </dl>
          </article>
        @endforeach
      </div>
    @endif
  </section>

  <section class="panel payment-report-legacy-panel" aria-labelledby="payment-report-legacy-title">
    <div class="panel-head">
      <div>
        <h3 id="payment-report-legacy-title">{{ __('سجلات قديمة غير مطابقة') }}</h3>
        <p>{{ __('هذه السجلات منفصلة عن المجاميع أعلاه؛ لا توجد لها لقطات حساب أو عملة/مبلغ أساسي موثوقة.') }}</p>
      </div>
      <span class="payment-report-count">{{ number_format($unreconciledCount) }} {{ __('سجل') }}</span>
    </div>
    @if($unreconciledCount === 0)
      <p class="payment-report-empty" role="status">{{ __('لا توجد سجلات قديمة غير مطابقة ضمن الفترة المحددة.') }}</p>
    @else
      <p class="payment-report-legacy-warning" role="note">{{ __('مجاميع السجلات القديمة أدناه للمراجعة فقط، ولا تمثل مكافئات EGP معتمدة ولا تدخل في المجاميع المطابقة.') }}</p>
      <div class="payment-report-legacy-summary" aria-label="{{ __('مجاميع السجلات القديمة غير المطابقة، مستبعدة من التقرير المطابق') }}">
        <article><span>{{ __('إجمالي التحصيل المسجل') }}</span><strong dir="ltr">{{ $formatUnreconciledEgp(data_get($summary, 'unreconciled_gross_egp')) }}</strong></article>
        <article><span>{{ __('إجمالي المبالغ المستردة المسجلة') }}</span><strong dir="ltr">{{ $formatUnreconciledEgp(data_get($summary, 'unreconciled_refund_egp')) }}</strong></article>
        <article><span>{{ __('صافي المبالغ المسجلة') }}</span><strong dir="ltr">{{ $formatUnreconciledEgp(data_get($summary, 'unreconciled_net_egp')) }}</strong></article>
      </div>
      @if($unreconciledRows->isEmpty())
        <p class="payment-report-empty" role="status">{{ __('عدد السجلات غير المطابقة أعلاه ملخص فقط؛ تفاصيلها غير متاحة ضمن صفوف التقرير.') }}</p>
      @else
      <div class="payment-report-table-wrap payment-report-legacy-wrap" role="region" aria-label="{{ __('جدول السجلات القديمة غير المطابقة قابل للتمرير أفقيًا') }}" tabindex="0">
        <table class="tbl payment-report-table payment-report-legacy-table">
          <thead>
            <tr>
              <th scope="col">{{ __('طريقة الدفع المسجلة') }}</th>
              <th scope="col">{{ __('الحساب') }}</th>
              <th scope="col">{{ __('العملة المسجلة') }}</th>
              <th scope="col" class="payment-report-number">{{ __('إجمالي التحصيل المسجل') }}</th>
              <th scope="col" class="payment-report-number">{{ __('المسترد بنجاح المسجل') }}</th>
              <th scope="col" class="payment-report-number">{{ __('الصافي المسجل') }}</th>
              <th scope="col">{{ __('حالة المطابقة') }}</th>
            </tr>
          </thead>
          <tbody>
            @foreach($unreconciledRows as $row)
              @php
                $rowCurrencyCode = (string) data_get($row, 'currency_code', '');
                $rowCurrencySymbol = (string) data_get($row, 'currency_symbol', '');
                $currencyLabel = trim($rowCurrencySymbol . ' ' . $rowCurrencyCode);
              @endphp
              <tr>
                <td>{{ data_get($row, 'payment_method_label', data_get($row, 'payment_method', '—')) }}</td>
                <td>{{ data_get($row, 'account_label', '—') }}</td>
                <td dir="ltr">{{ $currencyLabel !== '' ? $currencyLabel : '—' }}</td>
                <td class="payment-report-number" dir="ltr">{{ data_get($row, 'gross_amount') !== null ? $formatNumber(data_get($row, 'gross_amount')) : '—' }}</td>
                <td class="payment-report-number" dir="ltr">{{ data_get($row, 'refund_amount') !== null ? $formatNumber(data_get($row, 'refund_amount')) : '—' }}</td>
                <td class="payment-report-number" dir="ltr">{{ data_get($row, 'net_amount') !== null ? $formatNumber(data_get($row, 'net_amount')) : '—' }}</td>
                <td><span class="payment-report-unreconciled-badge">{{ __('غير مطابقة — خارج المجاميع') }}</span></td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <div class="payment-report-cards">
        @foreach($unreconciledRows as $row)
          @php
            $rowCurrencyCode = (string) data_get($row, 'currency_code', '');
            $rowCurrencySymbol = (string) data_get($row, 'currency_symbol', '');
            $currencyLabel = trim($rowCurrencySymbol . ' ' . $rowCurrencyCode);
          @endphp
          <article class="payment-report-row-card payment-report-unreconciled-card">
            <h4>{{ data_get($row, 'payment_method_label', data_get($row, 'payment_method', '—')) }}</h4>
            <p class="payment-report-card-account">{{ data_get($row, 'account_label', '—') }} <span dir="ltr">{{ $currencyLabel !== '' ? $currencyLabel : '—' }}</span></p>
            <p><span class="payment-report-unreconciled-badge">{{ __('غير مطابقة — خارج المجاميع') }}</span></p>
            <dl>
              <div><dt>{{ __('إجمالي التحصيل المسجل') }}</dt><dd dir="ltr">{{ data_get($row, 'gross_amount') !== null ? $formatNumber(data_get($row, 'gross_amount')) : '—' }}</dd></div>
              <div><dt>{{ __('المسترد بنجاح المسجل') }}</dt><dd dir="ltr">{{ data_get($row, 'refund_amount') !== null ? $formatNumber(data_get($row, 'refund_amount')) : '—' }}</dd></div>
              <div><dt>{{ __('الصافي المسجل') }}</dt><dd dir="ltr">{{ data_get($row, 'net_amount') !== null ? $formatNumber(data_get($row, 'net_amount')) : '—' }}</dd></div>
            </dl>
          </article>
        @endforeach
      </div>
      @endif
    @endif
  </section>
</div>

<style>
  .payment-report{--payment-ink:#1d2939;--payment-muted:#667085;--payment-border:#e8edf3}
  .payment-report-intro{margin:0 0 20px}
  .payment-report-eyebrow{margin:0 0 5px;color:#a47719;font-size:12px;font-weight:800}
  .payment-report-intro h2{margin:0;color:var(--payment-ink);font-size:23px;line-height:1.35}
  .payment-report-description{margin:7px 0 0;color:var(--payment-muted);font-size:14px}
  .payment-report-note{margin:8px 0 0;color:#475467;font-size:13px}
  .payment-report-filter{margin-bottom:18px}
  .payment-report-filter .panel-head h3,.payment-report-table-panel .panel-head h3,.payment-report-legacy-panel .panel-head h3{margin:0;color:var(--payment-ink);font-size:15px}
  .payment-report-filter-form{display:grid;grid-template-columns:repeat(4,minmax(150px,1fr)) auto;align-items:end;gap:12px;padding:16px 20px 20px}
  .payment-report-field{display:grid;gap:7px;min-width:0}
  .payment-report-field label{color:#475467;font-size:13px;font-weight:700}
  .payment-report-field input,.payment-report-field select{width:100%;min-height:42px;padding:8px 11px;border:1px solid #d0d5dd;border-radius:9px;background:#fff;color:var(--payment-ink);font:inherit}
  .payment-report-field input:focus,.payment-report-field select:focus{border-color:#0f766e;outline:3px solid rgba(15,118,110,.14)}
  .payment-report-filter-actions{display:flex;gap:8px}
  .payment-report-filter-actions .btn{min-height:42px;white-space:nowrap}
  .payment-report-clear{display:inline-flex;align-items:center;justify-content:center;text-decoration:none}
  .payment-report-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px;margin:0 0 6px}
  .payment-report-section-title{grid-column:1/-1;margin:0 0 1px;color:var(--payment-ink);font-size:15px}
  .payment-report-summary-card{display:flex;align-items:center;gap:13px;min-width:0;padding:16px;border:1px solid var(--payment-border);border-radius:13px;background:linear-gradient(145deg,#fff,#fbfcfe);box-shadow:0 3px 12px rgba(16,24,40,.035)}
  .payment-report-card-icon{display:grid;place-items:center;width:40px;height:40px;flex:0 0 40px;border-radius:12px;background:#f2f6f7;font-size:19px}
  .payment-report-summary-card p{margin:0 0 5px;color:var(--payment-muted);font-size:12px;font-weight:700}
  .payment-report-summary-card strong{color:var(--payment-ink);font-size:22px;font-variant-numeric:tabular-nums;white-space:nowrap}
  .payment-report-summary-card strong small{font-size:12px}
  .payment-report-refund-card .payment-report-card-icon{background:#fff7e5}
  .payment-report-net-card .payment-report-card-icon{background:#e8f4f2}
  .payment-report-summary-note{margin:0 0 18px;color:var(--payment-muted);font-size:12px}
  .payment-report-table-panel,.payment-report-legacy-panel{min-width:0;margin-bottom:17px;overflow:hidden}
  .payment-report-table-panel .panel-head p,.payment-report-legacy-panel .panel-head p{margin:5px 0 0;color:var(--payment-muted);font-size:12px}
  .payment-report-table-wrap{overflow:auto}
  .payment-report-table{min-width:1080px}
  .payment-report-table th,.payment-report-table td{padding:11px 13px;vertical-align:middle}
  .payment-report-number{min-width:125px;text-align:end;font-variant-numeric:tabular-nums;white-space:nowrap}
  .payment-report-egp{color:#344054}
  .payment-report-empty{margin:0;padding:25px 16px;text-align:center;color:var(--payment-muted)}
  .payment-report-count{display:inline-flex;align-items:center;min-height:30px;padding:4px 10px;border-radius:999px;background:#fff4e5;color:#8a4b08;font-size:12px;font-weight:800;white-space:nowrap}
  .payment-report-legacy-panel{border-color:#f1d6a8}
  .payment-report-legacy-panel .panel-head{background:#fffcf5}
  .payment-report-legacy-warning{margin:0;padding:12px 16px 0;color:#8a4b08;font-size:12px}
  .payment-report-legacy-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;padding:12px 16px}
  .payment-report-legacy-summary article{display:grid;gap:6px;min-width:0;padding:12px;border:1px solid #f1d6a8;border-radius:10px;background:#fffcf5}
  .payment-report-legacy-summary span{color:#8a4b08;font-size:12px;font-weight:700}
  .payment-report-legacy-summary strong{color:#344054;font-size:18px;font-variant-numeric:tabular-nums}
  .payment-report-legacy-table{min-width:850px}
  .payment-report-unreconciled-badge{display:inline-flex;align-items:center;padding:5px 8px;border:1px solid #f1d6a8;border-radius:7px;background:#fff8e8;color:#8a4b08;font-size:11px;font-weight:800;white-space:nowrap}
  .payment-report-table-wrap:focus-visible{outline:3px solid rgba(15,118,110,.25);outline-offset:-3px}
  .payment-report-cards{display:none}
  @media(max-width:1100px){.payment-report-filter-form{grid-template-columns:repeat(2,minmax(0,1fr))}.payment-report-filter-actions{grid-column:1/-1}}
  @media(max-width:760px){.payment-report-summary{grid-template-columns:1fr}.payment-report-section-title{grid-column:auto}.payment-report-table-wrap{display:none}.payment-report-cards{display:grid;gap:10px;padding:12px}.payment-report-row-card{min-width:0;padding:13px;border:1px solid var(--payment-border);border-radius:11px;background:#fff}.payment-report-row-card h4{margin:0;color:var(--payment-ink);font-size:14px}.payment-report-card-account{display:flex;justify-content:space-between;gap:12px;margin:5px 0 10px;color:var(--payment-muted);font-size:12px}.payment-report-row-card dl{display:grid;gap:0;margin:0}.payment-report-row-card dl>div{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-top:1px solid #f0f2f5}.payment-report-row-card dt{color:#667085;font-size:12px}.payment-report-row-card dd{margin:0;color:#344054;font-size:12px;font-variant-numeric:tabular-nums;white-space:nowrap}.payment-report-unreconciled-card{border-color:#f1d6a8;background:#fffcf5}}
  @media(max-width:560px){.payment-report-intro h2{font-size:20px}.payment-report-filter-form{grid-template-columns:1fr;padding:14px}.payment-report-filter-actions{display:grid;grid-template-columns:1fr 1fr}.payment-report-filter-actions .btn{width:100%;padding-inline:8px}.payment-report-summary-card{padding:13px}.payment-report-summary-card strong{font-size:20px}.payment-report-legacy-panel .panel-head{align-items:flex-start;gap:10px}.payment-report-legacy-summary{grid-template-columns:1fr;padding:10px 12px}}
</style>
@endsection
