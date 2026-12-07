@php
    $bookingStatusLabels = [
        'pending' => __('قيد الانتظار'),
        'confirmed' => __('مؤكد'),
        'paid' => __('مدفوع'),
        'refunded' => __('مسترد'),
        'cancelled' => __('ملغي'),
    ];
    $bookingStatusStyles = [
        'pending' => 'border-amber-200 bg-amber-50 text-amber-800',
        'confirmed' => 'border-sky-200 bg-sky-50 text-sky-800',
        'paid' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
        'refunded' => 'border-violet-200 bg-violet-50 text-violet-800',
        'cancelled' => 'border-rose-200 bg-rose-50 text-rose-800',
    ];
    $paymentStatusLabels = [
        'pending' => __('قيد الانتظار'),
        'unpaid' => __('غير مدفوع'),
        'partial' => __('مدفوع جزئياً'),
        'paid' => __('مدفوع'),
        'refunded' => __('مسترد'),
    ];
    $paymentStatusStyles = [
        'pending' => 'border-amber-200 bg-amber-50 text-amber-800',
        'unpaid' => 'border-slate-200 bg-slate-50 text-slate-700',
        'partial' => 'border-orange-200 bg-orange-50 text-orange-800',
        'paid' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
        'refunded' => 'border-violet-200 bg-violet-50 text-violet-800',
    ];
@endphp
@foreach($bookings as $booking)
    @php
        $ticketId = data_get($booking, 'ticket_id') ?: data_get($booking, 'ticket.id');
        $ticketUrl = data_get($booking, 'ticket_url');
        $bookingStatus = (string) data_get($booking, 'booking_status', '');
        $paymentStatus = (string) data_get($booking, 'payment_status', '');
    @endphp
    <article class="grid gap-4 p-4 transition-colors hover:bg-slate-50/80 sm:p-5 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center" data-booking-row>
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                @if($canViewTickets && $ticketId)
                    <input type="checkbox" form="bulk-ticket-print-form" name="ticket_ids[]" value="{{ data_get($booking, 'id') }}" data-print-ticket aria-label="{{ __('تحديد تذكرة الحجز') }} {{ data_get($booking, 'booking_id', '') }}" class="h-4 w-4 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                @endif
                <h3 class="text-base font-extrabold tracking-tight text-slate-900">{{ data_get($booking, 'booking_id', '—') }}</h3>
                <span class="inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-bold {{ $bookingStatusStyles[$bookingStatus] ?? 'border-slate-200 bg-slate-50 text-slate-700' }}">
                    {{ $bookingStatusLabels[$bookingStatus] ?? ($bookingStatus ?: '—') }}
                </span>
                @if($paymentStatus)
                    <span class="inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-semibold {{ $paymentStatusStyles[$paymentStatus] ?? 'border-slate-200 bg-white text-slate-600' }}">
                        {{ $paymentStatusLabels[$paymentStatus] ?? $paymentStatus }}
                    </span>
                @endif
            </div>
            <div class="mt-3 grid gap-x-5 gap-y-2 text-sm text-slate-600 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-5">
                <p class="min-w-0 truncate"><span class="font-semibold text-slate-500">{{ __('العميل') }}:</span> {{ data_get($booking, 'customer_name', '—') }}</p>
                <p class="min-w-0 truncate"><span class="font-semibold text-slate-500">{{ __('أنشأه') }}:</span> {{ data_get($booking, 'created_by_name') ?: __('غير معروف') }}</p>
                <p class="min-w-0 truncate"><span class="font-semibold text-slate-500">{{ __('الفندق') }}:</span> {{ data_get($booking, 'hotel_name', '—') }}</p>
                <p class="min-w-0 truncate"><span class="font-semibold text-slate-500">{{ __('المنطقة') }}:</span> {{ data_get($booking, 'region_name', '—') }}</p>
                <p class="min-w-0">
                    <span class="font-semibold text-slate-500">{{ __('موعد الرحلة') }}:</span>
                    <time datetime="{{ data_get($booking, 'trip_date') }}">{{ data_get($booking, 'trip_date', '—') }}</time>
                    @if(data_get($booking, 'trip_time')) · {{ data_get($booking, 'trip_time') }} @endif
                </p>
            </div>
        </div>
        <nav aria-label="{{ __('إجراءات الحجز') }} {{ data_get($booking, 'booking_id') }}" class="flex flex-wrap gap-2 border-t border-slate-100 pt-3 lg:justify-end lg:border-0 lg:pt-0">
            @if($canViewBookings && data_get($booking, 'show_url'))
                <a href="{{ data_get($booking, 'show_url') }}" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 transition hover:border-teal-300 hover:bg-teal-50 hover:text-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('عرض') }}</a>
            @endif
            @if($canUpdateBookings && data_get($booking, 'edit_url'))
                <a href="{{ data_get($booking, 'edit_url') }}" class="inline-flex min-h-10 items-center justify-center rounded-lg border border-amber-200 bg-amber-50 px-3 text-sm font-semibold text-amber-900 transition hover:border-amber-300 hover:bg-amber-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2">{{ __('تعديل') }}</a>
            @endif
            @if($canViewTickets && $ticketId && $ticketUrl)
                <a href="{{ $ticketUrl }}" class="inline-flex min-h-10 items-center justify-center rounded-lg bg-teal-700 px-3 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('إعادة طباعة التذكرة') }}</a>
            @endif
        </nav>
    </article>
@endforeach
