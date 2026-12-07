@extends('staff.main')

@section('title', __('حجوزات الموظفين'))

@section('body')
@php
    $staffBookings = $bookings ?? collect();
    $canViewBookings = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'staff_bookings', 'view');
    $canUpdateBookings = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'staff_bookings', 'update');
    $canViewTickets = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'tickets', 'view');
@endphp
<main class="mx-auto w-full max-w-7xl space-y-5 py-3" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
        <div class="h-1.5 bg-gradient-to-r from-cyan-500 via-teal-500 to-amber-400"></div>
        <div class="flex flex-wrap items-center justify-between gap-5 bg-gradient-to-br from-slate-950 via-slate-900 to-teal-950 p-5 text-white sm:p-7">
            <div>
                <p class="text-xs font-bold tracking-widest text-cyan-300">{{ __('العمليات') }}</p>
                <h1 class="mt-1 text-2xl font-extrabold sm:text-3xl">{{ __('حجوزات الموظفين') }}</h1>
                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-300">{{ __('ابحث عن الحجوزات المسموح بها ضمن المناطق المرتبطة بحسابك.') }}</p>
            </div>
            @if(method_exists($staffBookings, 'total'))
                <div class="min-w-36 rounded-2xl border border-white/15 bg-white/10 px-5 py-3 text-center shadow-inner">
                    <span class="block text-xs font-semibold text-slate-300">{{ __('الحجوزات المطابقة') }}</span>
                    <span class="mt-1 block text-2xl font-extrabold tabular-nums">{{ number_format($staffBookings->total()) }}</span>
                </div>
            @endif
        </div>
    </header>

    @if(session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
    @endif

    <form method="GET" action="{{ route('staff.bookings.index') }}" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
        <div class="mb-5">
            <h2 class="text-base font-bold text-slate-900">{{ __('البحث والتصفية') }}</h2>
            <p class="mt-1 text-sm leading-6 text-slate-500">{{ __('استخدم رقم الحجز أو اسم العميل أو الفندق مع تحديد المنطقة والتاريخ والحالة.') }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <label class="grid min-w-0 gap-1.5 text-sm font-semibold text-slate-700 sm:col-span-2 lg:col-span-2">
                {{ __('البحث') }}
                <input type="search" name="q" value="{{ request('q') }}" autocomplete="off" placeholder="{{ __('رقم الحجز، العميل، أو الفندق') }}"
                       class="min-h-11 rounded-xl border-slate-200 bg-slate-50/70 text-sm shadow-sm transition placeholder:text-slate-400 focus:border-teal-600 focus:bg-white focus:ring-4 focus:ring-teal-100">
            </label>
            <label class="grid min-w-0 gap-1.5 text-sm font-semibold text-slate-700">
                {{ __('المنطقة') }}
                <select name="region_id" class="min-h-11 rounded-xl border-slate-200 bg-slate-50/70 text-sm shadow-sm transition focus:border-teal-600 focus:bg-white focus:ring-4 focus:ring-teal-100">
                    <option value="">{{ __('كل المناطق المسموح بها') }}</option>
                    @foreach(($regions ?? collect()) as $region)
                        <option value="{{ data_get($region, 'id') }}" @selected((string) request('region_id') === (string) data_get($region, 'id'))>{{ data_get($region, 'name') }}</option>
                    @endforeach
                </select>
            </label>
            <label class="grid min-w-0 gap-1.5 text-sm font-semibold text-slate-700">
                {{ __('من تاريخ الرحلة') }}
                <input type="date" name="trip_date_from" value="{{ request('trip_date_from') }}" class="min-h-11 rounded-xl border-slate-200 bg-slate-50/70 text-sm shadow-sm transition focus:border-teal-600 focus:bg-white focus:ring-4 focus:ring-teal-100">
            </label>
            <label class="grid min-w-0 gap-1.5 text-sm font-semibold text-slate-700">
                {{ __('إلى تاريخ الرحلة') }}
                <input type="date" name="trip_date_to" value="{{ request('trip_date_to') }}" class="min-h-11 rounded-xl border-slate-200 bg-slate-50/70 text-sm shadow-sm transition focus:border-teal-600 focus:bg-white focus:ring-4 focus:ring-teal-100">
            </label>
            <label class="grid min-w-0 gap-1.5 text-sm font-semibold text-slate-700">
                {{ __('حالة الحجز') }}
                <select name="booking_status" class="min-h-11 rounded-xl border-slate-200 bg-slate-50/70 text-sm shadow-sm transition focus:border-teal-600 focus:bg-white focus:ring-4 focus:ring-teal-100">
                    <option value="">{{ __('كل الحالات') }}</option>
                    @foreach(['pending' => __('قيد الانتظار'), 'confirmed' => __('مؤكد'), 'paid' => __('مدفوع'), 'refunded' => __('مسترد'), 'cancelled' => __('ملغي')] as $value => $label)
                        <option value="{{ $value }}" @selected(request('booking_status') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="mt-5 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-4">
            <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-teal-700 px-5 text-sm font-bold text-white shadow-sm transition hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-teal-200">{{ __('تطبيق التصفية') }}</button>
            <a href="{{ route('staff.bookings.index') }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 bg-white px-5 text-sm font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-slate-200">{{ __('مسح') }}</a>
        </div>
    </form>

    <section aria-labelledby="staff-bookings-heading" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/70 px-4 py-4 sm:px-5">
            <div>
                <h2 id="staff-bookings-heading" class="font-bold text-slate-900">{{ __('نتائج الحجوزات') }}</h2>
                <p class="mt-1 text-xs text-slate-500">{{ __('تُعرض الحجوزات المتاحة لمناطقك فقط.') }}</p>
            </div>
            <span class="inline-flex items-center gap-2 rounded-full border border-teal-100 bg-white px-3 py-1.5 text-xs font-semibold text-teal-800">
                <span class="h-2 w-2 rounded-full bg-teal-500" aria-hidden="true"></span>
                {{ __('الحجوزات المطابقة') }}: <span class="tabular-nums">{{ number_format($staffBookings->total()) }}</span>
            </span>
        </div>

        @if($canViewTickets)
            <form id="bulk-ticket-print-form" method="POST" action="{{ route('staff.bookings.tickets.print') }}" target="_blank" class="flex flex-wrap items-center gap-3 border-b border-slate-100 bg-teal-50/60 px-4 py-3 sm:px-5">
                @csrf
                <button type="submit" data-print-selected-submit disabled class="inline-flex min-h-10 items-center justify-center rounded-lg bg-teal-700 px-4 text-sm font-bold text-white shadow-sm transition hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">
                    {{ __('طباعة التذاكر المحددة') }}
                </button>
                <button type="button" data-clear-ticket-selection class="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-400">
                    {{ __('إلغاء التحديد') }}
                </button>
                <label class="inline-flex items-center gap-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" data-select-visible-tickets class="h-4 w-4 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                    {{ __('تحديد تذاكر الحجوزات الظاهرة') }}
                </label>
                <span data-ticket-selection-count class="text-sm text-slate-600" aria-live="polite">{{ __('لم يتم تحديد تذاكر') }}</span>
                <span class="text-xs text-slate-500">{{ __('كل حجز يطبع تذكرته مرة واحدة، وتضم صفحة A4 حتى 3 حجوزات.') }}</span>
            </form>
        @endif

        <div id="staff-bookings-list" class="divide-y divide-slate-100" aria-live="polite" aria-busy="false">
            @if($staffBookings->getCollection()->isEmpty())
                <div id="staff-bookings-empty" class="px-5 py-14 text-center">
                    <span class="mx-auto grid h-14 w-14 place-items-center rounded-2xl bg-slate-100 text-2xl text-slate-500" aria-hidden="true">▤</span>
                    <h3 class="mt-4 font-bold text-slate-800">{{ __('لا توجد حجوزات مطابقة') }}</h3>
                    <p class="mt-1 text-sm text-slate-500">{{ __('جرّب تغيير كلمات البحث أو عوامل التصفية.') }}</p>
                    <a href="{{ route('staff.bookings.index') }}" class="mt-4 inline-flex min-h-10 items-center rounded-lg px-4 text-sm font-semibold text-teal-700 transition hover:bg-teal-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600">{{ __('مسح') }}</a>
                </div>
            @else
                @include('staff.bookings.partials.rows', [
                    'bookings' => $staffBookings,
                    'canViewBookings' => $canViewBookings,
                    'canUpdateBookings' => $canUpdateBookings,
                    'canViewTickets' => $canViewTickets,
                ])
            @endif
        </div>

        <div id="staff-bookings-feed"
             class="infinite-scroll grid min-h-24 justify-items-center gap-3 border-t border-slate-100 bg-slate-50/50 px-4 py-5 text-center"
             data-infinite-scroll
             data-rows="#staff-bookings-list"
             data-summary="#staff-bookings-summary"
             data-next-page="{{ method_exists($staffBookings, 'nextPageUrl') ? $staffBookings->nextPageUrl() : '' }}"
             data-has-more="{{ $staffBookings->hasMorePages() ? 'true' : 'false' }}"
             data-loading-text="{{ __('جاري تحميل المزيد...') }}"
             data-more-text="{{ __('تحميل المزيد') }}"
             data-end-text="{{ __('تم تحميل كل النتائج') }}"
             data-retry-text="{{ __('تعذّر تحميل السجلات. حاول مرة أخرى.') }}"
             role="status" aria-live="polite" aria-label="{{ __('تحميل المزيد من الحجوزات') }}">
            @if($staffBookings->isNotEmpty())
                <p class="text-sm font-medium tabular-nums text-slate-500" id="staff-bookings-summary">
                    {{ __('عرض :from إلى :to من أصل :total حجز', [
                        'from' => number_format($staffBookings->firstItem() ?? 0),
                        'to' => number_format($staffBookings->lastItem() ?? 0),
                        'total' => number_format($staffBookings->total()),
                    ]) }}
                </p>
            @endif
            <span class="flex min-h-5 items-center justify-center gap-2 text-sm text-slate-500" data-load-message role="status" aria-live="polite">
                <span class="h-4 w-4 rounded-full border-2 border-teal-200 border-t-teal-700 motion-safe:animate-spin" data-load-spinner aria-hidden="true" hidden></span>
                <span data-load-message-text></span>
            </span>
            <button type="button" data-load-more-button class="inline-flex min-h-10 min-w-40 items-center justify-center rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-teal-300 hover:bg-teal-50 hover:text-teal-800 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-teal-100 disabled:cursor-wait disabled:opacity-60">
                {{ __('تحميل المزيد') }}
            </button>
            <span class="h-px w-full" data-load-sentinel aria-hidden="true"></span>
        </div>
    </section>
</main>
@if($canViewTickets)
    <script>
        (() => {
            const list = document.getElementById('staff-bookings-list');
            const form = document.getElementById('bulk-ticket-print-form');
            if (!list || !form) return;

            const checkboxes = () => [...list.querySelectorAll('[data-print-ticket]')];
            const submit = form.querySelector('[data-print-selected-submit]');
            const selectVisible = form.querySelector('[data-select-visible-tickets]');
            const selectionCount = form.querySelector('[data-ticket-selection-count]');

            function updateSelection() {
                const tickets = checkboxes();
                const selectedCount = tickets.filter(ticket => ticket.checked).length;
                submit.disabled = selectedCount === 0;
                selectionCount.textContent = selectedCount
                    ? `{{ __('تم تحديد :count تذكرة', ['count' => ':count']) }}`.replace(':count', selectedCount)
                    : '{{ __('لم يتم تحديد تذاكر') }}';
                selectVisible.checked = tickets.length > 0 && selectedCount === tickets.length;
                selectVisible.indeterminate = selectedCount > 0 && selectedCount < tickets.length;
            }

            list.addEventListener('change', event => {
                if (event.target.matches('[data-print-ticket]')) updateSelection();
            });
            selectVisible.addEventListener('change', () => {
                checkboxes().forEach(ticket => { ticket.checked = selectVisible.checked; });
                updateSelection();
            });
            form.querySelector('[data-clear-ticket-selection]').addEventListener('click', () => {
                checkboxes().forEach(ticket => { ticket.checked = false; });
                updateSelection();
            });
            updateSelection();
        })();
    </script>
@endif
@endsection
