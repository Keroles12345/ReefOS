@extends('admin.layouts.app')
@section('title')إيرادات السيارات والأتوبيسات@endsection
@section('page_title')إيرادات السيارات والأتوبيسات@endsection
@section('content')
<div class="reef-dashboard">
<style>
  .reef-dashboard .vehicle-revenue-panel{background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;padding:16px;margin-top:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
  .reef-dashboard .vehicle-revenue-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));gap:12px;align-items:end}
  .reef-dashboard .vehicle-revenue-filters label{display:grid;gap:6px;font-size:13px;font-weight:600;color:#45586b}
  .reef-dashboard .vehicle-revenue-input{width:100%;padding:10px 12px;border:1px solid #d5dee6;border-radius:10px;background:#fff;color:var(--reef-ink)}
  .reef-dashboard .vehicle-revenue-submit{min-height:40px;border:0;border-radius:10px;background:linear-gradient(100deg,var(--reef-teal),var(--reef-cyan));color:#fff;padding:11px 16px;font-weight:700;cursor:pointer}
  .reef-dashboard .vehicle-revenue-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:14px;margin:18px 0}
  .reef-dashboard .vehicle-revenue-card{background:var(--reef-surface);border:1px solid var(--reef-line);border-radius:16px;padding:16px;box-shadow:0 6px 20px rgba(16,36,54,.06)}
  .reef-dashboard .vehicle-revenue-label{color:var(--reef-muted);font-size:13px;margin-bottom:8px}
  .reef-dashboard .vehicle-revenue-value{font-size:22px;font-weight:700;color:var(--reef-ink);font-variant-numeric:tabular-nums}
  .reef-dashboard .vehicle-revenue-scroll{max-width:100%;overflow-x:auto;border-radius:0 0 15px 15px}
  .reef-dashboard .vehicle-revenue-table{width:100%;border-collapse:collapse;color:var(--reef-ink)}
  .reef-dashboard .vehicle-revenue-table th,.reef-dashboard .vehicle-revenue-table td{padding:10px;border-bottom:1px solid var(--reef-line);text-align:start;white-space:nowrap}
  .reef-dashboard .vehicle-revenue-table th{background:#f1f5f8;color:#526579;font-size:12px}
  .reef-dashboard :is(.vehicle-revenue-input,.vehicle-revenue-submit):focus-visible{outline:3px solid rgba(8,168,183,.32);outline-offset:2px}
</style>

<header class="reef-page-intro">
  <div>
    <p class="reef-page-eyebrow">تقارير الإيرادات</p>
    <h2>إيرادات السيارات والأتوبيسات</h2>
    <p class="reef-page-description">إيرادات السيارات والأتوبيسات محسوبة من الجانب الدائن لحساب إيراد كل مركبة في القيود المرحلة. التحصيل النقدي أو المبالغ الموجودة بعهدة الموظفين تظهر في حساباتها المنفصلة، وليست إيرادًا للصندوق.</p>
  </div>
</header>

<div class="vehicle-revenue-panel">
  <form class="vehicle-revenue-filters" method="GET" action="{{ route('vehicle-revenues.index') }}">
    <label>نوع الملكية
      <select class="vehicle-revenue-input" name="ownership_type" id="vehicle-ownership-filter">
        <option value="">كل السيارات والأتوبيسات</option>
        <option value="internal" @selected(($filters['ownership_type'] ?? '') === 'internal')>داخلي</option>
        <option value="external" @selected(($filters['ownership_type'] ?? '') === 'external')>خارجي</option>
      </select>
    </label>
    <label>السيارة / الأتوبيس
      <select class="vehicle-revenue-input" name="vehicle_id" id="vehicle-resource-filter">
        <option value="">كل السيارات والأتوبيسات</option>
        @foreach($vehicleOptions as $vehicle)
          <option value="{{ $vehicle->id }}" data-ownership="{{ $vehicle->ownership_type }}" @selected((string) ($filters['vehicle_id'] ?? '') === (string) $vehicle->id)>{{ $vehicle->name }} · {{ $vehicle->code }}{{ $vehicle->status !== 'active' ? ' (مؤرشفة)' : '' }}</option>
        @endforeach
      </select>
    </label>
    <label>من تاريخ
      <input class="vehicle-revenue-input" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
    </label>
    <label>إلى تاريخ
      <input class="vehicle-revenue-input" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
    </label>
    <button class="vehicle-revenue-submit" type="submit">عرض الإيرادات</button>
  </form>
</div>

<script>
(() => {
  const ownershipFilter = document.getElementById('vehicle-ownership-filter');
  const vehicleFilter = document.getElementById('vehicle-resource-filter');
  const filterVehicles = () => {
    [...vehicleFilter.options].forEach(option => {
      if (!option.value) return;
      option.hidden = ownershipFilter.value !== '' && option.dataset.ownership !== ownershipFilter.value;
    });
    const selected = vehicleFilter.selectedOptions[0];
    if (selected?.hidden) vehicleFilter.value = '';
  };
  ownershipFilter.addEventListener('change', filterVehicles);
  filterVehicles();
})();
</script>

<div class="vehicle-revenue-grid">
  <div class="vehicle-revenue-card">
    <div class="vehicle-revenue-label">إجمالي إيرادات السيارات والأتوبيسات في الفترة</div>
    <div class="vehicle-revenue-value">{{ number_format($periodTotal, 2) }} ج.م</div>
  </div>
  @if($selectedVehicle)
    <div class="vehicle-revenue-card">
      <div class="vehicle-revenue-label">إيراد {{ $selectedVehicle->name }}</div>
      <div class="vehicle-revenue-value">{{ number_format($revenueTotal, 2) }} ج.م</div>
    </div>
  @endif
</div>

@if($selectedVehicle)
  <div class="vehicle-revenue-panel">
    <h3 style="margin:0 0 14px">تفاصيل إيراد {{ $selectedVehicle->name }}</h3>
    <div class="vehicle-revenue-scroll">
      <table class="vehicle-revenue-table">
        <thead><tr><th>التاريخ</th><th>رقم الحجز</th><th>رقم الحركة</th><th>البيان</th><th>الإيراد</th></tr></thead>
        <tbody id="vehicle-revenue-rows">
          @if($entries->isEmpty())
            <tr><td colspan="5" class="hint">لا توجد إيرادات مرحلة لهذه المركبة في الفترة المحددة.</td></tr>
          @else
            @include('admin.pages.partials.vehicle-revenue-rows', ['entries' => $entries])
          @endif
        </tbody>
      </table>
    </div>
    @if($entries instanceof \Illuminate\Contracts\Pagination\Paginator)
      <div
        class="infinite-scroll audit-load-more revenue-infinite-scroll"
        data-infinite-scroll
        data-rows="#vehicle-revenue-rows"
        data-summary="#vehicle-revenue-summary"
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
        <p class="audit-pagination-summary" id="vehicle-revenue-summary">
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
  <div class="vehicle-revenue-panel">
    <h3 style="margin:0 0 14px">إيرادات السيارات والأتوبيسات</h3>
    <div class="vehicle-revenue-scroll">
      <table class="vehicle-revenue-table">
        <thead><tr><th>السيارة / الأتوبيس</th><th>الكود</th><th>النوع</th><th>نوع الملكية</th><th>حساب الإيراد</th><th>إيراد الفترة</th></tr></thead>
        <tbody>
          @forelse($vehicles as $vehicle)
            <tr>
              <td>{{ $vehicle->name }}{{ $vehicle->status !== 'active' ? ' (مؤرشفة)' : '' }}</td>
              <td>{{ $vehicle->code }}</td>
              <td>{{ $vehicle->vehicle_type_name ?? '—' }}</td>
              <td>{{ $vehicle->ownership_type === 'external' ? 'خارجي' : 'داخلي' }}</td>
              <td>{{ $vehicle->acc_no ?? '—' }}</td>
              <td>{{ number_format($vehicle->revenue_total, 2) }} ج.م</td>
            </tr>
          @empty
            <tr><td colspan="6" class="hint">لا توجد سيارات أو أتوبيسات مسجلة.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
@endif
</div>
@endsection
