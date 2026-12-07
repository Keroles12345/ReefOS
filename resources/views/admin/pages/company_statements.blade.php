@extends('admin.layouts.app')
@section('title'){{ __('كشف أرصدة حجوزات الشركات') }}@endsection
@section('page_title'){{ __('كشف أرصدة حجوزات الشركات') }}@endsection
@section('content')
<div class="reef-dashboard company-statements">
  <style>
    .company-statements .statement-intro{margin-bottom:18px}
    .company-statements .statement-notice{margin:12px 0;padding:13px 15px;border:1px solid #f1dfb6;border-radius:12px;background:#fff8e8;color:#704d13;line-height:1.6}
    .company-statements .statement-panel,.company-statements .currency-card{background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;padding:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
    .company-statements .statement-panel{margin-top:16px}
    .company-statements .selector-form{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:end}
    .company-statements .selector-field{display:grid;gap:7px;max-width:620px;font-weight:700}
    .company-statements .statement-select{width:100%;min-height:44px;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink)}
    .company-statements .statement-button{min-height:44px;border:0;border-radius:10px;background:linear-gradient(100deg,var(--reef-teal),var(--reef-cyan));color:#fff;padding:10px 16px;font-weight:700;cursor:pointer}
    .company-statements .company-status{display:inline-flex;margin-inline-start:8px;padding:3px 8px;border-radius:999px;background:#f1f5f9;color:#526579;font-size:12px;font-weight:700}
    .company-statements .currency-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,265px),1fr));gap:14px;margin-top:16px}
    .company-statements .currency-card h3{margin:0 0 14px;color:var(--reef-ink)}
    .company-statements .currency-metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
    .company-statements .currency-metric{min-width:0;padding:11px;border-radius:11px;background:#f7f9fb}
    .company-statements .metric-label{display:block;margin-bottom:6px;color:var(--reef-muted);font-size:12px}
    .company-statements .metric-value{font-size:17px;font-weight:750;color:var(--reef-ink);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
    .company-statements .company-heading{display:flex;flex-wrap:wrap;align-items:baseline;gap:8px 14px}
    .company-statements .company-heading h3{margin:0}
    .company-statements .company-email{color:var(--reef-muted);font-size:13px;overflow-wrap:anywhere}
    .company-statements .table-scroll{max-width:100%;overflow-x:auto;border-radius:0 0 14px 14px}
    .company-statements .statement-table{width:100%;border-collapse:collapse;color:var(--reef-ink)}
    .company-statements .statement-table th,.company-statements .statement-table td{padding:10px;border-bottom:1px solid var(--reef-line);text-align:start;vertical-align:top;white-space:nowrap}
    .company-statements .statement-table th{background:#f1f5f8;color:#526579;font-size:12px}
    .company-statements .passenger-counts{display:flex;flex-wrap:wrap;gap:4px 9px}
    .company-statements .amount{font-variant-numeric:tabular-nums}
    .company-statements .empty-state{padding:22px;text-align:center;color:var(--reef-muted)}
    .company-statements .statement-select:focus-visible,.company-statements .statement-button:focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
    .company-statements .pagination-wrap{margin-top:16px;overflow-x:auto}
    .company-statements .collection-balance{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px 18px;margin:16px 0 0;padding:16px;border:1px solid var(--reef-line);border-radius:14px;background:#f7f9fb}
    .company-statements .collection-balance-label{color:var(--reef-muted);font-size:13px}
    .company-statements .collection-balance-value{font-size:22px;font-weight:750;color:var(--reef-ink);font-variant-numeric:tabular-nums}
    .company-statements .collection-metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:10px;margin-top:14px}
    .company-statements .collection-metric{padding:12px;border:1px solid var(--reef-line);border-radius:11px;background:#f7f9fb}
    .company-statements .collection-metric strong{display:block;margin-top:6px;font-size:17px;font-variant-numeric:tabular-nums}
    .company-statements .deposit-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:12px;align-items:end}
    .company-statements .deposit-form label{display:grid;gap:7px;font-size:13px;font-weight:700}
    .company-statements .deposit-field{width:100%;min-height:44px;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink)}
    .company-statements .deposit-fixed-target{display:flex;flex-direction:column;justify-content:center;min-height:44px;padding:8px 12px;border:1px solid var(--reef-line);border-radius:10px;background:#f7f9fb}
    .company-statements .deposit-fixed-target small{color:var(--reef-muted);font-weight:400}
    .company-statements .deposit-exclusion-note{margin:12px 0;padding:12px 14px;border:1px solid #f1dfb6;border-radius:10px;background:#fff8e8;color:#704d13;line-height:1.6}
    .company-statements .statement-alert{margin:12px 0;padding:12px 14px;border-radius:10px;line-height:1.6}
    .company-statements .statement-success{background:#f0fdf4;color:#176b3a}
    .company-statements .statement-error{background:#fef2f2;color:#a61b1b}
    .company-statements .deposit-form :is(.deposit-field,.statement-button):focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
    @media(max-width:600px){.company-statements .selector-form{grid-template-columns:1fr}.company-statements .statement-button{width:100%}.company-statements .statement-panel,.company-statements .currency-card{padding:13px}}
  </style>

  <header class="reef-page-intro statement-intro">
    <div>
      <p class="reef-page-eyebrow">{{ __('التقارير التشغيلية') }}</p>
      <h2>{{ __('كشف أرصدة حجوزات الشركات') }}</h2>
      <p class="reef-page-description">{{ __('عرض الحجوزات وأرصدتها المسجلة حسب العملة الأصلية للشركة.') }}</p>
    </div>
  </header>

  <p class="statement-notice" role="note">{{ __('هذا تقرير لأرصدة الحجوزات الحالية، وليس دفتر أستاذ أو كشف حساب عام.') }}</p>
  @if(session('status'))
    <div class="statement-alert statement-success" role="status" aria-live="polite">{{ __(session('status')) }}</div>
  @endif
  @if($errors->any())
    <div class="statement-alert statement-error" role="alert" aria-live="assertive">
      <p>{{ __('تعذر تسجيل التحصيل. راجع البيانات وحاول مرة أخرى.') }}</p>
      <ul>
        @foreach($errors->all() as $error)
          <li>{{ $error }}</li>
        @endforeach
      </ul>
    </div>
  @endif

  <section class="statement-panel" aria-labelledby="company-selector-title">
    <form class="selector-form" method="GET" action="{{ route('accounting.company-statements') }}">
      <label class="selector-field" for="statement-company">
        <span id="company-selector-title">{{ __('اختر الشركة') }}</span>
        <select class="statement-select" id="statement-company" name="company_id">
          <option value="">{{ __('اختر شركة لعرض حجوزاتها') }}</option>
          @forelse($companies as $company)
            <option value="{{ $company->id }}" @selected($selectedCompany && (string) $selectedCompany->id === (string) $company->id)>
              {{ $company->name }} — {{ $company->status ? __('نشطة') : __('مؤرشفة') }}@if(filled($company->email)) — {{ __('البريد الإلكتروني') }}: {{ $company->email }}@endif
            </option>
          @empty
          @endforelse
        </select>
      </label>
      <button class="statement-button" type="submit">{{ __('عرض التقرير') }}</button>
    </form>
    @if($companies->isEmpty())
      <p class="empty-state" role="status">{{ __('لا توجد شركات متاحة ضمن هذا الحساب.') }}</p>
    @endif
  </section>

  @if($selectedCompany)
    <section class="statement-panel" aria-labelledby="selected-company-title">
      <div class="company-heading">
        <h3 id="selected-company-title">{{ $selectedCompany->name }}</h3>
        @if(filled($selectedCompany->email))
          <span class="company-email" dir="auto">{{ __('البريد الإلكتروني') }}: {{ $selectedCompany->email }}</span>
        @endif
        @unless($selectedCompany->status)
          <span class="company-status">{{ __('مؤرشفة') }}</span>
        @endunless
      </div>
    </section>

      @if(!$transferFeatureAvailable)
        <section class="statement-panel statement-alert statement-error" role="alert">
          <strong>{{ __('تحصيل الشركة غير متاح حاليًا.') }}</strong>
          <p>{{ __('يجب تجهيز مخطط قاعدة البيانات قبل تفعيل التحصيل. لم يتم تسجيل أي قيد.') }}</p>
        </section>
      @else
      <section class="statement-panel" aria-labelledby="company-collection-title">
        <h3 id="company-collection-title">{{ __('تحصيل عام من الشركة') }}</h3>
        <div class="collection-balance" role="status">
          <span class="collection-balance-label">{{ __('الرصيد الحالي المثبت القابل للتحصيل من حساب 1201') }}</span>
          <strong class="collection-balance-value">
            @if($collectionBalance['ready'] && !$collectionBalance['reconciliation_blocked'])
              {{ $collectionBalance['remaining_balance'] }} {{ __('جنيه مصري (EGP)') }}
            @else
              {{ __('غير متاح حتى اكتمال التسوية') }}
            @endif
          </strong>
        </div>
        <div class="collection-metrics" aria-label="{{ __('تفاصيل رصيد التحصيل') }}">
          <div class="collection-metric"><span class="metric-label">{{ __('الرصيد الافتتاحي المثبت') }}</span><strong>{{ $collectionBalance['opening_balance'] ?? '0.00' }} EGP</strong></div>
          <div class="collection-metric"><span class="metric-label">{{ __('التحصيلات السابقة المرتبطة بقيود 1201') }}</span><strong>{{ $collectionBalance['previous_collections'] ?? '0.00' }} EGP</strong></div>
          <div class="collection-metric"><span class="metric-label">{{ __('المتبقي الحالي') }}</span><strong id="collection-current-balance">{{ $collectionBalance['remaining_balance'] ?? '0.00' }} EGP</strong></div>
          <div class="collection-metric"><span class="metric-label">{{ __('المتبقي بعد المبلغ المقترح') }}</span><strong id="collection-proposed-balance">{{ $collectionBalance['remaining_balance'] ?? '0.00' }} EGP</strong></div>
        </div>
        <p class="deposit-exclusion-note" role="note">
          {{ __('يُحتسب الرصيد القابل للتحصيل من قيود الحجوزات المرحّلة والمتوازنة المرتبطة بالعمليات، بعملات EGP وEUR وGBP وUSD، بعد طرح التحصيلات السابقة المثبتة.') }}
          {{ __('لا تُحتسب الحجوزات غير المرحلة أو الملغاة أو المستردة أو ذات معالجة استرداد غير محسومة، ولا أرصدة COM.') }}
        </p>
        @if(!empty($collectionBalance['block_reason']))
          <p class="statement-alert statement-error" role="alert">{{ $collectionBalance['block_reason'] }}</p>
        @endif
        @if(!empty($collectionBalance['exclusions']))
          <p class="deposit-exclusion-note" role="note">
            {{ __('حجوزات مستبعدة حسب السبب:') }}
            {{ __('عملة غير مدعومة: :count', ['count' => $collectionBalance['exclusions']['unsupported_currency'] ?? 0]) }}،
            {{ __('ملغاة: :count', ['count' => $collectionBalance['exclusions']['cancelled'] ?? 0]) }}،
            {{ __('مستردة أو استرداد غير محسوم: :count', ['count' => $collectionBalance['exclusions']['refunded_or_refund_pending'] ?? 0]) }}،
            {{ __('غير مرحلة: :count', ['count' => $collectionBalance['exclusions']['unposted'] ?? 0]) }}،
            {{ __('قيد غير متسق: :count', ['count' => $collectionBalance['exclusions']['unreconciled_journal'] ?? 0]) }}.
          </p>
        @endif

        @systemPermission('companies', 'create')
          <form id="company-collection-form" class="statement-panel deposit-panel" method="POST" action="{{ route('accounting.company-statements.transfer') }}" aria-label="{{ __('تسجيل تحصيل عام من الشركة') }}">
            @csrf
            <input type="hidden" name="company_id" value="{{ $selectedCompany->id }}">
            <input type="hidden" name="company_token" value="{{ $companyToken }}">
            <input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
            <div class="deposit-form">
              <label for="company-collection-currency">{{ __('عملة التحصيل') }}
                <select class="deposit-field" id="company-collection-currency" name="currency_id" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty()) required>
                  <option value="">{{ __('اختر العملة') }}</option>
                  @foreach($collectionCurrencies as $currency)
                    @php
                      $summaryCurrencyBalance = collect(data_get($collectionBalance, 'currency_balances', []))
                        ->first(fn ($balance) => data_get($balance, 'currency_code') === $currency->code);
                      $remainingNative = data_get($summaryCurrencyBalance, 'remaining_native', '0.00');
                    @endphp
                    <option value="{{ $currency->id }}" data-remaining="{{ $remainingNative }}" data-code="{{ $currency->code }}" @disabled((float) $remainingNative <= 0) @selected((string) old('currency_id') === (string) $currency->id)>
                      {{ $currency->code }} — {{ $remainingNative }}
                    </option>
                  @endforeach
                </select>
              </label>
              <label for="company-collection-amount">{{ __('مبلغ التحصيل بالعملة') }}
                <input class="deposit-field" id="company-collection-amount" type="number" name="amount" min="0.01" max="{{ $collectionBalance['remaining_balance'] ?? '0.00' }}" step="0.01" inputmode="decimal" value="{{ old('amount') }}" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty()) required>
              </label>
              <label for="company-collection-destination">{{ __('حساب الصندوق أو البنك') }}
                <select class="deposit-field" id="company-collection-destination" name="destination_account_id" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty()) required>
                  <option value="">{{ __('اختر حسابًا معتمدًا') }}</option>
                  @foreach($cashboxAccounts as $account)
                    <option value="{{ $account->id }}" @selected((string) old('destination_account_id') === (string) $account->id)>{{ $account->acc_no }} — {{ $account->name }}</option>
                  @endforeach
                </select>
              </label>
              <label for="company-collection-date">{{ __('تاريخ التحصيل') }}
                <input class="deposit-field" id="company-collection-date" type="date" name="deposit_date" value="{{ old('deposit_date', today()->toDateString()) }}" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty()) required>
              </label>
              <label for="company-collection-reference">{{ __('رقم المرجع (اختياري)') }}
                <input class="deposit-field" id="company-collection-reference" type="text" name="reference_number" maxlength="120" value="{{ old('reference_number') }}" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty())>
              </label>
              <label for="company-collection-notes">{{ __('ملاحظات (اختياري)') }}
                <input class="deposit-field" id="company-collection-notes" type="text" name="notes" maxlength="1000" value="{{ old('notes') }}" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty())>
              </label>
              <button class="statement-button" type="submit" @disabled(empty($collectionBalance['can_collect']) || $cashboxAccounts->isEmpty())>{{ __('تسجيل التحصيل') }}</button>
            </div>
            @if($cashboxAccounts->isEmpty())
              <p class="empty-state" role="status">{{ __('لا توجد حسابات أصول نشطة ومصرح بها كصندوق أو بنك. لم يتم تصنيف أي حساب تلقائيًا.') }}</p>
            @endif
          </form>
        @endsystemPermission
      </section>

      <section class="statement-panel" aria-labelledby="company-deposits-title">
        <h3 id="company-deposits-title">{{ __('سجل تحصيلات الشركة') }}</h3>
        <div class="table-scroll" role="region" aria-label="{{ __('جدول توريدات الشركة قابل للتمرير أفقيًا') }}" tabindex="0">
          <table class="statement-table">
            <thead>
              <tr>
                <th scope="col">{{ __('التاريخ') }}</th>
                <th scope="col">{{ __('المبلغ') }}</th>
                <th scope="col">{{ __('العملة') }}</th>
                <th scope="col">{{ __('حساب 1201') }}</th>
                <th scope="col">{{ __('حساب الصندوق أو البنك') }}</th>
                <th scope="col">{{ __('رقم المرجع') }}</th>
                <th scope="col">{{ __('المستلم') }}</th>
                <th scope="col">{{ __('مرجع القيد') }}</th>
                <th scope="col">{{ __('ملاحظات') }}</th>
              </tr>
            </thead>
            <tbody>
              @forelse($companyDeposits as $deposit)
                <tr>
                  <td>{{ $deposit->deposit_date }}</td>
                  <td class="amount">{{ $deposit->amount }}</td>
                  <td>{{ $deposit->currency_code ?: __('غير محدد') }}</td>
                  <td>{{ $deposit->source_account_number ? $deposit->source_account_number.' — '.$deposit->source_account_name : __('سجل قديم غير منسوب') }}</td>
                  <td>{{ $deposit->destination_account_number ? $deposit->destination_account_number.' — '.$deposit->destination_account_name : '—' }}</td>
                  <td>{{ $deposit->reference_number ?: '—' }}</td>
                  <td>{{ $deposit->received_by_name ?: '—' }}</td>
                  <td>{{ $deposit->journal_reference ?: '—' }}</td>
                  <td>{{ $deposit->notes ?: '—' }}</td>
                </tr>
              @empty
                <tr><td class="empty-state" colspan="9">{{ __('لم يتم تسجيل تحصيلات لهذه الشركة بعد.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </section>
      @endif

      @if($transferFeatureAvailable)
        <script>
          const collectionAmount = document.getElementById('company-collection-amount');
          const collectionCurrency = document.getElementById('company-collection-currency');
          const amountToCents = value => {
            const match = /^(\d+)(?:\.(\d{0,2}))?$/.exec(value);
            return match ? BigInt(match[1]) * 100n + BigInt((match[2] || '').padEnd(2, '0')) : 0n;
          };
          const formatCents = cents => `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
          if (collectionCurrency && collectionAmount) {
            collectionCurrency.addEventListener('change', () => {
              const selected = collectionCurrency.options[collectionCurrency.selectedIndex];
              const remaining = selected?.dataset.remaining || '0.00';
              const code = selected?.dataset.code || '';
              collectionAmount.max = remaining;
              collectionAmount.value = '';
            });
          }
          if (collectionAmount) {
            collectionAmount.addEventListener('input', () => {
              const selected = collectionCurrency?.options[collectionCurrency.selectedIndex];
              const remaining = amountToCents(selected?.dataset.remaining || '0.00');
              const proposedCents = amountToCents(collectionAmount.value);
              const boundedCents = proposedCents > remaining
                ? remaining
                : proposedCents;
              const code = selected?.dataset.code || '';
              document.getElementById('collection-proposed-balance').textContent =
                `${formatCents(remaining - boundedCents)} ${code}`;
            });
          }
        </script>
      @endif

    @if($currencySummaries && count($currencySummaries))
      <section class="currency-grid" aria-label="{{ __('ملخص الأرصدة حسب العملة') }}">
        @foreach($currencySummaries as $summary)
          @php
            $currencyCode = data_get($summary, 'currency_code', '');
            $currencySymbol = data_get($summary, 'currency_symbol') ?: $currencyCode;
            $currencyBalance = collect(data_get($collectionBalance, 'currency_balances', []))
              ->first(fn ($balance) => data_get($balance, 'currency_code') === $currencyCode);
          @endphp
          <article class="statement-panel currency-card">
            <h3>{{ $currencyCode }}</h3>
            <dl>
              <dt>{{ __('الإجمالي') }}</dt>
              <dd>{{ data_get($summary, 'amount_total', '0.00') }} {{ $currencySymbol }}</dd>
              <dt>{{ __('المدفوع') }}</dt>
              <dd>{{ data_get($summary, 'amount_paid', '0.00') }} {{ $currencySymbol }}</dd>
              <dt>{{ __('المتبقي عليهم') }}</dt>
              <dd>{{ data_get($summary, 'amount_remaining', '0.00') }} {{ $currencySymbol }}</dd>
              @if($currencyBalance)
                <dt>{{ __('المتبقي قابل للتحصيل') }}</dt>
                <dd>{{ data_get($currencyBalance, 'remaining_native', '0.00') }} {{ $currencySymbol }}</dd>
                <dt>{{ __('مقابلها بالمصري') }}</dt>
                <dd>{{ data_get($currencyBalance, 'egp_equivalent', '0.00') }} EGP</dd>
              @endif
            </dl>
          </article>
        @endforeach
      </section>
    @elseif($unassignedCurrencyBookings === 0)
      <section class="statement-panel"><p class="empty-state" role="status">{{ __('لا توجد أرصدة مسجلة لعرضها.') }}</p></section>
    @endif

    @if($unassignedCurrencyBookings > 0)
      <section class="statement-panel" role="note">
        <h3>{{ __('حجوزات بدون عملة') }}</h3>
        <p>{{ __('عدد الحجوزات التي لا توجد لها عملة مسجلة:') }} <strong>{{ number_format($unassignedCurrencyBookings) }}</strong></p>
        <p>{{ __('لم تُجمع مبالغ هذه الحجوزات ضمن أي إجمالي للعملات.') }}</p>
      </section>
    @endif

    <section class="statement-panel" aria-labelledby="booking-details-title">
      <h3 id="booking-details-title">{{ __('تفاصيل الحجوزات') }}</h3>
      <div class="table-scroll" role="region" aria-label="{{ __('جدول الحجوزات قابل للتمرير أفقيًا') }}" tabindex="0">
        <table class="statement-table">
          <thead>
            <tr>
              <th scope="col">{{ __('مرجع الحجز') }}</th>
              <th scope="col">{{ __('اسم العميل') }}</th>
              <th scope="col">{{ __('اسم الرحلة') }}</th>
              <th scope="col">{{ __('تاريخ الرحلة') }}</th>
              <th scope="col">{{ __('أعداد الركاب') }}</th>
              <th scope="col">{{ __('العملة') }}</th>
              <th scope="col">{{ __('الإجمالي') }}</th>
              <th scope="col">{{ __('المدفوع') }}</th>
              <th scope="col">{{ __('المتبقي') }}</th>
              <th scope="col">{{ __('حالة الحجز') }}</th>
              <th scope="col">{{ __('حالة الدفع') }}</th>
              <th scope="col">{{ __('حالة العملية') }}</th>
            </tr>
          </thead>
          <tbody id="company-booking-rows">
            @include('admin.pages.partials.company-booking-rows', ['bookings' => $bookingDetails ?? []])
          </tbody>
        </table>
      </div>
      @if($bookingDetails)
        <div
          class="infinite-scroll audit-load-more"
          data-infinite-scroll
          data-rows="#company-booking-rows"
          data-summary="#company-booking-summary"
          data-next-page="{{ $bookingDetails->nextPageUrl() }}"
          data-has-more="{{ $bookingDetails->hasMorePages() ? 'true' : 'false' }}"
          data-loading-text="{{ __('جاري تحميل المزيد...') }}"
          data-more-text="{{ __('تحميل المزيد') }}"
          data-retry-text="{{ __('تعذّر تحميل السجلات. حاول مرة أخرى.') }}"
          data-end-text="{{ __('تم تحميل كل النتائج') }}"
          role="status"
          aria-live="polite"
          dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}"
        >
          <p class="audit-pagination-summary" id="company-booking-summary">
            {{ __('عرض :from إلى :to من أصل :total حجز', [
              'from' => number_format($bookingDetails->firstItem() ?? 0),
              'to' => number_format($bookingDetails->lastItem() ?? 0),
              'total' => number_format($bookingDetails->total()),
            ]) }}
          </p>
          <span class="audit-load-message" data-load-message role="status" aria-live="polite">
            <span class="audit-loading-spinner" data-load-spinner aria-hidden="true" hidden></span>
            <span data-load-message-text></span>
          </span>
          <button class="btn btn-dark audit-load-button" data-load-more-button type="button">{{ __('تحميل المزيد') }}</button>
          <span class="audit-load-sentinel" data-load-sentinel aria-hidden="true"></span>
        </div>
      @endif
    </section>
  @else
    <section class="statement-panel"><p class="empty-state" role="status">{{ __('اختر شركة لعرض ملخص أرصدتها وحجوزاتها.') }}</p></section>
  @endif
</div>
@endsection
