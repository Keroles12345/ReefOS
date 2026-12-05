@extends('staff.main')

@section('title', __('تعديل الحجز'))

@section('body')
@php
    $operationId = data_get($operation, 'id');
    $canUpdateBookings = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'staff_bookings', 'update');
    $canViewTickets = \App\Support\SystemPermissions::allows(auth('staff')->user(), 'tickets', 'view');
    $editableFlags = isset($editable) && is_array($editable) ? $editable : [];
    $canEditFinancial = (bool) (isset($financialEditable) ? $financialEditable : ($canEditFinancials ?? $editableFlags['financial'] ?? $editableFlags['financials'] ?? $editableFlags['financial_data'] ?? false));
    $canEditTripSchedule = (bool) ($tripScheduleEditable ?? true);
    $financialBlockReason = $financialEditBlockedReason ?? null;
    $ticketId = data_get($operation, 'ticket_id', data_get($operation, 'ticket.id'));
    $ticketUrl = $ticketUrl ?? data_get($operation, 'ticket_url');
    $selectedExtraIds = old('extras', $selectedExtraIds ?? data_get($operation, 'extra_ids', []));
    if ($selectedExtraIds instanceof \Illuminate\Support\Collection) $selectedExtraIds = $selectedExtraIds->all();
    $selectedExtraIds = is_array($selectedExtraIds) ? array_map('strval', $selectedExtraIds) : [];
    $tripDate = data_get($operation, 'trip_date');
    $tripDateValue = is_object($tripDate) && method_exists($tripDate, 'format') ? $tripDate->format('Y-m-d') : (string) $tripDate;
    $hotelNameValue = data_get($operation, 'hotel_name', data_get($operation, 'custom_hotel_name', data_get($operation, 'tripHotel.name', '')));
    $basePriceValue = max(
        0,
        (float) data_get($operation, 'subtotal', 0)
        + (float) data_get($operation, 'amount_discount', 0)
        - (float) data_get($operation, 'amount_extra', 0)
    );
