@extends('admin.layouts.app')
@section('title')كشف حساب مشتريات الموردين@endsection
@section('page_title')كشف حساب مشتريات الموردين@endsection
@section('content')
<div class="reef-dashboard">
  <div class="panel">
    <div class="panel-head">
      <div>
        <h3>كشف حساب مشتريات الموردين</h3>
        <p>ملخص المشتريات النقدية والآجلة، بما في ذلك مشتريات المخزون الآجلة.</p>
      </div>
    </div>
    <div class="grid-2">
      @php($statementCurrency = ($filters['currency_code'] ?? '') ?: 'EGP')
      <div class="panel"><div class="hint">إجمالي المشتريات</div><strong class="num">{{ number_format($summary['purchase_total'], 2) }} {{ $statementCurrency }}</strong></div>
      <div class="panel"><div class="hint">المشتريات النقدية</div><strong class="num">{{ number_format($summary['cash_total'], 2) }} {{ $statementCurrency }}</strong></div>
      <div class="panel"><div class="hint">المشتريات الآجلة</div><strong class="num">{{ number_format($summary['credit_total'], 2) }} {{ $statementCurrency }}</strong></div>
      <div class="panel"><div class="hint">إجمالي المدفوع</div><strong class="num">{{ number_format($summary['paid_total'], 2) }} {{ $statementCurrency }}</strong></div>
      <div class="panel"><div class="hint">الرصيد المتبقي</div><strong class="num">{{ number_format($summary['remaining_total'], 2) }} {{ $statementCurrency }}</strong></div>
    </div>
  </div>

  <div class="panel">
    <form method="GET" class="grid-2">
      <div class="field">
        <label for="purchase-statement-supplier">المورد</label>
        <select id="purchase-statement-supplier" name="supplier_id">
          <option value="">كل الموردين</option>
          @foreach($suppliers as $supplier)
            <option value="{{ $supplier->id }}" @selected((string) ($filters['supplier_id'] ?? '') === (string) $supplier->id)>{{ $supplier->name }}</option>
          @endforeach
        </select>
      </div>
      <div class="field">
        <label for="purchase-statement-method">طريقة الدفع</label>
        <select id="purchase-statement-method" name="payment_method">
          <option value="">الكل</option>
          <option value="cash" @selected(($filters['payment_method'] ?? '') === 'cash')>نقدي</option>
          <option value="credit" @selected(($filters['payment_method'] ?? '') === 'credit')>آجل</option>
        </select>
      </div>
      <div class="field">
        <label for="purchase-statement-currency">العملة</label>
        <select id="purchase-statement-currency" name="currency_code">
          <option value="">كل العملات</option>
          @foreach($currencies as $currency)
            <option value="{{ $currency->code }}" @selected(($filters['currency_code'] ?? '') === $currency->code)>
              {{ $currency->code }} — {{ $currency->name ?? $currency->code }}
            </option>
          @endforeach
        </select>
      </div>
      <div class="field"><label for="purchase-statement-from">من تاريخ</label><input id="purchase-statement-from" type="date" name="from" value="{{ $filters['from'] ?? '' }}"></div>
      <div class="field"><label for="purchase-statement-to">إلى تاريخ</label><input id="purchase-statement-to" type="date" name="to" value="{{ $filters['to'] ?? '' }}"></div>
      <div class="j-actions">
        <button class="btn btn-gold" type="submit">تصفية</button>
        <a class="btn btn-dark" href="{{ route('accounting.suppliers.purchases.statement') }}">مسح</a>
      </div>
    </form>
  </div>

  <div class="panel">
    <div class="tbl-wrap">
      <table class="tbl">
        <thead>
          <tr><th>التاريخ</th><th>المورد</th><th>النوع</th><th>المرجع</th><th>طريقة الدفع</th><th>الحساب المقابل</th><th>الإجمالي</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th></tr>
        </thead>
        <tbody>
          @forelse($rows as $row)
            <tr>
              <td>{{ $row['date'] }}</td>
              <td>{{ $row['supplier_name'] }}</td>
              <td>{{ $row['source'] }}</td>
              <td dir="ltr">{{ $row['reference'] ?: '—' }}</td>
              <td>{{ $row['payment_method'] === 'credit' ? 'آجل' : 'نقدي' }}</td>
              <td>{{ $row['payment_method'] === 'credit' ? $row['expense_account'] : $row['cash_account'] }}</td>
              <td class="num">{{ number_format($row['purchase_amount'], 2) }} {{ $row['currency_code'] }}</td>
              <td class="num">{{ number_format($row['paid_amount'], 2) }} {{ $row['currency_code'] }}</td>
              <td class="num">{{ number_format($row['remaining_amount'], 2) }} {{ $row['currency_code'] }}</td>
              <td>{{ $row['status'] === 'paid' ? 'مدفوعة' : ($row['status'] === 'partial' ? 'مدفوعة جزئيًا' : 'غير مدفوعة') }}</td>
            </tr>
          @empty
            <tr><td colspan="10" class="empty-state">لا توجد مشتريات تطابق عوامل التصفية.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</div>
@endsection
