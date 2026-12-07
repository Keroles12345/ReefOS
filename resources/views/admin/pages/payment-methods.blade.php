@extends('admin.layouts.app')
@section('title')طرق الدفع والحسابات@endsection
@section('page_title')طرق الدفع والحسابات@endsection
@section('content')
@php
    $paymentMethods = $paymentMethods ?? [];
    $currencies = $currencies ?? collect();
    $accounts = $accounts ?? collect();
    $paymentAccountsByCurrency = $paymentAccountsByCurrency ?? collect();
    $savedMappings = old('mappings', $mappings ?? []);
    $settings = $settings ?? [];
    $mappingIndex = 0;
    $methodValue = function ($method) {
        return (string) data_get($method, 'value', data_get($method, 'code', is_scalar($method) ? $method : ''));
    };
    $methodLabel = function ($method) use ($methodValue) {
        return (string) data_get($method, 'label', data_get($method, 'name', $methodValue($method)));
    };
    $accountCurrencyLabel = function ($account) use ($currencies) {
        $currencyId = data_get($account, 'currency_id');
        if ($currencyId === null || $currencyId === '') return 'EGP';
        foreach ($currencies as $currency) {
            if ((string) data_get($currency, 'id') === (string) $currencyId) {
                return (string) data_get($currency, 'code', data_get($currency, 'name', ''));
            }
        }
        return '—';
    };
    $egpAccounts = collect($accounts)->filter(function ($account) use ($currencies) {
        $accountCurrencyId = data_get($account, 'currency_id');
        if ($accountCurrencyId === null || $accountCurrencyId === '') return true;
        foreach ($currencies as $currency) {
            if (strtoupper((string) data_get($currency, 'code')) === 'EGP'
                && (string) data_get($currency, 'id') === (string) $accountCurrencyId) return true;
        }
        return false;
    });
    $findMapping = function ($method, $currencyId) use ($savedMappings) {
        foreach ($savedMappings as $mapping) {
            if ((string) data_get($mapping, 'payment_method') === (string) $method
                && (string) data_get($mapping, 'currency_id') === (string) $currencyId) {
                return $mapping;
            }
        }
        return [];
    };
