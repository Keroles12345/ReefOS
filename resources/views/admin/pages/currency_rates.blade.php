@extends('admin.layouts.app')
@section('title')أسعار صرف العملات@endsection
@section('page_title')أسعار صرف العملات@endsection
@section('content')

<div class="reef-dashboard">
  @if(session('status'))<div class="alert ok">{{ session('status') }}</div>@endif

  <div class="panel">
    <div class="panel-head">
      <h3>سعر الصرف بالجنيه المصري</h3>
      @systemPermission('currency_rates', 'update')
      <button class="btn btn-gold" type="submit" form="currency-rates-form">حفظ أسعار الصرف</button>
      @endsystemPermission
    </div>
    <div class="panel-body hint">
      أدخل مقابل واحد من كل عملة بالجنيه المصري. مثال: إذا كان الدولار يساوي 50 جنيهًا، أدخل 50 للدولار.
    </div>

    <form id="currency-rates-form" method="POST" action="{{ route('accounting.currency-rates.update') }}">
      @csrf
      @method('PUT')
      <div class="panel-body">
        @if($errors->any())<div class="alert err">{{ $errors->first() }}</div>@endif
        <div class="grid-2">
          @foreach($currencies as $currency)
            @php($formattedRate = rtrim(rtrim(number_format((float) $currency->effective_exchange_rate, 6, '.', ''), '0'), '.'))
            <div class="field">
              <label for="currency-rate-{{ $currency->id }}">
                {{ $currency->name }} ({{ $currency->code }})
              </label>
              <input
                id="currency-rate-{{ $currency->id }}"
                type="number"
                name="rates[{{ $currency->id }}]"
                min="0.000001"
                max="999999999.999999"
                step="0.000001"
                value="{{ old('rates.'.$currency->id, $formattedRate) }}"
                {{ $currency->code === 'EGP' ? 'readonly' : '' }}
                required
              >
              @if($currency->code === 'EGP')
                <small class="hint">العملة الأساسية، وسعرها ثابت عند 1 جنيه.</small>
              @else
                <small class="hint">مقابل 1 {{ $currency->code }} بالجنيه المصري.</small>
              @endif
            </div>
          @endforeach
        </div>
      </div>
    </form>
  </div>
</div>
@endsection
