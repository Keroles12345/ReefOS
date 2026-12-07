@extends('staff.main')

@section('title', __('تفاصيل الحجز'))

@section('body')
@php
    $bookingId = data_get($booking, 'id');
    $canUpdateBookings = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'staff_bookings', 'update');
    $tenderMethodOptions = collect($paymentMethods ?? [])->map(function ($method) {
        $value = (string) data_get($method, 'value', data_get($method, 'code', is_scalar($method) ? $method : ''));
        return ['value' => $value, 'label' => (string) data_get($method, 'label', data_get($method, 'name', $value))];
    })->values();
    $tenderCurrencyOptions = collect($currencies ?? [])->map(function ($currency) {
        return [
            'id' => (string) data_get($currency, 'id'),
            'code' => (string) data_get($currency, 'code'),
            'exchange_rate' => (float) data_get($currency, 'exchange_rate', 0),
            'label' => trim((string) data_get($currency, 'name').' ('.(string) data_get($currency, 'code').')'),
        ];
    })->values();
    $canViewTickets = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'tickets', 'view');
    $ticketId = data_get($booking, 'ticket_id') ?: data_get($booking, 'ticket.id');
    $ticketUrl = $ticketUrl ?? data_get($booking, 'ticket_url');
    $tripDate = data_get($booking, 'trip_date');
    $hotelName = data_get($booking, 'hotel_name', data_get($booking, 'custom_hotel_name', data_get($booking, 'tripHotel.name', '—')));
    $basePriceValue = max(
        0,
        (float) data_get($booking, 'subtotal', 0)
        + (float) data_get($booking, 'amount_discount', 0)
        - (float) data_get($booking, 'amount_extra', 0)
    );
