@extends('admin.layouts.app')
@section('title'){{ __('تقرير الرحلات والفنادق') }}@endsection
@section('page_title'){{ __('تقرير الرحلات والفنادق') }}@endsection

@section('content')
<div class="reef-dashboard trip-hotel-reports">
  @php
    $reportStatusLabels = [
      'pending' => __('قيد الانتظار'),
      'confirmed' => __('مؤكد'),
      'paid' => __('مدفوع'),
      'refunded' => __('مسترد'),
      'cancelled' => __('ملغى'),
      'unknown' => __('غير معروف'),
    ];
    $selectedStatusKey = strtolower(trim((string) ($selectedStatus ?? '')));
    $selectedStatusLabel = $reportStatusLabels[$selectedStatusKey] ?? (
      $selectedStatusKey === '' ? __('غير معروف') : trim((string) $selectedStatus)
    );
  @endphp

  <header class="report-intro">
    <div>
      <p class="report-eyebrow">{{ __('التقارير التشغيلية') }}</p>
      <h2>{{ __('تقرير الرحلات والفنادق') }}</h2>
      <p class="report-description">{{ __('ملخص الحجوزات والركاب حسب فترة تاريخ الرحلة.') }}</p>
    </div>
  </header>

  <section class="panel report-filter" aria-labelledby="report-filter-title">
    <div class="panel-head">
      <h3 id="report-filter-title">{{ __('الفترة') }}</h3>
    </div>
    <form method="GET" action="{{ route('accounting.trip-hotel-reports') }}" class="report-filter-form">
      <div class="report-date-field">
        <label for="report-from">{{ __('من تاريخ') }}</label>
        <input id="report-from" name="from" type="date" value="{{ $from }}" autocomplete="off">
      </div>
      <div class="report-date-field">
        <label for="report-to">{{ __('إلى تاريخ') }}</label>
        <input id="report-to" name="to" type="date" value="{{ $to }}" autocomplete="off">
      </div>
      <button class="btn btn-teal report-filter-button" type="submit">{{ __('تطبيق التصفية') }}</button>
    </form>
  </section>

  <section class="report-summary" aria-label="{{ __('ملخص الحجوزات') }}">
    <article class="report-summary-card">
      <span class="report-card-icon" aria-hidden="true">🧾</span>
      <div><p>{{ __('إجمالي الحجوزات') }}</p><strong>{{ number_format((int) data_get($summary, 'bookings', 0)) }}</strong></div>
    </article>
    <article class="report-summary-card">
      <span class="report-card-icon" aria-hidden="true">👥</span>
      <div><p>{{ __('إجمالي الركاب') }}</p><strong>{{ number_format((int) data_get($summary, 'passengers', 0)) }}</strong></div>
    </article>
    <article class="report-summary-card">
      <span class="report-card-icon" aria-hidden="true">🧭</span>
      <div><p>{{ __('الرحلات التي لديها حجوزات') }}</p><strong>{{ number_format((int) data_get($summary, 'trips', 0)) }}</strong></div>
    </article>
    <article class="report-summary-card">
      <span class="report-card-icon" aria-hidden="true">🏨</span>
      <div><p>{{ __('الفنادق التي لديها حجوزات') }}</p><strong>{{ number_format((int) data_get($summary, 'hotels', 0)) }}</strong></div>
    </article>
    <article class="report-summary-card report-summary-card-muted">
      <span class="report-card-icon" aria-hidden="true">🔖</span>
      <div><p>{{ __('حجوزات بدون فندق') }}</p><strong>{{ number_format((int) data_get($summary, 'unassigned_bookings', 0)) }}</strong></div>
    </article>
    <article class="report-summary-card">
      <span class="report-card-icon" aria-hidden="true">💰</span>
      <div><p>{{ __('إجمالي الإيرادات') }}</p><strong>{{ number_format((float) ($revenueTotal ?? 0), 2) }}</strong></div>
    </article>
  </section>

  <div class="report-tables">
    <section class="panel report-table-panel" aria-labelledby="trip-reports-title">
      <div class="panel-head">
        <h3 id="trip-reports-title">{{ __('الحجوزات حسب الرحلة') }}</h3>
      </div>
      <div class="tbl-wrap">
        <table class="tbl report-table">
          <thead>
            <tr>
              <th scope="col">{{ __('اسم الرحلة') }}</th>
              <th scope="col" class="report-number">{{ __('الحجوزات') }}</th>
              <th scope="col" class="report-number">{{ __('الركاب') }}</th>
              <th scope="col" class="report-number">{{ __('الإيرادات') }}</th>
            </tr>
          </thead>
          <tbody>
            @forelse($tripReports as $row)
              @php
                $tripRevenueRow = collect($tripRevenueReports ?? [])
                  ->firstWhere('trip_id', (int) data_get($row, 'trip_id'));
              @endphp
              <tr>
                <td>{{ data_get($row, 'trip_name') }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'bookings', 0)) }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'passengers', 0)) }}</td>
                <td class="report-number">{{ number_format((float) data_get($tripRevenueRow, 'revenue', 0), 2) }}</td>
              </tr>
            @empty
              <tr><td class="report-empty" colspan="4">{{ __('لا توجد رحلات ضمن الفترة المحددة.') }}</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    <section class="panel report-table-panel" aria-labelledby="hotel-reports-title">
      <div class="panel-head">
        <h3 id="hotel-reports-title">{{ __('الحجوزات حسب الفندق') }}</h3>
      </div>
      <div class="tbl-wrap">
        <table class="tbl report-table">
          <thead>
            <tr>
              <th scope="col">{{ __('اسم الفندق') }}</th>
              <th scope="col" class="report-number">{{ __('الحجوزات') }}</th>
              <th scope="col" class="report-number">{{ __('الركاب') }}</th>
              <th scope="col" class="report-number">{{ __('الإيرادات') }}</th>
            </tr>
          </thead>
          <tbody>
            @forelse($hotelReports as $row)
              @php
                $hotelRevenueRow = collect($hotelRevenueReports ?? [])
                  ->first(function ($revenueRow) use ($row): bool {
                    $hotelId = data_get($row, 'hotel_id');
                    $hotelName = data_get($row, 'hotel_name');
                    return $hotelId !== null
                      ? (int) data_get($revenueRow, 'hotel_id') === (int) $hotelId
                      : (string) data_get($revenueRow, 'hotel_name') === (string) $hotelName;
                  });
              @endphp
              <tr>
                <td>{{ data_get($row, 'hotel_name') }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'bookings', 0)) }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'passengers', 0)) }}</td>
                <td class="report-number">{{ number_format((float) data_get($hotelRevenueRow, 'revenue', 0), 2) }}</td>
              </tr>
            @empty
              <tr><td class="report-empty" colspan="4">{{ __('لا توجد فنادق ضمن الفترة المحددة.') }}</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    <section class="panel report-table-panel report-company-panel" aria-labelledby="company-reports-title">
      <div class="panel-head">
        <h3 id="company-reports-title">{{ __('الحجوزات والإيرادات حسب الشركة') }}</h3>
      </div>
      <div class="tbl-wrap">
        <table class="tbl report-table">
          <thead>
            <tr>
              <th scope="col">{{ __('اسم الشركة') }}</th>
              <th scope="col" class="report-number">{{ __('الحجوزات') }}</th>
              <th scope="col" class="report-number">{{ __('الركاب') }}</th>
              <th scope="col" class="report-number">{{ __('الإيرادات') }}</th>
            </tr>
          </thead>
          <tbody>
            @forelse($companyReports as $row)
              <tr>
                <td>{{ data_get($row, 'company_name') }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'bookings', 0)) }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'passengers', 0)) }}</td>
                <td class="report-number">{{ number_format((float) data_get($row, 'revenue', 0), 2) }}</td>
              </tr>
            @empty
              <tr><td class="report-empty" colspan="4">{{ __('لا توجد شركات ضمن الفترة المحددة.') }}</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    <section class="panel report-table-panel report-status-panel" aria-labelledby="status-reports-title">
      <div class="panel-head">
        <h3 id="status-reports-title">{{ __('الحجوزات حسب الحالة') }}</h3>
      </div>
      <div class="tbl-wrap">
        <table class="tbl report-table">
          <thead>
            <tr>
              <th scope="col">{{ __('الحالة') }}</th>
              <th scope="col" class="report-number">{{ __('الحجوزات') }}</th>
              <th scope="col" class="report-number">{{ __('الركاب') }}</th>
            </tr>
          </thead>
          <tbody>
            @forelse($statusReports as $row)
              @php
                $rawStatus = (string) data_get($row, 'status', '');
                $statusKey = strtolower(trim($rawStatus));
                $statusKey = $statusKey === '' ? 'unknown' : $statusKey;
                $statusLabel = $reportStatusLabels[$statusKey] ?? trim($rawStatus);
                $statusFilter = $statusKey === 'unknown' ? 'unknown' : $rawStatus;
                $isSelectedStatus = filled($selectedStatus ?? null) && $selectedStatusKey === $statusKey;
              @endphp
              <tr>
                <td>
                  <a
                    class="report-status-link{{ $isSelectedStatus ? ' is-selected' : '' }}"
                    href="{{ route('accounting.trip-hotel-reports', ['from' => $from, 'to' => $to, 'status' => $statusFilter]) }}"
                    aria-label="{{ __('عرض حجوزات الحالة: :status', ['status' => $statusLabel]) }}"
                    @if($isSelectedStatus) aria-current="page" @endif
                  >{{ $statusLabel }}</a>
                </td>
                <td class="report-number">{{ number_format((int) data_get($row, 'bookings', 0)) }}</td>
                <td class="report-number">{{ number_format((int) data_get($row, 'passengers', 0)) }}</td>
              </tr>
            @empty
              <tr><td class="report-empty" colspan="3">{{ __('لا توجد حالات حجز ضمن الفترة المحددة.') }}</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    @if(filled($selectedStatus ?? null) && isset($bookingDetails) && is_object($bookingDetails) && method_exists($bookingDetails, 'links'))
      <section class="panel report-table-panel report-detail-panel" aria-labelledby="booking-details-title">
        <div class="panel-head">
          <div>
            <h3 id="booking-details-title">{{ __('تفاصيل الحجوزات') }}</h3>
            <p class="report-detail-status">{{ __('الحالة المحددة: :status', ['status' => $selectedStatusLabel]) }}</p>
          </div>
        </div>
        <div class="tbl-wrap report-detail-wrap" role="region" aria-label="{{ __('جدول تفاصيل الحجوزات قابل للتمرير أفقيًا') }}" tabindex="0">
          <table class="tbl report-table report-detail-table">
            <thead>
              <tr>
                <th scope="col">{{ __('مرجع الحجز') }}</th>
                <th scope="col">{{ __('اسم الرحلة') }}</th>
                <th scope="col">{{ __('اسم الفندق') }}</th>
                <th scope="col">{{ __('تاريخ الرحلة') }}</th>
                <th scope="col" class="report-number">{{ __('البالغون') }}</th>
                <th scope="col" class="report-number">{{ __('الأطفال') }}</th>
                <th scope="col" class="report-number">{{ __('الرضع') }}</th>
                <th scope="col">{{ __('الحالة') }}</th>
              </tr>
            </thead>
            <tbody>
              @forelse($bookingDetails as $detail)
                @php
                  $detailStatusText = (string) data_get($detail, 'booking_status', '');
                  $detailStatusKey = strtolower(trim($detailStatusText));
                  $detailStatusKey = $detailStatusKey === '' ? 'unknown' : $detailStatusKey;
                  $detailStatusLabel = $reportStatusLabels[$detailStatusKey] ?? trim($detailStatusText);
                  $detailHotel = data_get($detail, 'hotel_name');
                @endphp
                <tr>
                  <td>{{ data_get($detail, 'booking_id') }}</td>
                  <td>{{ data_get($detail, 'trip_name') }}</td>
                  <td>{{ filled($detailHotel) ? $detailHotel : '—' }}</td>
                  <td>{{ data_get($detail, 'trip_date') }}</td>
                  <td class="report-number">{{ number_format((int) data_get($detail, 'adults', 0)) }}</td>
                  <td class="report-number">{{ number_format((int) data_get($detail, 'children', 0)) }}</td>
                  <td class="report-number">{{ number_format((int) data_get($detail, 'infants', 0)) }}</td>
                  <td>{{ $detailStatusLabel }}</td>
                </tr>
              @empty
                <tr><td class="report-empty" colspan="8">{{ __('لا توجد حجوزات لهذه الحالة ضمن الفترة المحددة.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <nav class="report-pagination" aria-label="{{ __('روابط صفحات الحجوزات') }}">
          {{ $bookingDetails->appends(request()->except('page'))->links() }}
        </nav>
      </section>
    @endif
  </div>
</div>

<style>
  .trip-hotel-reports{--report-ink:#1d2939;--report-muted:#667085;--report-border:#e8edf3}
  .trip-hotel-reports .report-intro{display:flex;justify-content:space-between;align-items:flex-start;margin:0 0 20px}
  .trip-hotel-reports .report-eyebrow{margin:0 0 5px;color:#a47719;font-size:12px;font-weight:800}
  .trip-hotel-reports .report-intro h2{margin:0;color:var(--report-ink);font-size:23px;line-height:1.35}
  .trip-hotel-reports .report-description{margin:7px 0 0;color:var(--report-muted);font-size:14px}
  .trip-hotel-reports .report-filter{margin-bottom:18px}
  .trip-hotel-reports .report-filter .panel-head h3,.trip-hotel-reports .report-table-panel .panel-head h3{margin:0;color:var(--report-ink);font-size:15px}
  .trip-hotel-reports .report-filter-form{display:flex;align-items:flex-end;gap:14px;flex-wrap:wrap;padding:16px 20px 20px}
  .trip-hotel-reports .report-date-field{display:grid;gap:7px;min-width:190px}
  .trip-hotel-reports .report-date-field label{color:#475467;font-size:13px;font-weight:700}
  .trip-hotel-reports .report-date-field input{min-height:42px;padding:8px 11px;border:1px solid #d0d5dd;border-radius:9px;background:#fff;color:var(--report-ink);font:inherit}
  .trip-hotel-reports .report-date-field input:focus{border-color:#0f766e;outline:3px solid rgba(15,118,110,.14)}
  .trip-hotel-reports .report-filter-button{min-height:42px}
  .trip-hotel-reports .report-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:13px;margin:0 0 18px}
  .trip-hotel-reports .report-summary-card{display:flex;align-items:center;gap:13px;min-width:0;padding:16px;border:1px solid var(--report-border);border-radius:13px;background:linear-gradient(145deg,#fff,#fbfcfe);box-shadow:0 3px 12px rgba(16,24,40,.035)}
  .trip-hotel-reports .report-card-icon{display:grid;place-items:center;width:40px;height:40px;flex:0 0 40px;border-radius:12px;background:#f2f6f7;font-size:19px}
  .trip-hotel-reports .report-summary-card p{margin:0 0 5px;color:var(--report-muted);font-size:12px;font-weight:700;line-height:1.5}
  .trip-hotel-reports .report-summary-card strong{color:var(--report-ink);font-size:23px;font-variant-numeric:tabular-nums;line-height:1.2}
  .trip-hotel-reports .report-summary-card-muted{background:linear-gradient(145deg,#fff,#fffdf8)}
  .trip-hotel-reports .report-summary-card-muted .report-card-icon{background:#fff7e5}
  .trip-hotel-reports .report-tables{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
  .trip-hotel-reports .report-table-panel{min-width:0;overflow:hidden}
  .trip-hotel-reports .report-status-panel{grid-column:1 / -1}
  .trip-hotel-reports .report-detail-panel{grid-column:1 / -1}
  .trip-hotel-reports .report-table{min-width:440px}
  .trip-hotel-reports .report-detail-table{min-width:1000px}
  .trip-hotel-reports .report-table th,.trip-hotel-reports .report-table td{padding:12px 16px}
  .trip-hotel-reports .report-number{width:120px;text-align:end;font-variant-numeric:tabular-nums;white-space:nowrap}
  .trip-hotel-reports .report-empty{text-align:center;color:#667085;padding:25px 16px!important}
  .trip-hotel-reports .report-status-link{display:inline-flex;align-items:center;min-height:32px;padding:4px 9px;border-radius:7px;color:#0f766e;text-decoration:underline;text-underline-offset:3px}
  .trip-hotel-reports .report-status-link:hover,.trip-hotel-reports .report-status-link:focus-visible{background:#edf8f6;color:#115e59}
  .trip-hotel-reports .report-status-link:focus-visible{outline:3px solid rgba(15,118,110,.25);outline-offset:2px}
  .trip-hotel-reports .report-status-link.is-selected{background:#e8f4f2;color:#115e59;font-weight:800;text-decoration:none}
  .trip-hotel-reports .report-detail-status{margin:5px 0 0;color:var(--report-muted);font-size:13px}
  .trip-hotel-reports .report-pagination{padding:14px 16px}
  .trip-hotel-reports .report-detail-wrap:focus-visible{outline:3px solid rgba(15,118,110,.25);outline-offset:-3px}
  @media(max-width:850px){.trip-hotel-reports .report-tables{grid-template-columns:minmax(0,1fr)}.trip-hotel-reports .report-status-panel{grid-column:auto}}
  @media(max-width:600px){.trip-hotel-reports .report-intro h2{font-size:20px}.trip-hotel-reports .report-filter-form{align-items:stretch;padding:14px}.trip-hotel-reports .report-date-field{min-width:100%;width:100%}.trip-hotel-reports .report-filter-button{width:100%}.trip-hotel-reports .report-summary{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.trip-hotel-reports .report-summary-card{gap:9px;padding:12px}.trip-hotel-reports .report-card-icon{width:34px;height:34px;flex-basis:34px;font-size:16px}.trip-hotel-reports .report-summary-card p{font-size:11px}.trip-hotel-reports .report-summary-card strong{font-size:20px}}
</style>
@endsection
