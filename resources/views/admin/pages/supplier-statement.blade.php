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
        <p>الحساب: <span dir="ltr">{{ $account->acc_no }}</span> — {{ $account->name }} | الرصيد المستحق: {{ number_format($statement['closing'], 2) }} {{ $currencyCode ?: 'EGP' }}</p>
      </div>
      <div class="j-actions">
        @if($user->role === 'admin')
          <a class="btn btn-dark" href="{{ route('accounting.suppliers') }}">العودة للموردين</a>
        @elseif($user->role === 'accountant' && $user->permissions->contains(fn ($permission) => $permission->name === 'system.supplier_balances.view' && $permission->guard_name === 'web'))
          <a class="btn btn-dark" href="{{ url('/operation-resources/suppliers/balances') }}">العودة إلى أرصدة الموردين</a>
        @endif
        <a class="btn btn-gold" href="{{ route('accounting.suppliers.statement.export', array_filter([$supplier, 'from' => $from ?: null, 'to' => $to ?: null, 'currency_code' => $currencyCode ?: null])) }}">تصدير إلى Excel</a>
      </div>
    </div>
    <form method="GET" class="grid-2">
      <div class="field"><label for="statement-from">من تاريخ</label><input id="statement-from" type="date" name="from" value="{{ $from }}"></div>
      <div class="field"><label for="statement-to">إلى تاريخ</label><input id="statement-to" type="date" name="to" value="{{ $to }}"></div>
      <div class="field">
        <label for="statement-currency">العملة</label>
        <select id="statement-currency" name="currency_code">
          <option value="">كل العملات</option>
          @foreach($currencies as $currency)
            <option value="{{ $currency->code }}" @selected($currencyCode === $currency->code)>
              {{ $currency->code }} — {{ $currency->name ?? $currency->code }}
            </option>
          @endforeach
        </select>
      </div>
      <div class="j-actions">
        <button class="btn btn-gold" type="submit">تصفية</button>
        <a class="btn btn-dark" href="{{ route('accounting.suppliers.statement', $supplier) }}">مسح التواريخ</a>
      </div>
    </form>
  </div>
  <div class="panel">
    <div class="tbl-wrap">
      <table class="tbl">
        <thead><tr><th>التاريخ</th><th>رقم الحركة</th><th>البيان</th><th>المرجع</th><th>الحجز / الرحلة</th><th>مدين</th><th>دائن</th><th>الرصيد المستحق</th><th>الإجراء</th></tr></thead>
        <tbody>
          <tr><td colspan="4">الرصيد الافتتاحي للفترة</td><td>—</td><td>—</td><td>—</td><td class="num">{{ number_format($statement['opening'], 2) }} {{ $currencyCode ?: 'EGP' }}</td><td>—</td></tr>
          @forelse($rows as $row)
            <tr>
              <td>{{ $row['date'] }}</td>
              <td dir="ltr">{{ $row['movement_no'] }}</td>
              <td>{{ $row['description'] ?: '—' }}</td>
              <td>{{ $row['transaction']->reference_number ?? '—' }}</td>
              <td>
                @if($row['transaction'] && ($row['transaction']->source_operation_id ?? null))
                  <span dir="ltr">{{ $row['transaction']->booking_id ?: $row['transaction']->operation_reference ?: $row['transaction']->source_operation_id }}</span>
                  <br>{{ $row['transaction']->operation_trip_name ?: '—' }}
                  @if($row['transaction']->operation_trip_date)
                    <br><small>{{ $row['transaction']->operation_trip_date }}</small>
                  @endif
                @else
                  —
                @endif
              </td>
              <td class="num">{{ number_format((float) $row['debit'], 2) }}</td>
              <td class="num">{{ number_format((float) $row['credit'], 2) }}</td>
              <td class="num">{{ number_format($row['payable_balance'], 2) }}</td>
              <td>
                @if($row['can_reverse'])
                  @systemPermission('supplier_reversals', 'reverse')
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
            @if($row['transaction'] && !empty($row['transaction']->source_assignment_id))
                <tr class="supplier-cost-snapshot">
                  <td colspan="9">
                    <details>
                      <summary>تفاصيل تكلفة العملية والمورد</summary>
                      <dl class="grid-2">
                        <div><dt>رقم الحجز</dt><dd>{{ $row['transaction']->booking_id ?: $row['transaction']->operation_reference ?: $row['transaction']->source_operation_id }}</dd></div>
                        <div><dt>الرحلة</dt><dd>{{ $row['transaction']->operation_trip_name ?: '—' }}</dd></div>
                        <div><dt>تاريخ الرحلة</dt><dd>{{ $row['transaction']->operation_trip_date ?: '—' }}</dd></div>
                        <div><dt>رقم الإسناد</dt><dd dir="ltr">{{ $row['transaction']->source_assignment_id }}</dd></div>
                        <div><dt>المورد وقت الترحيل</dt><dd>{{ $row['transaction']->supplier_name_snapshot ?: '—' }}</dd></div>
                        <div><dt>المورد المرتبط</dt><dd>{{ ucfirst($row['transaction']->resource_type) }} — {{ $row['transaction']->resource_name_snapshot }} ({{ $row['transaction']->resource_code_snapshot }})</dd></div>
                        <div><dt>الملكية وقت الترحيل</dt><dd>{{ $row['transaction']->resource_ownership_snapshot ?: '—' }}</dd></div>
                        <div><dt>طريقة الاحتساب</dt><dd>{{ $row['transaction']->cost_mode === 'per_participant' ? 'لكل مشارك' : 'ثابتة' }}</dd></div>
                        @if($row['transaction']->cost_mode === 'per_participant')
                          <div><dt>عدد المشاركين</dt><dd>{{ number_format((int) $row['transaction']->participant_count) }}</dd></div>
                        @endif
                        <div><dt>تكلفة الوحدة</dt><dd>{{ number_format((float) $row['transaction']->unit_cost, 2) }} {{ $row['transaction']->currency_code }}</dd></div>
                        <div><dt>إجمالي التكلفة</dt><dd>{{ number_format((float) $row['transaction']->total_cost, 2) }} {{ $row['transaction']->currency_code }}</dd></div>
                        <div><dt>حساب المصروف</dt><dd dir="ltr">{{ $row['transaction']->expense_account_id }}</dd></div>
                        <div><dt>قيد العملية</dt><dd dir="ltr">{{ $row['transaction']->operation_journal_entry_id }}</dd></div>
                      </dl>
                    </details>
                  </td>
                </tr>
            @endif
          @empty
            <tr><td colspan="9" class="empty-state">لا توجد حركات خلال الفترة المحددة.</td></tr>
          @endforelse
          <tr>
            <th colspan="4">إجمالي الفترة / الرصيد الختامي</th>
            <th>—</th>
            <th class="num">{{ number_format($statement['debit'], 2) }}</th>
            <th class="num">{{ number_format($statement['credit'], 2) }}</th>
            <th class="num">{{ number_format($statement['closing'], 2) }}</th>
            <th>{{ $currencyCode ?: 'EGP' }}</th>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="hint">الأرصدة مشتقة من القيود المرحلة فقط. يظهر الرصيد الدائن للمورد كقيمة مستحقة موجبة؛ والسداد أو عكس القيد يُسجل بقيد مرحّل جديد.</p>
  </div>
</div>
@endsection
