@extends('admin.layouts.app')
@section('title')كشف حساب المورد@endsection
@section('page_title')كشف حساب المورد@endsection
@section('content')
<div class="reef-dashboard">
  @if(session('status'))<div class="alert ok">{{ session('status') }}</div>@endif
  <div class="panel">
    <div class="panel-head">
      <div>
        <h3>{{ $supplier->name }}</h3>
        <p>الحساب: <span dir="ltr">{{ $account->acc_no }}</span> — {{ $account->name }} | الرصيد المستحق: {{ number_format($statement['closing'], 2) }} EGP</p>
      </div>
      <div class="j-actions">
        <a class="btn btn-dark" href="{{ route('accounting.suppliers') }}">العودة للموردين</a>
        <a class="btn btn-gold" href="{{ route('accounting.suppliers.statement.export', array_filter([$supplier, 'from' => $from ?: null, 'to' => $to ?: null])) }}">تصدير إلى Excel</a>
      </div>
    </div>
    <form method="GET" class="grid-2">
      <div class="field"><label for="statement-from">من تاريخ</label><input id="statement-from" type="date" name="from" value="{{ $from }}"></div>
      <div class="field"><label for="statement-to">إلى تاريخ</label><input id="statement-to" type="date" name="to" value="{{ $to }}"></div>
      <div class="j-actions">
        <button class="btn btn-gold" type="submit">تصفية</button>
        <a class="btn btn-dark" href="{{ route('accounting.suppliers.statement', $supplier) }}">مسح التواريخ</a>
      </div>
    </form>
  </div>
  <div class="panel">
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>التاريخ</th><th>رقم الحركة</th><th>البيان</th><th>المرجع</th><th>مدين</th><th>دائن</th><th>الرصيد المستحق</th><th>الإجراء</th></tr></thead>
        <tbody>
          <tr><td colspan="4">الرصيد الافتتاحي للفترة</td><td>—</td><td>—</td><td class="num">{{ number_format($statement['opening'], 2) }}</td><td>—</td></tr>
          @forelse($rows as $row)
            <tr>
              <td>{{ $row['date'] }}</td>
              <td dir="ltr">{{ $row['movement_no'] }}</td>
              <td>{{ $row['description'] ?: '—' }}</td>
              <td>{{ $row['transaction']->reference_number ?? '—' }}</td>
              <td class="num">{{ number_format((float) $row['debit'], 2) }}</td>
              <td class="num">{{ number_format((float) $row['credit'], 2) }}</td>
              <td class="num">{{ number_format($row['payable_balance'], 2) }}</td>
              <td>
                @if($row['can_reverse'])
                  @systemPermission('supplier_transactions', 'update')
                  <form method="POST" action="{{ route('accounting.suppliers.transactions.reverse', [$supplier, $row['transaction']->id]) }}" onsubmit="return confirm('سيتم إنشاء قيد عكسي جديد دون تعديل القيد الأصلي. هل تريد المتابعة؟')">
                    @csrf
                    <input type="date" name="transaction_date" value="{{ now()->toDateString() }}" required aria-label="تاريخ العكس">
                    <input type="text" name="notes" maxlength="500" placeholder="سبب العكس" required>
                    <input type="hidden" name="request_key" value="{{ $row['reverse_request_key'] }}">
                    <button class="btn btn-red btn-sm" type="submit">عكس</button>
                  </form>
                  @endsystemPermission
                @else
                  —
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="8" class="empty-state">لا توجد حركات خلال الفترة المحددة.</td></tr>
          @endforelse
          <tr>
            <th colspan="4">إجمالي الفترة / الرصيد الختامي</th>
            <th class="num">{{ number_format($statement['debit'], 2) }}</th>
            <th class="num">{{ number_format($statement['credit'], 2) }}</th>
            <th class="num">{{ number_format($statement['closing'], 2) }}</th>
            <th>EGP</th>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="hint">الأرصدة مشتقة من القيود المرحلة فقط. يظهر الرصيد الدائن للمورد كقيمة مستحقة موجبة؛ والسداد أو عكس القيد يُسجل بقيد مرحّل جديد.</p>
  </div>
</div>
@endsection
