@extends('admin.layouts.app')
@section('title')كشف أرصدة الموردين@endsection
@section('page_title')كشف أرصدة الموردين@endsection
@section('content')
<div class="reef-dashboard" dir="rtl" lang="ar">
  @if(session('status'))<div class="alert ok" role="status">{{ session('status') }}</div>@endif
  @if($errors->any())<div class="alert err" role="alert">{{ $errors->first() }}</div>@endif

  <section class="reef-page-intro">
    <div>
      <p class="reef-page-eyebrow">الموردون</p>
      <h2>كشف أرصدة الموردين</h2>
      <p class="reef-page-description">الأرصدة مبنية على القيود المحاسبية المرحلة حتى {{ $asOfDate }}.</p>
    </div>
    @unless($readinessMessage)
      <a class="btn btn-gold"
         href="{{ url('/operation-resources/suppliers/balances/export.xlsx') }}?{{ http_build_query(array_filter(['search' => $search, 'status' => $status, 'from' => $from, 'to' => $to], fn ($value) => $value !== null && $value !== '')) }}">
        تصدير إلى Excel
      </a>
    @endunless
  </section>

  @if($readinessMessage)
    <div class="alert err" role="alert">
      <strong>كشف أرصدة الموردين غير متاح حاليًا.</strong>
      <p>{{ $readinessMessage }}</p>
    </div>
  @else
  <div class="grid-2" aria-label="ملخص الأرصدة">
    @foreach($summary as $key => $value)
      @if(is_scalar($value) || $value === null)
        @php
          $summaryLabels = [
            'supplier_count' => 'عدد الموردين',
            'suppliers_count' => 'عدد الموردين',
            'suppliers' => 'عدد الموردين',
            'total_liabilities' => 'إجمالي المستحقات خلال الفترة',
            'total_payments' => 'إجمالي المدفوعات خلال الفترة',
            'total_payable' => 'إجمالي المستحق للموردين',
            'payable_total' => 'إجمالي المستحق للموردين',
            'payables' => 'إجمالي المستحق للموردين',
            'total_advance' => 'إجمالي أرصدة الموردين المدينة',
            'advance_total' => 'إجمالي أرصدة الموردين المدينة',
            'advances' => 'إجمالي أرصدة الموردين المدينة',
            'settled_count' => 'عدد الحسابات المسددة',
            'settled' => 'عدد الحسابات المسددة',
          ];
          $summaryLabel = $summaryLabels[$key] ?? 'ملخص ' . str_replace(['_', '-'], ' ', (string) $key);
        @endphp
        <div class="panel">
          <div class="panel-body">
            <div class="hint">{{ $summaryLabel }}</div>
            <strong class="num" style="display:block;font-size:1.35rem;margin-top:8px">
              {{ is_numeric($value) ? number_format((float) $value, 2) : ($value ?? '—') }}
            </strong>
          </div>
        </div>
      @endif
    @endforeach
  </div>

  <div class="panel">
    <form method="GET" action="{{ url('/operation-resources/suppliers/balances') }}" class="grid-2">
      <div class="field">
        <label for="supplier-balance-search">بحث باسم المورد أو الحساب</label>
        <input id="supplier-balance-search" type="search" name="search" value="{{ $search }}" maxlength="120">
      </div>
      <div class="field">
        <label for="supplier-balance-status">حالة الرصيد</label>
        <select id="supplier-balance-status" name="status">
          <option value="">كل الحالات</option>
          <option value="payable" @selected($status === 'payable')>مستحق للمورد</option>
          <option value="advance" @selected($status === 'advance')>رصيد مدين / دفعة مقدمة</option>
          <option value="settled" @selected($status === 'settled')>مسدد</option>
        </select>
      </div>
      <div class="field">
        <label for="supplier-balance-from">من تاريخ</label>
        <input id="supplier-balance-from" type="date" name="from" value="{{ $from }}">
      </div>
      <div class="field">
        <label for="supplier-balance-to">إلى تاريخ</label>
        <input id="supplier-balance-to" type="date" name="to" value="{{ $to }}">
      </div>
      <div class="j-actions">
        <button class="btn btn-gold" type="submit">تطبيق التصفية</button>
        <a class="btn btn-dark" href="{{ url('/operation-resources/suppliers/balances') }}">مسح التصفية</a>
      </div>
    </form>
  </div>

  <div class="panel">
    <div class="tbl-wrap">
      <table class="tbl">
        <caption class="sr-only">أرصدة الموردين والحركات خلال الفترة المحددة</caption>
        <thead>
          <tr>
            <th scope="col">المورد</th>
            <th scope="col">الحساب</th>
            <th scope="col">الرصيد الافتتاحي</th>
            <th scope="col">المستحقات خلال الفترة</th>
            <th scope="col">المدفوعات خلال الفترة</th>
            <th scope="col">الرصيد الختامي</th>
            <th scope="col">حالة الرصيد</th>
            <th scope="col">آخر حركة</th>
            <th scope="col">الإجراءات</th>
          </tr>
        </thead>
        <tbody>
          @forelse($rows as $row)
            @php
              $rowStatus = data_get($row, 'status');
              $statusLabels = ['payable' => 'مستحق للمورد', 'advance' => 'رصيد مدين / دفعة مقدمة', 'settled' => 'مسدد'];
            @endphp
            <tr>
              <td>{{ data_get($row, 'supplier_name', '—') }}</td>
              <td>
                <span dir="ltr">{{ data_get($row, 'account_no', '—') }}</span>
                @if(data_get($row, 'account_name'))
                  <span>— {{ data_get($row, 'account_name') }}</span>
                @endif
              </td>
              <td class="num">{{ number_format((float) data_get($row, 'opening_balance', 0), 2) }}</td>
              <td class="num">{{ number_format((float) data_get($row, 'liabilities', 0), 2) }}</td>
              <td class="num">{{ number_format((float) data_get($row, 'payments', 0), 2) }}</td>
              <td class="num">{{ number_format((float) data_get($row, 'closing_balance', 0), 2) }}</td>
              <td>{{ $statusLabels[$rowStatus] ?? '—' }}</td>
              <td>{{ data_get($row, 'last_transaction_date') ?: '—' }}</td>
              <td>
                <a class="btn btn-dark btn-sm"
                   href="{{ route('accounting.suppliers.statement', ['supplier' => data_get($row, 'supplier_id'), 'from' => $from ?: null, 'to' => $to ?: null]) }}">
                  كشف الحساب
                </a>
              </td>
            </tr>
          @empty
            <tr><td colspan="9" class="empty-state">لا توجد أرصدة موردين تطابق عوامل التصفية.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @if(method_exists($rows, 'links'))
      <nav aria-label="صفحات أرصدة الموردين" style="margin-top:16px">
        {{ $rows->withQueryString()->links() }}
      </nav>
    @endif
  </div>
  @endif
</div>
@endsection
