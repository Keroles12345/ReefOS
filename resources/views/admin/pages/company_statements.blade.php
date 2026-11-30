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
      <p>{{ __('تعذر تسجيل التوريد. راجع البيانات وحاول مرة أخرى.') }}</p>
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
          <strong>{{ __('توريد الشركة للصندوق غير متاح حاليًا.') }}</strong>
          <p>{{ __('يجب تجهيز مخطط قاعدة البيانات قبل تفعيل تسجيل التوريدات. لم يتم تسجيل أي تحويل.') }}</p>
        </section>
      @else
      <section class="statement-panel" aria-labelledby="company-collection-title">
        <h3 id="company-collection-title">{{ __('توريد متحصلات الشركة للصندوق') }}</h3>
        <div class="collection-balance" role="status">
          <span class="collection-balance-label">{{ __('الرصيد المتاح للتوريد من مستحقات الشركة (جنيه مصري)') }}</span>
          <strong class="collection-balance-value">{{ number_format((float) $collectionBalance, 2) }} {{ __('جنيه مصري (EGP)') }}</strong>
        </div>
        <p class="deposit-exclusion-note" role="note">{{ __('الرصيد يعكس المتحصلات المؤهلة من حجوزات EGP المرحلة حديثًا فقط. لا تشمل هذه العملية القيود المرحلة قبل تفعيلها، كما تُستبعد العملات غير EGP والحجوزات بلا عملة أو بعملة غير معيّنة.') }}</p>

        @systemPermission('companies', 'create')
          <form class="statement-panel deposit-panel" method="POST" action="{{ route('accounting.company-statements.transfer') }}" aria-label="{{ __('تسجيل توريد جزئي للصندوق') }}">
            @csrf
            <input type="hidden" name="company_id" value="{{ $selectedCompany->id }}">
            <input type="hidden" name="request_key" value="{{ old('request_key', $requestKey) }}">
            <div class="deposit-form">
              <label for="company-deposit-amount">{{ __('مبلغ التوريد بالجنيه المصري') }}
                <input class="deposit-field" id="company-deposit-amount" type="number" name="amount" min="0.01" step="0.01" inputmode="decimal" value="{{ old('amount') }}" required>
              </label>
              <label for="company-deposit-date">{{ __('تاريخ التوريد') }}
                <input class="deposit-field" id="company-deposit-date" type="date" name="deposit_date" value="{{ old('deposit_date', today()->toDateString()) }}" required>
              </label>
              <label for="company-deposit-region">{{ __('المنطقة النشطة') }}
                <select class="deposit-field" id="company-deposit-region" name="region" required>
                  <option value="">{{ __('اختر منطقة نشطة') }}</option>
                  @foreach($regions as $region)
                    <option value="{{ $region }}" @selected(old('region') === $region)>{{ $region }}</option>
                  @endforeach
                </select>
              </label>
              <label for="company-deposit-notes">{{ __('ملاحظات (اختياري)') }}
                <input class="deposit-field" id="company-deposit-notes" type="text" name="notes" value="{{ old('notes') }}">
              </label>
              <div class="deposit-fixed-target" aria-label="{{ __('جهة التوريد ثابتة') }}">
                <small>{{ __('جهة التوريد') }}</small>
                <strong>{{ __('الصندوق الحالي') }}</strong>
              </div>
              <button class="statement-button" type="submit">{{ __('تسجيل التوريد للصندوق') }}</button>
            </div>
            @if($regions->isEmpty())
              <p class="empty-state" role="status">{{ __('لا توجد منطقة نشطة متاحة. لا يمكن تسجيل التوريد حتى تتوفر منطقة نشطة.') }}</p>
            @endif
          </form>
        @endsystemPermission
      </section>

      <section class="statement-panel" aria-labelledby="company-deposits-title">
        <h3 id="company-deposits-title">{{ __('سجل توريدات الشركة للصندوق') }}</h3>
        <div class="table-scroll" role="region" aria-label="{{ __('جدول توريدات الشركة قابل للتمرير أفقيًا') }}" tabindex="0">
          <table class="statement-table">
            <thead>
              <tr>
                <th scope="col">{{ __('تاريخ التوريد') }}</th>
                <th scope="col">{{ __('المبلغ') }}</th>
                <th scope="col">{{ __('المنطقة') }}</th>
                <th scope="col">{{ __('استلمه') }}</th>
                <th scope="col">{{ __('ملاحظات') }}</th>
              </tr>
            </thead>
            <tbody>
              @forelse($companyDeposits as $deposit)
                <tr>
                  <td>{{ $deposit->deposit_date }}</td>
                  <td class="amount">{{ number_format((float) $deposit->amount, 2) }} {{ __('جنيه مصري (EGP)') }}</td>
                  <td>{{ $deposit->region }}</td>
                  <td>{{ data_get($deposit, 'receiver_name') ?: data_get($deposit, 'received_by') ?: '—' }}</td>
                  <td>{{ $deposit->notes ?: '—' }}</td>
                </tr>
              @empty
                <tr><td class="empty-state" colspan="5">{{ __('لم يتم تسجيل توريدات لهذه الشركة بعد.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </section>
      @endif

    @if($currencySummaries && count($currencySummaries))
      <section class="currency-grid" aria-label="{{ __('ملخص الأرصدة حسب العملة') }}">
        @foreach($currencySummaries as $summary)
          @php
            $currencyCode = data_get($summary, 'currency_code', '');
            $currencySymbol = data_get($summary, 'currency_symbol') ?: $currencyCode;
          @endphp
          <article class="currency-card">
            <h3>{{ $currencyCode }}</h3>
            <div class="currency-metrics">
              <div class="currency-metric"><span class="metric-label">{{ __('الحجوزات') }}</span><strong class="metric-value">{{ number_format((int) data_get($summary, 'bookings', 0)) }}</strong></div>
              <div class="currency-metric"><span class="metric-label">{{ __('الإجمالي') }}</span><strong class="metric-value">{{ number_format((float) data_get($summary, 'amount_total', 0), 2) }} {{ $currencySymbol }}</strong></div>
              <div class="currency-metric"><span class="metric-label">{{ __('المدفوع') }}</span><strong class="metric-value">{{ number_format((float) data_get($summary, 'amount_paid', 0), 2) }} {{ $currencySymbol }}</strong></div>
              <div class="currency-metric"><span class="metric-label">{{ __('المتبقي') }}</span><strong class="metric-value">{{ number_format((float) data_get($summary, 'amount_remaining', 0), 2) }} {{ $currencySymbol }}</strong></div>
            </div>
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