@endphp
<main class="mx-auto max-w-5xl space-y-5 py-3" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div>
            <p class="text-sm font-bold text-teal-700">{{ __('تفاصيل الحجز') }}</p>
            <h1 class="mt-1 text-2xl font-extrabold text-slate-900">{{ data_get($booking, 'booking_id', '—') }}</h1>
            <p class="mt-1 text-sm text-slate-500">{{ data_get($booking, 'customer_name', data_get($booking, 'customer.name', '—')) }}</p>
        </div>
        <nav class="flex flex-wrap gap-2" aria-label="{{ __('إجراءات الحجز') }}">
            <a href="{{ route('staff.bookings.index') }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('العودة إلى الحجوزات') }}</a>
            @if($canUpdateBookings)
                <a href="{{ route('staff.bookings.edit', ['operation' => $bookingId]) }}" class="rounded-lg bg-amber-500 px-4 py-2 text-sm font-bold text-slate-950 hover:bg-amber-400 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2">{{ __('تعديل الحجز') }}</a>
            @endif
            @if($canViewTickets && $ticketId && $ticketUrl)
                <a href="{{ $ticketUrl }}" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-bold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('إعادة طباعة التذكرة') }}</a>
            @endif
        </nav>
    </header>

    @if(session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
    @endif

    <section class="grid gap-5 lg:grid-cols-2" aria-label="{{ __('بيانات الحجز') }}">
        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="mb-4 border-b border-slate-100 pb-3 text-lg font-bold text-slate-900">{{ __('الرحلة والضيف') }}</h2>
            <dl class="grid gap-4 sm:grid-cols-2">
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('العميل') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'customer_name', data_get($booking, 'customer.name', '—')) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الشركة') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'company_name', data_get($booking, 'company.name', '—')) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الرحلة') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'trip_name', data_get($booking, 'trip.name', '—')) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('المنطقة') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'region_name', data_get($booking, 'trip.region.name', '—')) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('تاريخ الرحلة') }}</dt>
                    <dd class="mt-1 font-semibold text-slate-800">
                        @if(is_object($tripDate) && method_exists($tripDate, 'format')){{ $tripDate->format('Y-m-d') }}@else{{ $tripDate ?: '—' }}@endif
                    </dd>
                </div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('وقت الرحلة') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'trip_time', '—') }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الفندق') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ $hotelName }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('وقت الالتقاط') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'pick_time', data_get($booking, 'time_pickup', '—')) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الانتقال') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'without_transfer') ? __('بدون انتقال') : __('يشمل الانتقال') }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('البالغون') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'adults', 0) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الأطفال') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'children', 0) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الرضّع') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'infants', data_get($booking, 'info', 0)) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('رقم الغرفة') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'number_room', '—') ?: '—' }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-semibold text-slate-500">{{ __('ملاحظات الحجز') }}</dt><dd class="mt-1 whitespace-pre-wrap font-semibold text-slate-800">{{ data_get($booking, 'remarks', '—') ?: '—' }}</dd></div>
            </dl>
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="mb-4 border-b border-slate-100 pb-3 text-lg font-bold text-slate-900">{{ __('الحالة والبيانات المالية') }}</h2>
            <dl class="grid gap-4 sm:grid-cols-2">
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('حالة الحجز') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'booking_status', '—') }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('حالة الدفع') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'payment_status', data_get($booking, 'status_payment', '—')) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('العملة') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'currency_name', data_get($booking, 'currency.name', data_get($booking, 'currency.code', '—'))) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('طريقة الدفع') }}</dt><dd class="mt-1 font-semibold text-slate-800">{{ data_get($booking, 'method_payment', '—') }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('السعر') }}</dt><dd class="mt-1 font-semibold tabular-nums text-slate-800">{{ number_format((float) data_get($booking, 'price', $basePriceValue), 2) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الإضافات') }}</dt><dd class="mt-1 font-semibold tabular-nums text-slate-800">{{ number_format((float) data_get($booking, 'amount_extra', data_get($booking, 'extra', 0)), 2) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الخصم') }}</dt><dd class="mt-1 font-semibold tabular-nums text-slate-800">{{ number_format((float) data_get($booking, 'discount', data_get($booking, 'amount_discount', 0)), 2) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الضريبة (%)') }}</dt><dd class="mt-1 font-semibold tabular-nums text-slate-800">{{ number_format((float) data_get($booking, 'rate_tax', 0), 2) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('الإجمالي') }}</dt><dd class="mt-1 font-bold tabular-nums text-slate-900">{{ number_format((float) data_get($booking, 'amount_total', data_get($booking, 'totalamount', 0)), 2) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('المبلغ المدفوع يدويًا') }}</dt><dd class="mt-1 font-semibold tabular-nums text-slate-800">{{ number_format((float) data_get($booking, 'paid', data_get($booking, 'amount_paid', 0)), 2) }}</dd></div>
                <div><dt class="text-xs font-semibold text-slate-500">{{ __('المبلغ المتبقي') }}</dt><dd class="mt-1 font-semibold tabular-nums text-slate-800">{{ number_format((float) data_get($booking, 'amount_remaining', 0), 2) }}</dd></div>
                @if($unappliedAdvanceAmount > 0)
                    <div class="sm:col-span-2"><dt class="text-xs font-semibold text-amber-700">{{ __('دفعة مقدمة غير مخصصة (جنيه مصري)') }}</dt><dd class="mt-1 font-semibold tabular-nums text-amber-800">{{ number_format($unappliedAdvanceAmount, 2) }}</dd></div>
                @endif
            </dl>
            @if(data_get($booking, 'extras'))
                <div class="mt-5 border-t border-slate-100 pt-4">
                    <h3 class="text-xs font-semibold text-slate-500">{{ __('الإضافات المختارة') }}</h3>
                    <p class="mt-1 text-sm text-slate-800">{{ collect(data_get($booking, 'extras'))->map(fn($extra) => data_get($extra, 'name', $extra))->implode('، ') }}</p>
                </div>
            @endif
        </article>
    </section>

    @if($canUpdateBookings)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="booking-payment-heading">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 id="booking-payment-heading" class="text-lg font-bold text-slate-900">{{ __('تسجيل تحصيل') }}</h2>
                    <p class="mt-1 text-sm text-slate-600">{{ __('أضف صفًا لكل دفعة. كل المبالغ تُعرض مجمعة حسب العملة ولا تُجمع العملات المختلفة.') }}</p>
                </div>
                <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ __('المدفوعات السابقة لا تُعدّل هنا') }}</span>
            </div>
            @if($errors->any())
                <div class="mt-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800" role="alert">
                    <ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif
            <div id="booking-payment-result" class="mt-3 hidden rounded-lg p-3 text-sm" role="status" aria-live="polite"></div>
            @if($tenderMethodOptions->isEmpty() || $tenderCurrencyOptions->isEmpty())
                <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">{{ __('خيارات طرق الدفع أو العملات غير متاحة؛ لم تتم إضافة خيارات افتراضية.') }}</p>
            @endif
            <form id="booking-payment-form" method="POST" action="{{ route('staff.bookings.payments.store', ['operation' => $bookingId]) }}" class="mt-4 space-y-4">
                @csrf
                <div id="booking-payment-rows" class="space-y-3"></div>
                <div id="booking-payment-totals" class="space-y-1 text-sm font-bold text-slate-700" aria-live="polite"></div>
                <div class="flex flex-wrap gap-3">
                    <button id="add-booking-tender" type="button" class="rounded-lg border border-teal-700 px-4 py-2 text-sm font-bold text-teal-800 hover:bg-teal-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2" @disabled($tenderMethodOptions->isEmpty() || $tenderCurrencyOptions->isEmpty())>{{ __('إضافة دفعة') }}</button>
                    <button type="submit" class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-bold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2" @disabled($tenderMethodOptions->isEmpty() || $tenderCurrencyOptions->isEmpty())>{{ __('تسجيل التحصيل') }}</button>
                </div>
            </form>
        </section>
    @endif
