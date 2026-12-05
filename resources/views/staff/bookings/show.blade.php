@extends('staff.main')

@section('title', __('تفاصيل الحجز'))

@section('body')
@php
    $bookingId = data_get($booking, 'id');
    $canUpdateBookings = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'staff_bookings', 'update');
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
            </dl>
            @if(data_get($booking, 'extras'))
                <div class="mt-5 border-t border-slate-100 pt-4">
                    <h3 class="text-xs font-semibold text-slate-500">{{ __('الإضافات المختارة') }}</h3>
                    <p class="mt-1 text-sm text-slate-800">{{ collect(data_get($booking, 'extras'))->map(fn($extra) => data_get($extra, 'name', $extra))->implode('، ') }}</p>
                </div>
            @endif
        </article>
    </section>
</main>
@endsection