@endphp
<main class="mx-auto max-w-5xl space-y-5 py-3" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
    <header class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div>
            <p class="text-sm font-bold text-amber-700">{{ __('تعديل بيانات الحجز') }}</p>
            <h1 class="mt-1 text-2xl font-extrabold text-slate-900">{{ data_get($operation, 'booking_id', '—') }}</h1>
            <p class="mt-1 text-sm text-slate-500">{{ __('حالة الحجز ورقمه وسجلات المدفوعات لا تُعدّل من هذه الصفحة.') }}</p>
        </div>
        <nav class="flex flex-wrap gap-2" aria-label="{{ __('روابط الحجز') }}">
            <a href="{{ route('staff.bookings.index') }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('العودة إلى الحجوزات') }}</a>
            @if($canViewTickets && $ticketId && $ticketUrl)
                <a href="{{ $ticketUrl }}" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-bold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('إعادة طباعة التذكرة') }}</a>
            @endif
        </nav>
    </header>

    @if($errors->any())
        <div id="booking-form-errors" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800" role="alert" tabindex="-1">
            <h2 class="font-bold">{{ __('يرجى مراجعة البيانات المدخلة') }}</h2>
            <ul class="mt-2 list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    @if(session('error'))
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">{{ session('error') }}</div>
    @endif

    @if(!$canUpdateBookings)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm font-semibold text-amber-900" role="alert">{{ __('ليس لديك صلاحية تعديل هذا الحجز.') }}</div>
    @else
    <form method="POST" action="{{ route('staff.bookings.update', ['operation' => $operationId]) }}" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        @csrf
        @method('PUT')

        <section class="p-5 sm:p-6" aria-labelledby="booking-detail-heading">
            <h2 id="booking-detail-heading" class="mb-4 text-lg font-bold text-slate-900">{{ __('بيانات الحجز والرحلة') }}</h2>
            @unless($canEditFinancial)
                <p class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{{ __('الشركة والرحلة وأعداد الركاب مقفلة للحفاظ على سجلات الدفع والمحاسبة المرتبطة بالحجز.') }}</p>
            @endunless
            @unless($canEditTripSchedule)
                <p class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{{ __('الرحلة وتاريخها مقفلان لوجود توزيع موارد أو قيود محاسبية مرتبطة بالحجز.') }}</p>
            @endunless
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="booking_id" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('رقم الحجز') }}</label>
                    <input id="booking_id" value="{{ data_get($operation, 'booking_id', '—') }}" readonly class="min-h-11 w-full rounded-lg border-slate-200 bg-slate-50 text-sm text-slate-600">
                </div>
                <div>
                    <label for="customer_id" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('العميل') }}</label>
                    <select id="customer_id" name="customer_id" class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">
                        <option value="">{{ __('بدون عميل') }}</option>
                        @foreach(($customers ?? collect()) as $customer)
                            <option value="{{ data_get($customer, 'id') }}" @selected((string) old('customer_id', data_get($operation, 'customer_id')) === (string) data_get($customer, 'id'))>{{ data_get($customer, 'name') }}@if(data_get($customer, 'email')) — {{ data_get($customer, 'email') }}@endif</option>
                        @endforeach
                    </select>
                    @error('customer_id')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="trip_id" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الرحلة') }}</label>
                    <select id="trip_id" name="trip_id" required @disabled(!$canEditFinancial || !$canEditTripSchedule) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500 @error('trip_id') border-rose-500 @enderror" @if($errors->has('trip_id')) aria-invalid="true" aria-describedby="trip-id-error" @endif>
                        <option value="">{{ __('اختر الرحلة') }}</option>
                        @foreach(($activeTrips ?? $trips ?? collect()) as $trip)
                            <option value="{{ data_get($trip, 'id') }}" @selected((string) old('trip_id', data_get($operation, 'id_trip')) === (string) data_get($trip, 'id'))>{{ data_get($trip, 'name') }}</option>
                        @endforeach
                    </select>
                    @error('trip_id')<p id="trip-id-error" class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="company_id" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الشركة') }}</label>
                    <select id="company_id" name="company_id" required @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                        @foreach(($companies ?? collect()) as $company)
                            <option value="{{ data_get($company, 'id') }}" @selected((string) old('company_id', data_get($operation, 'id_company')) === (string) data_get($company, 'id'))>{{ data_get($company, 'name') }}</option>
                        @endforeach
                    </select>
                    @error('company_id')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="trip_date" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('تاريخ الرحلة') }}</label>
                    <input id="trip_date" type="date" name="trip_date" required value="{{ old('trip_date', $tripDateValue) }}" @disabled(!$canEditTripSchedule) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('trip_date')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="trip_time" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('وقت الرحلة') }}</label>
                    <input id="trip_time" type="time" name="trip_time" required value="{{ old('trip_time', substr((string) data_get($operation, 'trip_time', ''), 0, 5)) }}" class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">
                    @error('trip_time')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="adults" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('البالغون') }}</label>
                    <input id="adults" type="number" min="0" step="1" name="adults" required value="{{ old('adults', data_get($operation, 'adults', 1)) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('adults')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="children" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الأطفال') }}</label>
                    <input id="children" type="number" min="0" step="1" name="children" required value="{{ old('children', data_get($operation, 'children', 0)) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('children')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="info" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الرضّع') }}</label>
                    <input id="info" type="number" min="0" step="1" name="info" required value="{{ old('info', data_get($operation, 'info', data_get($operation, 'infants', 0))) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('info')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="number_room" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('رقم الغرفة') }}</label>
                    <input id="number_room" type="text" name="number_room" maxlength="50" value="{{ old('number_room', data_get($operation, 'number_room', '')) }}" class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">
                    @error('number_room')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="remarks" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('ملاحظات الحجز') }}</label>
                    <textarea id="remarks" name="remarks" rows="3" class="w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">{{ old('remarks', data_get($operation, 'remarks', '')) }}</textarea>
                    @error('remarks')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="border-t border-slate-100 p-5 sm:p-6" aria-labelledby="booking-hotel-heading">
            <h2 id="booking-hotel-heading" class="mb-4 text-lg font-bold text-slate-900">{{ __('الفندق والانتقال') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="hotel_id" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الفندق المسجل') }}</label>
                    <select id="hotel_id" name="hotel_id" class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">
                        <option value="">{{ __('فندق يدوي / غير محدد') }}</option>
                        @foreach(($activeHotels ?? $hotels ?? collect()) as $hotel)
                            <option value="{{ data_get($hotel, 'id') }}" data-trip-id="{{ data_get($hotel, 'trip_id', data_get($hotel, 'trip.id')) }}" data-hotel-name="{{ data_get($hotel, 'name') }}" data-pickup-time="{{ data_get($hotel, 'pickup_time') }}" @selected((string) old('hotel_id', data_get($operation, 'trip_hotel_id')) === (string) data_get($hotel, 'id'))>{{ data_get($hotel, 'name') }}</option>
                        @endforeach
                    </select>
                    @error('hotel_id')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="hotel_name" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('اسم الفندق') }}</label>
                    <input id="hotel_name" type="text" name="hotel_name" required maxlength="255" value="{{ old('hotel_name', $hotelNameValue) }}" class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">
                    @error('hotel_name')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="pick_time" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('وقت الالتقاط') }}</label>
                    <input id="pick_time" type="time" name="pick_time" value="{{ old('pick_time', substr((string) data_get($operation, 'time_pickup', ''), 0, 5)) }}" class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600">
                    @error('pick_time')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="flex items-center rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <input id="without_transfer" type="checkbox" name="without_transfer" value="1" @checked((bool) old('without_transfer', data_get($operation, 'without_transfer', false))) class="h-5 w-5 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                    <label for="without_transfer" class="ms-3 text-sm font-semibold text-slate-700">{{ __('الحجز بدون انتقال') }}</label>
                </div>
            </div>
        </section>

        <section class="border-t border-slate-100 p-5 sm:p-6" aria-labelledby="booking-extras-heading">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="booking-extras-heading" class="text-lg font-bold text-slate-900">{{ __('الإضافات') }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ __('اختر الإضافات المرتبطة بالحجز.') }}</p>
                </div>
                @unless($canEditFinancial)
                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold text-slate-600">{{ __('مقفلة') }}</span>
                @endunless
            </div>
            <div class="grid gap-2 sm:grid-cols-2">
                @forelse(($extras ?? collect()) as $extra)
                    @php($extraId = (string) data_get($extra, 'id'))
                    <label class="flex min-h-12 items-center justify-between gap-3 rounded-lg border border-slate-200 p-3 text-sm hover:bg-slate-50">
                        <span class="flex min-w-0 items-center gap-2">
                            <input type="checkbox" name="extras[]" value="{{ $extraId }}" @checked(in_array($extraId, $selectedExtraIds, true)) @disabled(!$canEditFinancial) class="h-4 w-4 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                            <span class="truncate font-semibold text-slate-700">{{ data_get($extra, 'name') }}</span>
                        </span>
                        <span class="shrink-0 text-xs tabular-nums text-slate-500">{{ number_format((float) data_get($extra, 'price', 0), 2) }}</span>
                    </label>
                @empty
                    <p class="text-sm text-slate-500">{{ __('لا توجد إضافات متاحة لهذه الرحلة.') }}</p>
                @endforelse
            </div>
            @error('extras')<p class="mt-2 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
        </section>

        <section class="border-t border-slate-100 p-5 sm:p-6" aria-labelledby="booking-financial-heading">
            <div class="mb-4">
                <h2 id="booking-financial-heading" class="text-lg font-bold text-slate-900">{{ __('العملة والبيانات المالية') }}</h2>
                @unless($canEditFinancial)
                    <div class="mt-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" role="status">
                        <p class="font-bold">{{ __('تم إيقاف تعديل البيانات المالية لهذا الحجز.') }}</p>
                        <p class="mt-1">{{ $financialBlockReason ?: __('توجد مدفوعات مسجلة أو قيود محاسبية مُرحّلة قد تتأثر بالتعديل. استخدم إجراءات الدفع والمحاسبة المخصصة لتحديث هذه السجلات.') }}</p>
                    </div>
                @endunless
            </div>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <label for="currency_id" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('العملة') }}</label>
                    <select id="currency_id" name="currency_id" required @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                        <option value="">{{ __('اختر العملة') }}</option>
                        @foreach(($currencies ?? collect()) as $currency)
                            <option value="{{ data_get($currency, 'id') }}" @selected((string) old('currency_id', data_get($operation, 'id_currency')) === (string) data_get($currency, 'id'))>{{ data_get($currency, 'name') }} ({{ data_get($currency, 'code') }})</option>
                        @endforeach
                    </select>
                    @error('currency_id')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="price" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('السعر') }}</label>
                    <input id="price" type="number" min="0" step="0.01" name="price" required value="{{ old('price', data_get($operation, 'price', $basePriceValue)) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('price')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="extra" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('إجمالي الإضافات') }}</label>
                    <input id="extra" type="number" step="0.01" name="extra" value="{{ old('extra', data_get($operation, 'amount_extra', 0)) }}" readonly @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-200 bg-slate-50 text-sm text-slate-600">
                </div>
                <div>
                    <label for="discount" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الخصم') }}</label>
                    <input id="discount" type="number" min="0" step="0.01" name="discount" required value="{{ old('discount', data_get($operation, 'discount', data_get($operation, 'amount_discount', 0))) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('discount')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="rate_tax" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('الضريبة (%)') }}</label>
                    <input id="rate_tax" type="number" min="0" step="0.01" name="rate_tax" required value="{{ old('rate_tax', data_get($operation, 'rate_tax', 0)) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('rate_tax')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="method_payment" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('طريقة الدفع') }}</label>
                    <select id="method_payment" name="method_payment" required @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                        <option value="cash" @selected(old('method_payment', data_get($operation, 'method_payment', 'cash')) === 'cash')>{{ __('نقدًا') }}</option>
                        <option value="credit" @selected(old('method_payment', data_get($operation, 'method_payment')) === 'credit')>{{ __('آجل') }}</option>
                    </select>
                    @error('method_payment')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="paid" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ __('المبلغ المدفوع يدويًا') }}</label>
                    <input id="paid" type="number" min="0" step="0.01" name="paid" value="{{ old('paid', data_get($operation, 'paid', data_get($operation, 'amount_paid', 0))) }}" @disabled(!$canEditFinancial) class="min-h-11 w-full rounded-lg border-slate-300 text-sm focus:border-teal-600 focus:ring-teal-600 disabled:bg-slate-100 disabled:text-slate-500">
                    @error('paid')<p class="mt-1 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="flex flex-wrap justify-end gap-3 border-t border-slate-100 bg-slate-50 px-5 py-4 sm:px-6">
            <a href="{{ route('staff.bookings.show', ['operation' => $operationId]) }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('إلغاء') }}</a>
            <button type="submit" class="rounded-lg bg-teal-700 px-5 py-2.5 text-sm font-bold text-white hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2">{{ __('حفظ التعديلات') }}</button>
        </div>
    </form>
    @endif
</main>
<script>
(() => {
    const tripSelect = document.getElementById('trip_id');
    const hotelSelect = document.getElementById('hotel_id');
    const hotelName = document.getElementById('hotel_name');
    const pickupTime = document.getElementById('pick_time');
    if (!tripSelect || !hotelSelect || !hotelName) return;

    const filterHotelsByTrip = () => {
        for (const option of hotelSelect.options) {
            const optionTripId = option.dataset.tripId;
            const allowed = !option.value || !optionTripId || optionTripId === tripSelect.value;
            option.hidden = !allowed;
            option.disabled = !allowed;
            if (option.selected && !allowed) {
                hotelSelect.value = '';
                hotelName.value = '';
                if (pickupTime) pickupTime.value = '';
            }
        }
    };

    tripSelect.addEventListener('change', filterHotelsByTrip);
    hotelSelect.addEventListener('change', () => {
        const selected = hotelSelect.options[hotelSelect.selectedIndex];
        if (selected && selected.dataset.hotelName) hotelName.value = selected.dataset.hotelName;
        if (pickupTime) pickupTime.value = selected?.dataset.pickupTime || '';
    });
    filterHotelsByTrip();
})();
</script>
@endsection