</main>
<script>
(() => {
    const form = document.getElementById('booking-payment-form');
    if (!form) return;
    const methods = @json($tenderMethodOptions);
    const currencies = @json($tenderCurrencyOptions);
    const rows = document.getElementById('booking-payment-rows');
    const totals = document.getElementById('booking-payment-totals');
    const addButton = document.getElementById('add-booking-tender');
    const result = document.getElementById('booking-payment-result');
    const bookingNativeTotal = Number(@json((float) data_get($booking, 'amount_total', 0)));
    const bookingEgpTotal = Number(@json((float) data_get($booking, 'totalamount', 0)));
    const bookingNativeRemaining = Number(@json((float) data_get($booking, 'amount_remaining', 0)));
    const initialRemainingEgp = bookingNativeTotal > 0
        ? bookingNativeRemaining * (bookingEgpTotal / bookingNativeTotal)
        : bookingNativeRemaining;
    let requestKey = '';

    function uuid() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
        const bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    }

    function addRow() {
        const index = rows.children.length;
        const fieldset = document.createElement('fieldset');
        fieldset.className = 'grid gap-3 rounded-xl border border-slate-200 p-4 sm:grid-cols-3';
        const legend = document.createElement('legend');
        legend.className = 'px-1 text-xs font-bold text-slate-600';
        legend.textContent = `{{ __('دفعة') }} ${index + 1}`;
        fieldset.append(legend);

        [['payment_method', '{{ __('طريقة الدفع') }}', methods], ['currency_id', '{{ __('العملة') }}', currencies]].forEach(([field, labelText, options]) => {
            const wrapper = document.createElement('div');
            const id = `booking-tender-${index}-${field}`;
            const label = document.createElement('label');
            label.htmlFor = id;
            label.className = 'mb-1.5 block text-sm font-semibold text-slate-700';
            label.textContent = labelText;
            const select = document.createElement('select');
            select.id = id;
            select.name = `tenders[${index}][${field}]`;
            select.required = true;
            select.className = 'min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600';
            select.add(new Option('{{ __('اختر') }}', ''));
            options.forEach(option => select.add(new Option(option.label, field === 'payment_method' ? option.value : option.id)));
            select.addEventListener('change', updateTotals);
            wrapper.append(label, select);
            fieldset.append(wrapper);
        });

        const wrapper = document.createElement('div');
        const amountId = `booking-tender-${index}-amount`;
        const label = document.createElement('label');
        label.htmlFor = amountId;
        label.className = 'mb-1.5 block text-sm font-semibold text-slate-700';
        label.textContent = '{{ __('المبلغ') }}';
        const amount = document.createElement('input');
        amount.id = amountId;
        amount.type = 'number';
        amount.name = `tenders[${index}][amount]`;
        amount.min = '0.01';
        amount.step = '0.01';
        amount.required = true;
        amount.className = 'min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600';
        amount.addEventListener('input', updateTotals);
        wrapper.append(label, amount);
        fieldset.append(wrapper);

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'justify-self-start rounded-lg border border-rose-300 px-3 py-2 text-sm font-semibold text-rose-800 hover:bg-rose-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-600 sm:col-span-3';
        remove.textContent = '{{ __('إزالة الدفعة') }}';
        remove.addEventListener('click', () => { fieldset.remove(); reindexRows(); updateTotals(); });
        fieldset.append(remove);
        rows.append(fieldset);
        requestKey = '';
        updateTotals();
    }

    function reindexRows() {
        Array.from(rows.children).forEach((fieldset, index) => {
            fieldset.querySelector('legend').textContent = `{{ __('دفعة') }} ${index + 1}`;
            fieldset.querySelectorAll('select').forEach(select => {
                const field = select.name.match(/\[([^\]]+)\]$/)[1];
                select.name = `tenders[${index}][${field}]`;
                select.id = `booking-tender-${index}-${field}`;
                select.previousElementSibling.htmlFor = select.id;
            });
            const amount = fieldset.querySelector('input[type="number"]');
            amount.name = `tenders[${index}][amount]`;
            amount.id = `booking-tender-${index}-amount`;
            amount.previousElementSibling.htmlFor = amount.id;
        });
    }

    function updateTotals() {
        const sums = new Map();
        let convertedToEgp = 0;
        let convertedToNative = 0;
        rows.querySelectorAll('fieldset').forEach(fieldset => {
            const currency = fieldset.querySelector('select[name$="[currency_id]"]');
            const amount = Number(fieldset.querySelector('input[type="number"]').value);
            if (!currency.value || !Number.isFinite(amount)) return;
            const label = currency.options[currency.selectedIndex].textContent;
            sums.set(label, (sums.get(label) || 0) + amount);
            const option = currencies.find(item => String(item.id) === String(currency.value));
            if (option) {
                const exchangeRate = Number(option.exchange_rate) || 0;
                convertedToEgp += amount * exchangeRate;
                convertedToNative += bookingEgpTotal > 0 && bookingNativeTotal > 0
                    ? (amount * exchangeRate) / (bookingEgpTotal / bookingNativeTotal)
                    : 0;
            }
        });
        totals.replaceChildren();
        sums.forEach((amount, currency) => {
            const line = document.createElement('p');
            line.textContent = `${currency}: ${amount.toFixed(2)}`;
            totals.append(line);
        });
        if (!sums.size) {
            const hint = document.createElement('p');
            hint.textContent = '{{ __('أضف دفعة واحدة أو أكثر؛ لا توجد مبالغ مجمعة بعد.') }}';
            totals.append(hint);
        }
        const remainingNative = Math.max(0, bookingNativeRemaining - convertedToNative);
        const remainingEgp = bookingEgpTotal > 0 && bookingNativeTotal > 0
            ? remainingNative * (bookingEgpTotal / bookingNativeTotal)
            : Math.max(0, initialRemainingEgp - convertedToEgp);
        const remainingLine = document.createElement('p');
        remainingLine.className = 'mt-2 text-teal-800';
        remainingLine.textContent = `{{ __('المتبقي بالمصري') }}: ${remainingEgp.toFixed(2)} ج`;
        totals.append(remainingLine);

        if (convertedToNative > bookingNativeRemaining + 0.001) {
            form.dataset.exceedsRemaining = 'true';
            const exceeded = document.createElement('p');
            exceeded.className = 'mt-1 text-rose-700';
            exceeded.textContent = '{{ __('إجمالي الدفعات أكبر من المتبقي؛ راجع المبالغ المدخلة.') }}';
            totals.append(exceeded);
        } else {
            form.dataset.exceedsRemaining = 'false';
        }
    }

    addButton.addEventListener('click', addRow);
    form.addEventListener('input', () => { requestKey = ''; });
    form.addEventListener('change', () => { requestKey = ''; });
    addRow();
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!rows.children.length) {
            result.textContent = '{{ __('أضف دفعة واحدة على الأقل لتسجيل تحصيل.') }}';
            result.className = 'mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800';
            result.classList.remove('hidden');
            return;
        }
        if (!form.reportValidity()) return;
        updateTotals();
        if (form.dataset.exceedsRemaining === 'true') {
            result.textContent = '{{ __('إجمالي الدفعات أكبر من المتبقي؛ راجع المبالغ المدخلة.') }}';
            result.className = 'mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800';
            result.classList.remove('hidden');
            return;
        }
        if (!requestKey) requestKey = uuid();
        const submitButton = form.querySelector('button[type="submit"]');
        const originalButtonText = submitButton.textContent;
        submitButton.disabled = true;
        submitButton.textContent = '{{ __('جارٍ تسجيل التحصيل…') }}';
        result.classList.add('hidden');
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: {
                    'Accept': 'application/json',
                    'Idempotency-Key': requestKey,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin'
            });
            if (!response.ok) {
                const responseText = await response.text();
                let responseData = null;
                try {
                    responseData = JSON.parse(responseText);
                } catch (_) {
                    responseData = null;
                }
                if (response.status === 503) {
                    throw new Error('{{ __('لا يمكن تسجيل التحصيل حاليًا. يرجى إبلاغ مدير النظام بإعداد المحاسبة.') }}');
                }
                const validationMessages = responseData && responseData.errors
                    ? Object.keys(responseData.errors).reduce((messages, key) => {
                        const fieldMessages = responseData.errors[key];
                        return messages.concat(Array.isArray(fieldMessages) ? fieldMessages : []);
                    }, [])
                    : [];
                const message = validationMessages.length
                    ? validationMessages.join(' ')
                    : (responseData && typeof responseData.message === 'string'
                        ? responseData.message
                        : `{{ __('تعذر تسجيل التحصيل، يرجى المحاولة مجددًا.') }}`);
                throw new Error(message);
            }
            if (response.redirected) {
                window.location.assign(response.url);
                return;
            }
            result.textContent = '{{ __('تم إرسال التحصيل بنجاح.') }}';
            result.className = 'mt-3 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800';
            result.setAttribute('role', 'status');
            result.classList.remove('hidden');
            rows.replaceChildren();
            requestKey = '';
            updateTotals();
            window.setTimeout(() => window.location.reload(), 1200);
        } catch (error) {
            result.textContent = error.message || '{{ __('تعذر تسجيل التحصيل، يرجى المحاولة مجددًا.') }}';
            result.className = 'mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800';
            result.setAttribute('role', 'alert');
            result.classList.remove('hidden');
        } finally {
            submitButton.disabled = false;
            submitButton.textContent = originalButtonText;
        }
    });
    updateTotals();
})();
</script>
@endsection
