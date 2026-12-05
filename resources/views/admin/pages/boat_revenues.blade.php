@extends('admin.layouts.app')
@section('title')إيرادات المراكب@endsection
@section('page_title')إيرادات المراكب@endsection
@section('content')
<div class="reef-dashboard">
<style>
  .reef-dashboard .boat-revenue-panel{background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;padding:16px;margin-top:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
  .reef-dashboard .boat-revenue-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));gap:12px;align-items:end}
  .reef-dashboard .boat-revenue-filters label{display:grid;gap:6px;font-size:13px;font-weight:600;color:#45586b}
  .reef-dashboard .boat-revenue-input{width:100%;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink)}
  .reef-dashboard .boat-revenue-submit{min-height:40px;border:0;border-radius:10px;background:linear-gradient(100deg,var(--reef-teal),var(--reef-cyan));color:#fff;padding:11px 16px;font-weight:700;cursor:pointer}
  .reef-dashboard .boat-revenue-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:14px;margin:18px 0}
  .reef-dashboard .boat-revenue-card{background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;padding:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
  .reef-dashboard .boat-revenue-label{color:var(--reef-muted);font-size:13px;margin-bottom:8px}
  .reef-dashboard .boat-revenue-value{font-size:22px;font-weight:700;color:var(--reef-ink);font-variant-numeric:tabular-nums}
  .reef-dashboard .boat-revenue-scroll{max-width:100%;overflow-x:auto;border-radius:0 0 15px 15px}
  .reef-dashboard .boat-revenue-table{width:100%;border-collapse:collapse;color:var(--reef-ink)}
  .reef-dashboard .boat-revenue-table th,.reef-dashboard .boat-revenue-table td{padding:10px;border-bottom:1px solid var(--reef-line);text-align:start;white-space:nowrap}
  .reef-dashboard .boat-revenue-table th{background:#f1f5f8;color:#526579;font-size:12px}
  .reef-dashboard :is(.boat-revenue-input,.boat-revenue-submit):focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
</style>

<header class="reef-page-intro">
  <div>
    <p class="reef-page-eyebrow">تقارير الإيرادات</p>
    <h2>إيرادات المراكب</h2>
    <p class="reef-page-description">إيرادات المراكب محسوبة من الجانب الدائن لحساب إيراد كل مركب في القيود المرحلة. التحصيل النقدي أو المبالغ الموجودة بعهدة الموظفين تظهر في حساباتها المنفصلة، وليست إيرادًا للصندوق.</p>
  </div>
</header>

<div class="boat-revenue-panel">
  <form class="boat-revenue-filters" method="GET" action="{{ route('boat-revenues.index') }}">
    <label>نوع الملكية
      <select class="boat-revenue-input" name="ownership_type" id="boat-ownership-filter">
        <option value="">كل المراكب</option>
        <option value="internal" @selected(($filters['ownership_type'] ?? '') === 'internal')>داخلي</option>
        <option value="external" @selected(($filters['ownership_type'] ?? '') === 'external')>خارجي</option>
      </select>
    </label>
    <label>المركب
      <select class="boat-revenue-input" name="boat_id" id="boat-resource-filter">
        <option value="">كل المراكب</option>
        @foreach($boatOptions as $boat)
          <option value="{{ $boat->id }}" data-ownership="{{ $boat->ownership_type }}" @selected((string) ($filters['boat_id'] ?? '') === (string) $boat->id)>{{ $boat->name }} · {{ $boat->code }}{{ $boat->is_active ? '' : ' (مؤرشف)' }}</option>
        @endforeach
      </select>
    </label>
    <label>من تاريخ
      <input class="boat-revenue-input" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
    </label>
    <label>إلى تاريخ
      <input class="boat-revenue-input" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
    </label>
    <button class="boat-revenue-submit" type="submit">عرض الإيرادات</button>
  </form>
</div>

<script>
(() => {
  const ownershipFilter = document.getElementById('boat-ownership-filter');
  const boatFilter = document.getElementById('boat-resource-filter');
  const filterBoats = () => {
    [...boatFilter.options].forEach(option => {
      if (!option.value) return;
      option.hidden = ownershipFilter.value !== '' && option.dataset.ownership !== ownershipFilter.value;
    });
    const selected = boatFilter.selectedOptions[0];
    if (selected?.hidden) boatFilter.value = '';
  };
  ownershipFilter.addEventListener('change', filterBoats);
  filterBoats();
})();
</script>

<div class="boat-revenue-grid">
  <div class="boat-revenue-card">
    <div class="boat-revenue-label">إجمالي إيرادات كل المراكب في الفترة</div>
    <div class="boat-revenue-value">{{ number_format($periodTotal, 2) }} ج.م</div>
  </div>
  <div class="boat-revenue-card">
    <div class="boat-revenue-label">إيرادات المراكب الداخلية في الفترة</div>
    <div class="boat-revenue-value">{{ number_format($internalRevenueTotal, 2) }} ج.م</div>
  </div>
  <div class="boat-revenue-card">
    <div class="boat-revenue-label">إيرادات المراكب الخارجية في الفترة</div>
    <div class="boat-revenue-value">{{ number_format($externalRevenueTotal, 2) }} ج.م</div>
  </div>
  @if($selectedBoat)
    <div class="boat-revenue-card">
      <div class="boat-revenue-label">إيراد {{ $selectedBoat->name }}</div>
      <div class="boat-revenue-value">{{ number_format($revenueTotal, 2) }} ج.م</div>
    </div>
  @endif
</div>

@if($selectedBoat)
  <div class="boat-revenue-panel">
    <h3 style="margin:0 0 14px">تفاصيل إيراد {{ $selectedBoat->name }}</h3>
    <div class="boat-revenue-scroll">
      <table class="boat-revenue-table">
        <thead><tr><th>التاريخ</th><th>رقم الحجز</th><th>رقم الحركة</th><th>البيان</th><th>الإيراد</th></tr></thead>
        <tbody id="boat-revenue-rows">
          @if($entries->isEmpty())
            <tr><td colspan="5" class="hint">لا توجد إيرادات مرحلة لهذا المركب في الفترة المحددة.</td></tr>
          @else
            @include('admin.pages.partials.boat-revenue-rows', ['entries' => $entries])
          @endif
        </tbody>
      </table>
    </div>
    @if($entries instanceof \Illuminate\Contracts\Pagination\Paginator)
      <div
        class="infinite-scroll audit-load-more revenue-infinite-scroll"
        data-infinite-scroll
        data-rows="#boat-revenue-rows"
        data-summary="#boat-revenue-summary"
        data-next-page="{{ $entries->nextPageUrl() }}"
        data-has-more="{{ $entries->hasMorePages() ? 'true' : 'false' }}"
        data-loading-text="{{ __('جاري تحميل المزيد...') }}"
        data-more-text="{{ __('تحميل المزيد') }}"
        data-retry-text="{{ __('تعذّر تحميل السجلات. حاول مرة أخرى.') }}"
        data-end-text="{{ __('تم تحميل كل النتائج') }}"
        role="status"
        aria-live="polite"
        dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}"
      >
        <p class="audit-pagination-summary" id="boat-revenue-summary">
          {{ __('عرض :from إلى :to من أصل :total سجل', [
            'from' => number_format($entries->firstItem()),
            'to' => number_format($entries->lastItem()),
            'total' => number_format($entries->total()),
          ]) }}
        </p>
        <span class="audit-load-message" data-load-message>
          <span class="audit-loading-spinner" data-load-spinner aria-hidden="true" hidden></span>
          <span data-load-message-text></span>
        </span>
        <button class="btn btn-dark audit-load-button" data-load-more-button type="button">{{ __('تحميل المزيد') }}</button>
        <span class="audit-load-sentinel" data-load-sentinel aria-hidden="true"></span>
      </div>
    @endif
  </div>
@else
  <div class="boat-revenue-panel">
    <h3 style="margin:0 0 14px">إيرادات المراكب</h3>
    <div class="boat-revenue-scroll">
      <table class="boat-revenue-table">
        <thead><tr><th>المركب</th><th>الكود</th><th>نوع الملكية</th><th>حساب الإيراد</th><th>إيراد الفترة</th></tr></thead>
        <tbody>
          @forelse($boats as $boat)
            <tr>
              <td>{{ $boat->name }}{{ $boat->is_active ? '' : ' (مؤرشف)' }}</td>
              <td>{{ $boat->code }}</td>
              <td>{{ $boat->ownership_type === 'external' ? 'خارجي' : 'داخلي' }}</td>
              <td>{{ $boat->acc_no ?? '—' }}</td>
              <td>{{ number_format($boat->revenue_total, 2) }} ج.م</td>
            </tr>
          @empty
            <tr><td colspan="5" class="hint">لا توجد مراكب مسجلة.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
@endif
</div>
@endsection