@endphp
<div class="reef-dashboard">
    @if(session('status'))<div class="alert ok" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert err" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

    <div class="panel">
        <div class="panel-head">
            <h3>إعداد طرق الدفع والعملات</h3>
            @if($canUpdatePaymentMethods)
            <button class="btn btn-gold" type="submit" form="payment-methods-form">حفظ الإعدادات</button>
            @else
            <p class="hint" role="status">صلاحية عرض فقط؛ اطلب من Super Admin منح صلاحية التعديل للحفظ.</p>
            @endif
        </div>
        <div class="panel-body hint">
            اربط كل طريقة دفع بحساب أصل نشط مطابق لعملة التحصيل. لا تجمع مبالغ بعملات مختلفة؛ لكل طريقة وعملة حساب مستقل.
        </div>
        <form id="payment-methods-form" method="POST" action="{{ route('accounting.payment-methods.update') }}">
            @csrf
            @method('PUT')
            <div class="panel-body">
                <h4>حسابات التحصيل حسب طريقة الدفع والعملة</h4>
                @forelse($paymentMethods as $method)
                    @php
                        $currentMethod = $methodValue($method);
                    @endphp
                    @foreach($currencies as $currency)
                        @php
                            $currentCurrencyId = data_get($currency, 'id');
                            $existingMapping = $findMapping($currentMethod, $currentCurrencyId);
                            $mappingFieldIndex = $mappingIndex++;
                            $accountField = "mappings.$mappingFieldIndex.account_id";
                            $selectedAccount = old("mappings.$mappingFieldIndex.account_id", data_get($existingMapping, 'account_id'));
                            $mappingAccounts = $paymentAccountsByCurrency->get((int) $currentCurrencyId, collect());
                        @endphp
                        <div class="field" data-payment-mapping-row>
                            <label for="payment-account-{{ $mappingFieldIndex }}">
                                {{ $methodLabel($method) }} — {{ data_get($currency, 'name') }} ({{ data_get($currency, 'code') }})
                            </label>
                            <input type="hidden" name="mappings[{{ $mappingFieldIndex }}][payment_method]" value="{{ $currentMethod }}" data-payment-mapping-value @disabled(! $canUpdatePaymentMethods)>
                            <input type="hidden" name="mappings[{{ $mappingFieldIndex }}][currency_id]" value="{{ $currentCurrencyId }}" data-payment-mapping-value @disabled(! $canUpdatePaymentMethods)>
                            <select id="payment-account-{{ $mappingFieldIndex }}" name="mappings[{{ $mappingFieldIndex }}][account_id]" aria-describedby="payment-account-help-{{ $mappingFieldIndex }}" data-payment-mapping-account @disabled(! $canUpdatePaymentMethods)>
                                <option value="">غير مفعّل لهذه العملة</option>
                                @foreach($mappingAccounts as $account)
                                    <option value="{{ data_get($account, 'id') }}" @selected((string) $selectedAccount === (string) data_get($account, 'id'))>{{ data_get($account, 'acc_no') }} — {{ data_get($account, 'name') }} ({{ $accountCurrencyLabel($account) }})</option>
                                @endforeach
                            </select>
                            <small id="payment-account-help-{{ $mappingFieldIndex }}" class="hint">اتركه غير مفعّل إذا كانت الطريقة لا تدعم هذه العملة. الاختيارات مقتصرة على الحسابات المطابقة التي وفرها النظام.</small>
                            @if($errors->has($accountField))<small class="alert err" role="alert">{{ $errors->first($accountField) }}</small>@endif
                        </div>
                    @endforeach
                @empty
                    <p class="alert warn" role="status">لا توجد طرق دفع أو عملات متاحة للإعداد.</p>
                @endforelse
                @if($paymentMethods && count($currencies) === 0)
                    <p class="alert warn" role="status">لا توجد عملات مدعومة متاحة.</p>
                @endif
            </div>

            <div class="panel-body">
                <h4>الحسابات الأساسية</h4>
                @foreach([
                    'customer_advance_account_id' => ['label' => 'حساب دفعات العملاء المقدمة', 'type' => 'خصوم'],
                    'sales_return_account_id' => ['label' => 'حساب مردودات المبيعات', 'type' => 'إيرادات'],
                    'fx_gain_account_id' => ['label' => 'حساب أرباح فروق العملة المحققة', 'type' => 'إيرادات'],
                    'fx_loss_account_id' => ['label' => 'حساب خسائر فروق العملة المحققة', 'type' => 'مصروفات'],
                ] as $field => $setting)
                    <div class="field">
                        <label for="{{ $field }}">{{ $setting['label'] }}</label>
                        <select id="{{ $field }}" name="{{ $field }}" required @disabled(! $canUpdatePaymentMethods)>
                            <option value="">اختر الحساب</option>
                            @foreach($egpAccounts->where('type', $setting['type']) as $account)
                                <option value="{{ data_get($account, 'id') }}" @selected((string) old($field, data_get($settings, $field)) === (string) data_get($account, 'id'))>{{ data_get($account, 'acc_no') }} — {{ data_get($account, 'name') }} ({{ $accountCurrencyLabel($account) }})</option>
                            @endforeach
                        </select>
                        @error($field)<small class="alert err" role="alert">{{ $message }}</small>@enderror
                    </div>
                @endforeach
            </div>
        </form>
    </div>
</div>
    @if($canUpdatePaymentMethods)
    <script>
    document.querySelectorAll('[data-payment-mapping-row]').forEach(row => {
        const account = row.querySelector('[data-payment-mapping-account]');
        const values = row.querySelectorAll('[data-payment-mapping-value]');
        const sync = () => {
            const enabled = account.value !== '';
            account.disabled = !enabled;
            values.forEach(input => input.disabled = !enabled);
        };
        account.addEventListener('change', sync);
        sync();
    });
    </script>
    @endif
@endsection
