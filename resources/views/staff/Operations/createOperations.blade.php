
@extends('staff.main')

@section('body')
    <!-- Header -->


    <style>
        .reef-dashboard .booking-page {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            font-size: 14px;
        }

        .reef-dashboard .booking-page {
            background-color: #f1f5f9;
            background-image:
                radial-gradient(circle at 8% 0%, rgba(14, 165, 233, 0.10), transparent 40%),
                radial-gradient(circle at 92% 10%, rgba(20, 184, 166, 0.10), transparent 40%);
        }

        .reef-dashboard .booking-launcher {
            min-height: min(60vh, 520px);
            max-height: 520px;
        }

        .reef-dashboard .hero-block {
            background: linear-gradient(135deg, #075985 0%, #0e7490 55%, #0891b2 100%);
            position: relative;
            overflow: hidden;
        }

        .reef-dashboard .hero-block::after {
            content: "";
            position: absolute;
            inset: 0;
            background-image: radial-gradient(circle at 100% 0%, rgba(255,255,255,0.12), transparent 55%);
            pointer-events: none;
        }

        .reef-dashboard .form-label {
            display: block;
            margin-bottom: 0.2rem;
            font-size: 0.68rem;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: 0.02em;
        }

        .reef-dashboard .form-control,
        .reef-dashboard .form-select {
            width: 100%;
            border-radius: 0.6rem;
            border: 2px solid #94a3b8;
            background-color: #ffffff;
            padding: 0.4rem 0.7rem;
            font-size: 0.85rem;
            font-weight: 700;
            color: #0f172a;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.05);
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
        }

        .reef-dashboard .form-control::placeholder {
            color: #64748b;
            font-weight: 600;
        }

        .reef-dashboard .form-control:focus,
        .reef-dashboard .form-select:focus {
            outline: none;
            border-color: #0891b2;
            box-shadow: 0 0 0 3px rgba(8, 145, 178, 0.25);
        }

        .reef-dashboard .form-control[readonly] {
            background-color: #f1f5f9;
            color: #0f172a;
            font-weight: 800;
            cursor: not-allowed;
            border-color: #cbd5e1;
        }

        /* Readonly fields shown on the dark hero panel need their own
           light-on-dark treatment so they stay legible. */
        .reef-dashboard .hero-block .form-label {
            color: #cffafe;
            font-size: 0.6rem;
            text-transform: uppercase;
            letter-spacing: 0.1em;
        }

        .reef-dashboard .hero-block .form-control[readonly] {
            background-color: rgba(255, 255, 255, 0.12);
            border: 2px solid rgba(255, 255, 255, 0.35);
            color: #ffffff;
            font-weight: 800;
            box-shadow: none;
            padding: 0.3rem 0.6rem;
            font-size: 0.8rem;
        }

        .reef-dashboard .form-check-input {
            width: 1.1rem;
            height: 1.1rem;
            border-radius: 0.35rem;
            border: 2px solid #0891b2;
            accent-color: #0891b2;
            cursor: pointer;
        }

        .reef-dashboard .form-check-label {
            font-size: 0.85rem;
            font-weight: 800;
            color: #0f172a;
            cursor: pointer;
        }

        .reef-dashboard .step-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 1.6rem;
            height: 1.6rem;
            border-radius: 0.5rem;
            background: linear-gradient(135deg, #0891b2, #075985);
            color: #ffffff;
            font-weight: 900;
            font-size: 0.75rem;
            flex-shrink: 0;
            box-shadow: 0 3px 8px rgba(8, 145, 178, 0.4);
        }

        .reef-dashboard .section-card {
            background-color: #ffffff;
            border: 1.5px solid #e2e8f0;
            padding: 0.75rem;
            box-shadow: 0 4px 12px rgba(2, 10, 20, 0.05);
        }

        .reef-dashboard .brand-strip {
            background: linear-gradient(90deg, #06b6d4, #0891b2, #0369a1);
        }

        .reef-dashboard .btn-primary {
            color: #ffffff !important;
        }

        .reef-dashboard .booking-modal {
            width: 100%;
            max-width: 78rem;
            max-height: calc(100vh - 1.5rem);
        }

        .reef-dashboard .booking-modal-body {
            overflow-y: auto;
        }
    </style>

<div class="reef-dashboard">
<div class="booking-page text-slate-900 antialiased">

{{-- Page behind the popup just shows a launcher; the whole booking flow lives in the modal below --}}
<div class="booking-launcher flex items-center justify-center p-4">
    <button
        type="button"
        onclick="openBookingModal()"
        class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-cyan-600 to-sky-700 px-6 py-3 text-sm font-black text-white shadow-lg shadow-cyan-600/30 transition hover:from-cyan-700 hover:to-sky-800"
    >
        ⚓ New Boat Trip Booking
    </button>
</div>

{{-- ================= MAIN BOOKING MODAL (everything lives here) ================= --}}
<div
    id="bookingModal"
    class="fixed inset-0 z-40 hidden items-center justify-center bg-slate-950/70 p-3"
>
    <div class="booking-modal flex flex-col overflow-hidden rounded-2xl border border-white/10 bg-white shadow-[0_24px_70px_rgba(0,0,0,0.4)]">

        <div class="brand-strip h-1.5 w-full shrink-0"></div>

        <div class="booking-modal-body">

            {{-- ================= HEADER (unified block) ================= --}}
            <div class="hero-block relative shrink-0">

                {{-- Top row: title + booking id + close --}}
                <div class="relative flex flex-col gap-3 p-3 sm:flex-row sm:items-end sm:justify-between sm:p-4">
                    <div>
                        <p class="mb-1 flex items-center gap-2 text-[0.62rem] font-black uppercase tracking-[0.25em] text-cyan-100">
                            <span aria-hidden="true">⚓</span> Sea Trips Operations
                        </p>
                        <h2 class="text-xl font-black tracking-tight text-white sm:text-2xl">
                            New Boat Trip Booking
                        </h2>
                    </div>

                    <div class="flex items-center gap-3">
                        <div class="rounded-xl border border-white/30 bg-white/15 px-4 py-2 text-left backdrop-blur-sm">
                            <div class="text-[0.6rem] font-black uppercase tracking-widest text-cyan-50">
                                Booking ID
                            </div>
                            <div class="mt-0.5 text-lg font-black tracking-tight text-white">
                                {{ session('bookingId') }}
                            </div>
                        </div>

                        <button
                            type="submit"
                       onclick="closeCustomerModal()"
                           form="cancel-operation-form"
                            class="flex h-9 w-9 cursor-pointer  hover:bg-black text-white items-center justify-center rounded-full bg-white/15 text-2xl leading-none text-white transition hover:bg-white/25"
                            aria-label="Close"
                        >
                            &times;
                        </button>
                    </div>
                </div>

                {{-- Middle row: readonly trip context --}}
                <div class="relative grid grid-cols-1 gap-2 border-t border-white/20 px-3 py-2 sm:grid-cols-2 sm:px-4 lg:grid-cols-3">

                    <div>
                        <label class="form-label">Trip Name</label>
                        <input type="text" name="trip_name" class="form-control" value="{{ session('tripName') }}" readonly>
                    </div>

                    <div>
                        <label class="form-label">By Whom</label>
                        <input type="text" name="created_by" class="form-control" value="{{ auth()->user()->name ?? '' }}" readonly>
                    </div>

                    <div class="min-w-0 sm:col-span-2 lg:col-span-1">
                        <label class="form-label" for="customer_id">
                            Choose Existing Customer
                        </label>
                        <div class="flex min-w-0 items-center gap-2">
                            <select
                                name="customer_id"
                                id="customer_id"
                                form="save-operation-form"
                                class="form-select min-w-0 flex-1"
                            >
                                <option value="">{{ __('بدون عميل') }}</option>
                                @foreach($customersList as $customer)
                                    <option
                                        value="{{ $customer->id }}"
                                        @selected((string) old('customer_id', $operation->customer_id) === (string) $customer->id)
                                    >
                                        {{ $customer->name }}@if(filled($customer->email)) — {{ $customer->email }}@endif
                                    </option>
                                @endforeach
                            </select>
                            <button
                                type="button"
                                id="add-customer-button"
                                onclick="openCustomerModal()"
                                class="inline-flex shrink-0 items-center justify-center gap-1 rounded-xl bg-white px-3 py-2 text-xs font-black text-cyan-800 shadow-md shadow-black/10 transition hover:bg-cyan-50 focus:outline-none focus:ring-4 focus:ring-white/40"
                            >
                                <span aria-hidden="true">＋</span> Add Customer
                            </button>
                        </div>
                        <p class="mt-1 text-[0.68rem] font-semibold text-cyan-100">
                            {{ __('سيتم إرسال رابط التذكرة إلى بريد العميل المختار.') }}
                        </p>
                        @error('customer_id')
                            <p class="mt-1 rounded-md border border-red-200 bg-red-50 px-2 py-1 text-xs font-black text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                </div>

                @if(session('success'))
                    <div class="relative border-t border-white/20 px-3 py-2 sm:px-4">
                        <div class="rounded-lg border border-emerald-300/50 bg-emerald-500/20 px-3 py-1.5 text-xs font-bold text-emerald-50">
                            {{ session('success') }}
                        </div>
                    </div>
                @endif
            </div>

            {{-- ================= NESTED CUSTOMER MODAL ================= --}}
            <div
                id="customerModal"
                class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/70 px-4"
            >
                <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white shadow-2xl">

                    <div class="brand-strip h-1.5 w-full"></div>

                    <div class="p-5">
                        <div class="mb-4 flex items-center justify-between">
                            <h2 class="text-lg font-black text-slate-950">
                                Add Customer
                            </h2>
                            <button
                                type="button"
                                onclick="closeCustomerModal()"
                                class="flex h-8 w-8 items-center justify-center rounded-full text-slate-500 transition hover:bg-slate-100 hover:text-slate-900 text-xl leading-none"
                            >
                                &times;
                            </button>
                        </div>

                        @if (session('customer_form') && session('error'))
                            <div class="mb-4 flex items-center gap-3 rounded-xl border-2 border-red-500 bg-red-100 p-3 text-xs font-black text-red-800 shadow-sm" role="alert" aria-live="assertive">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-red-600 text-sm text-white" aria-hidden="true">!</span>
                                {{ session('error') }}
                            </div>
                        @endif

                        <form action="{{ route('store.Customer') }}" method="POST">
                            @csrf

                            <div class="mb-3">
                                <label class="form-label">Name</label>
                                <input type="text" name="name" required class="form-control @error('name') border-red-600 bg-red-50 @enderror" value="{{ old('name') }}" placeholder="Customer name">
                                @error('name')
                                    <p class="mt-1 rounded-md border border-red-200 bg-red-50 px-2 py-1 text-xs font-black text-red-700" role="alert">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Email</label>
                                <input type="email" name="email" class="form-control @error('email') border-red-600 bg-red-50 @enderror" value="{{ old('email') }}" placeholder="customer@example.com">
                                @error('email')
                                    <p class="mt-1 rounded-md border border-red-200 bg-red-50 px-2 py-1 text-xs font-black text-red-700" role="alert">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Phone</label>
                                <input type="text" name="phone" class="form-control @error('phone') border-red-600 bg-red-50 @enderror" value="{{ old('phone') }}" placeholder="Phone number">
                                @error('phone')
                                    <p class="mt-1 rounded-md border border-red-200 bg-red-50 px-2 py-1 text-xs font-black text-red-700" role="alert">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Address</label>
                                <input type="text" name="address" class="form-control" value="{{ old('address') }}" placeholder="Customer address">
                            </div>

                            <div class="mb-5">
                                <label class="form-label">Notes</label>
                                <textarea name="notes" rows="2" class="form-control" placeholder="Notes...">{{ old('notes') }}</textarea>
                            </div>

                            <div class="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onclick="closeCustomerModal()"
                                    class="rounded-lg border-2 border-slate-300 bg-white px-4 py-2 text-xs font-bold text-slate-700 transition hover:border-slate-400 hover:bg-slate-50"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    class="btn-primary rounded-lg bg-cyan-600 px-4 py-2 text-xs font-black shadow-md shadow-cyan-600/25 transition hover:bg-cyan-700"
                                >
                                    Save Customer
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <script>
                function openCustomerModal() {
                    document.getElementById('customerModal').classList.remove('hidden');
                    document.getElementById('customerModal').classList.add('flex');
                }
                function closeCustomerModal() {
                    document.getElementById('customerModal').classList.add('hidden');
                    document.getElementById('customerModal').classList.remove('flex');
                }

                const customerSelect = document.getElementById('customer_id');
                const addCustomerButton = document.getElementById('add-customer-button');

                if (customerSelect && addCustomerButton) {
                    const syncAddCustomerButton = () => {
                        addCustomerButton.classList.toggle('hidden', customerSelect.value !== '');
                    };

                    customerSelect.addEventListener('change', syncAddCustomerButton);
                    syncAddCustomerButton();
                }

                @if (session('customer_form'))
                    openCustomerModal();
                @endif
            </script>


@if(session('error'))
    <div class="mx-3 mt-3 rounded-lg border-2 border-red-300 bg-red-50 p-3 text-red-800 sm:mx-4">
        <div class="flex items-start gap-2">
            <span class="text-base">⚠️</span>

            <div>
                <h4 class="text-sm font-black">
                    Error
                </h4>

                <p class="mt-0.5 text-xs font-semibold">
                    {{ session('error') }}
                </p>
            </div>
        </div>
    </div>
@endif


@if($errors->any())
    <div class="mx-3 mt-3 rounded-lg border-2 border-red-300 bg-red-50 p-3 text-red-800 sm:mx-4">
        <h4 class="text-sm font-black">
            Please fix the following errors:
        </h4>

        <ul class="mt-1 list-inside list-disc text-xs font-semibold">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif


@php
    $tenderMethodOptions = collect($paymentMethods ?? [])->map(function ($method) {
        $value = (string) data_get($method, 'value', data_get($method, 'code', is_scalar($method) ? $method : ''));
        return ['value' => $value, 'label' => (string) data_get($method, 'label', data_get($method, 'name', $value))];
    })->values();
    $tenderCurrencyOptions = collect($currencies ?? session('currencies', []))->map(function ($currency) {
        $id = (string) data_get($currency, 'id');
        return [
            'id' => $id,
            'code' => (string) data_get($currency, 'code'),
            'exchange_rate' => (float) data_get($currency, 'exchange_rate', 0),
            'label' => trim((string) data_get($currency, 'name').' ('.(string) data_get($currency, 'code').')'),
        ];
    })->values();
    $initialTenders = old('tenders', []);
    $initialTenders = is_array($initialTenders) ? array_values($initialTenders) : [];
@endphp
<form
    id="save-operation-form"
    action="{{ route('save.operations') }}"
    method="POST"
    class="space-y-2 p-2 sm:p-3"
>
    @csrf
    <input type="hidden" name="method_payment" id="method_payment" value="{{ old('method_payment', 'credit') }}">
    <input type="hidden" name="paid" id="paid" value="{{ old('paid', 0) }}">

    {{-- Two-column layout so both halves of the form share the width instead of stacking --}}
    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">

        {{-- LEFT COLUMN --}}
        <div class="space-y-2">

            {{-- ================= TRIP INFO ================= --}}

            <div class="section-card rounded-xl p-3">

                <div class="mb-2 flex items-center gap-2">

                    <span class="step-badge">1</span>

                    <div>
                        <p class="text-[0.58rem] font-black uppercase tracking-[0.2em] text-cyan-700">
                            Step 1
                        </p>

                        <h3 class="text-sm font-black tracking-tight text-slate-950">
                            Trip Information
                        </h3>
                    </div>

                </div>


                <div class="grid grid-cols-1 gap-2 md:grid-cols-12">

                    {{-- Trip Date --}}
                    <div class="md:col-span-3">

                        <label class="form-label">
                            Trip Date
                        </label>

                        <input
                            type="date"
                            name="trip_date"
                            class="form-control"
                            value="{{ old('trip_date', date('Y-m-d')) }}"
                        >

                    </div>


                    {{-- Trip Time --}}
                    <div class="md:col-span-3">

                        <label class="form-label">
                            Trip Time
                        </label>

                        <input
                            type="time"
                            name="trip_time"
                            class="form-control"
                            value="{{ old('trip_time', date('H:i')) }}"
                        >

                    </div>


                    {{-- Company --}}
                    <div class="md:col-span-6">

                        <label
                            class="form-label"
                            for="company_id"
                        >
                            Company
                        </label>

                        <select
                            name="company_id"
                            id="company_id"
                            class="form-select"
                            required
                        >

                            @foreach(session('companies', []) as $company)

                                <option
                                    value="{{ data_get($company, 'id') }}"
                                    {{ (int) old('company_id', session('company_id', 1)) === (int) data_get($company, 'id') ? 'selected' : '' }}
                                >
                                    {{ data_get($company, 'name') }}
                                </option>

                            @endforeach

                        </select>

                        <p
                            id="company-error"
                            class="mt-1 hidden rounded-md border border-red-200 bg-red-50 px-2 py-1 text-xs font-black text-red-700"
                            role="alert"
                        ></p>

                    </div>

                </div>

            </div>



            {{-- ================= CUSTOMER ================= --}}

            <div class="section-card rounded-xl p-3">

                <div class="mb-2 flex items-center gap-2">

                    <span class="step-badge">2</span>

                    <div>
                        <p class="text-[0.58rem] font-black uppercase tracking-[0.2em] text-cyan-700">
                            Step 2
                        </p>

                        <h3 class="text-sm font-black tracking-tight text-slate-950">
                            Guest Information
                        </h3>
                    </div>

                </div>


                <div class="grid grid-cols-1 gap-2 md:grid-cols-12">

                    {{-- Adults --}}
                    <div class="md:col-span-4">

                        <label class="form-label">
                            Adults
                        </label>

                        <input
                            type="number"
                            name="adults"
                            class="form-control"
                            value="{{ old('adults', 0) }}"
                            min="0"
                        >

                    </div>


                    {{-- Children --}}
                    <div class="md:col-span-4">

                        <label class="form-label">
                            Children
                        </label>

                        <input
                            type="number"
                            name="children"
                            class="form-control"
                            value="{{ old('children', 0) }}"
                            min="0"
                        >

                    </div>


                    {{-- Infants --}}
                    <div class="md:col-span-4">

                        <label class="form-label">
                            Infants
                        </label>

                        <input
                            type="number"
                            name="info"
                            class="form-control"
                            value="{{ old('info', 0) }}"
                            min="0"
                        >

                    </div>

                </div>

            </div>



            {{-- ================= HOTEL ================= --}}

            <div class="section-card rounded-xl p-3">

                <div class="mb-2 flex items-center gap-2">

                    <span class="step-badge">3</span>

                    <div>
                        <p class="text-[0.58rem] font-black uppercase tracking-[0.2em] text-cyan-700">
                            Step 3
                        </p>

                        <h3 class="text-sm font-black tracking-tight text-slate-950">
                            Hotel &amp; Pickup
                        </h3>
                    </div>
                    <button
                        type="button"
                        id="without-transfer-toggle"
                        class="ml-auto inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-xs font-black text-slate-700 transition hover:border-slate-400 hover:bg-slate-100"
                        aria-pressed="{{ old('without_transfer') ? 'true' : 'false' }}"
                    >
                        <span id="without-transfer-icon">○</span>
                        بدون ترانسفير
                    </button>
                    <input type="hidden" name="without_transfer" id="without_transfer" value="{{ old('without_transfer') ? '1' : '0' }}">

                </div>


                <div id="hotel-pickup-fields" class="grid grid-cols-1 gap-2 md:grid-cols-12">

                    {{-- Hotel --}}
                    <div class="md:col-span-6">

                        <label class="form-label">
                            Hotel
                        </label>

                        <input
                            type="text"
                            name="hotel_name"
                            class="form-control"
                            id="hotel_name"
                            list="hotel-options"
                            placeholder="Select or type a hotel name"
                            autocomplete="off"
                            required
                            value="{{ old('hotel_name') }}"
                        >
                        <p class="mt-1 text-xs text-slate-500">
                            Select a listed hotel or type a hotel name. A pickup time is required for manual hotels when transfer is enabled.
                        </p>

                        <input
                            type="hidden"
                            name="hotel_id"
                            id="hotel_id"
                            value="{{ old('hotel_id') }}"
                        >


                        <datalist id="hotel-options">

                            @foreach(session('hotels', []) as $hotel)

                                <option
                                    value="{{ $hotel['name'] }}"
                                    data-hotel-id="{{ $hotel['id'] }}"
                                    data-pickup-time="{{ $hotel['pickup_time'] ?? '' }}"
                                ></option>

                            @endforeach

                        </datalist>

                    </div>


                    {{-- Pickup Time --}}
                    <div id="pickup-time-field" class="md:col-span-6">

                        <label class="form-label">
                            Pickup Time
                        </label>

                        <input
                            type="time"
                            name="pick_time"
                            class="form-control"
                            id="pick_time"
                            value="{{ old('pick_time') }}"
                        >

                    </div>

                </div>

            </div>

        </div>


        {{-- RIGHT COLUMN --}}
        <div class="space-y-2">

            {{-- ================= EXTRAS ================= --}}

            {{-- Step 4: Extra Services --}}
            <div class="section-card rounded-xl p-3">

                {{-- Header --}}
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">

                    <div class="flex items-center gap-2">

                        <span class="step-badge">4</span>

                        <div>
                            <p class="text-[0.58rem] font-black uppercase tracking-[0.2em] text-cyan-700">
                                Step 4
                            </p>

                            <h3 class="text-sm font-black tracking-tight text-slate-950">
                                Extra Services
                            </h3>
                        </div>

                    </div>

                    {{-- Enable Extras Toggle --}}
                    <label
                        for="enableExtras"
                        class="flex cursor-pointer items-center gap-2 rounded-lg border-2 border-slate-200 bg-slate-50 px-3 py-1.5 transition hover:border-cyan-400 hover:bg-cyan-50"
                    >

                        <span class="text-xs font-bold text-slate-700">
                            Add Extras
                        </span>

                        {{-- Hidden value --}}
                        <input
                            type="hidden"
                            name="enable_extras"
                            value="0"
                        >

                        {{-- Checkbox --}}
                        <div class="relative">
                            <input
                                type="checkbox"
                                name="enable_extras"
                                value="1"
                                id="enableExtras"
                                class="peer sr-only"
                                {{ old('enable_extras') ? 'checked' : '' }}
                            >

                            <div class="h-6 w-10 rounded-full bg-slate-300 transition-all duration-300 peer-checked:bg-cyan-500 peer-focus:ring-4 peer-focus:ring-cyan-100">
                            </div>

                            <div class="absolute left-1 top-1 h-4 w-4 rounded-full bg-white shadow-md transition-all duration-300 peer-checked:translate-x-4">
                            </div>
                        </div>

                    </label>

                </div>


                {{-- Extras Container --}}
                <div
                    id="extrasContainer"
                    class="{{ old('enable_extras') ? '' : 'hidden' }} max-h-28 overflow-y-auto border-t border-slate-200 pt-3"
                >

                    {{-- Extras Grid --}}
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">

                        @foreach(session('exterTrips', []) as $extra)

                            <label
                                for="extra{{ $extra['id'] }}"
                                class="group flex cursor-pointer items-center justify-between gap-2 rounded-lg border-2 border-slate-200 bg-slate-50 p-2 transition hover:border-cyan-400 hover:bg-cyan-50"
                            >

                                <div class="flex min-w-0 items-center gap-2">

                                    <input
                                        class="extra-checkbox h-4 w-4 cursor-pointer rounded-md border-2 border-slate-300 text-cyan-600 focus:ring-cyan-500"
                                        type="checkbox"
                                        name="extras[]"
                                        value="{{ $extra['id'] }}"
                                        data-extra="{{ $extra['price'] }}"
                                        id="extra{{ $extra['id'] }}"
                                        {{ in_array($extra['id'], old('extras', [])) ? 'checked' : '' }}
                                    >

                                    <p class="truncate text-xs font-bold text-slate-700 group-hover:text-cyan-700">
                                        {{ $extra['name'] }}
                                    </p>

                                </div>


                                <span class="shrink-0 rounded-md bg-white px-2 py-1 text-xs font-black text-cyan-600 ring-1 ring-slate-200">
                                    {{ number_format((float) $extra['price'], 2) }}
                                </span>

                            </label>

                        @endforeach

                    </div>

                </div>

                <div
                    id="extras-total-summary"
                    class="{{ old('enable_extras') ? '' : 'hidden' }} mt-2 rounded-lg border border-cyan-200 bg-cyan-50 p-3 text-sm text-cyan-950"
                    aria-live="polite"
                ></div>


                {{-- Currency --}}
                <div class="mt-3 border-t border-slate-200 pt-3">

                    <label
                        for="currency_id"
                        class="form-label"
                    >
                        Currency
                    </label>

                    <select
                        name="currency_id"
                        id="currency_id"
                        class="form-select md:w-1/2"
                    >

                        <option value="">
                            Select Currency
                        </option>

                        @foreach($currencies ?? session('currencies', []) as $currency)

                            <option
                                value="{{ $currency['id'] }}"
                                data-rate="{{ $currency['exchange_rate'] }}"
                                data-symbol="{{ $currency['symbol'] ?? $currency['code'] }}"
                                {{ (string) old(
                                    'currency_id',
                                    $currency['code'] === 'EGP'
                                        ? $currency['id']
                                        : ''
                                ) === (string) $currency['id']
                                    ? 'selected'
                                    : ''
                                }}
                            >
                                {{ $currency['name'] }}
                                ({{ $currency['code'] }})
                            </option>

                        @endforeach

                    </select>

                </div>

            </div>



            {{-- ================= PRICE ================= --}}

            <div class="section-card rounded-xl p-3">

                <div class="mb-2 flex items-center gap-2">

                    <span class="step-badge">5</span>

                    <div>
                        <p class="text-[0.58rem] font-black uppercase tracking-[0.2em] text-cyan-700">
                            Step 5
                        </p>

                        <h3 class="text-sm font-black tracking-tight text-slate-950">
                            Price
                        </h3>
                    </div>

                </div>


                <div class="grid grid-cols-1 gap-2 md:grid-cols-12">

                    {{-- Price --}}
                    <div class="md:col-span-4">

                        <label class="form-label">
                            Price
                        </label>

                        <input
                            type="number"
                            id="price"
                            name="price"
                            class="form-control"
                            value="{{ old('price', 0) }}"
                            step="0.01"
                            readonly
                        >

                    </div>


                    {{-- Extra --}}
                    <div class="md:col-span-4">

                        <label class="form-label">
                            Extra
                        </label>

                        <input
                            type="number"
                            id="extra"
                            name="extra"
                            class="form-control"
                            value="{{ old('extra', 0) }}"
                            step="0.01"
                            readonly
                        >

                    </div>


                    {{-- Discount --}}
                    <div class="md:col-span-4">

                        <label class="form-label">
                            Discount
                        </label>

                        <input
                            type="number"
                            id="discount"
                            name="discount"
                            class="form-control"
                            value="{{ old('discount', 0) }}"
                            step="0.01"
                        >

                    </div>

                </div>


                <div class="mt-2 grid grid-cols-1 gap-2 md:grid-cols-12">

                    {{-- Tax --}}
                    <div class="md:col-span-4">

                        <label
                            class="form-label"
                            for="rate_tax"
                        >
                            Tax (%)
                        </label>

                        <input
                            type="number"
                            id="rate_tax"
                            name="rate_tax"
                            class="form-control"
                            value="{{ old('rate_tax', 0) }}"
                            min="0"
                            step="0.01"
                        >

                    </div>


                </div>

            </div>



            {{-- ================= TOTAL ================= --}}

            <div class="relative overflow-hidden rounded-xl border-2 border-cyan-300 bg-gradient-to-br from-cyan-50 to-sky-50 p-3">

                <svg
                    class="pointer-events-none absolute -bottom-4 -right-4 h-16 w-16 text-cyan-300/50"
                    viewBox="0 0 24 24"
                    fill="currentColor"
                >
                    <path d="M12 2c-1 3-1 5 0 8 1-3 1-5 0-8zM3 13c4 3 14 3 18 0-1 5-8 9-9 9s-8-4-9-9z"/>
                </svg>


                <div class="relative grid grid-cols-1 items-center gap-3 sm:grid-cols-2">

                    {{-- Total --}}
                    <div>

                        <span class="text-[0.58rem] font-black uppercase tracking-[0.2em] text-cyan-800">
                            Total
                        </span>

                        <div class="mt-1 text-2xl font-black tracking-tight text-slate-950">

                            <span id="total">
                                {{ old('amount_total', '0.00') }}
                            </span>

                        </div>

                    </div>


                </div>

            </div>

            <section class="mt-3 rounded-xl border border-slate-200 bg-white p-3" aria-labelledby="initial-tenders-heading">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 id="initial-tenders-heading" class="text-sm font-black text-slate-900">Initial payment tenders</h3>
                        <p class="mt-1 text-xs text-slate-600">Add one row per tender. Leave the list empty to create this booking as credit/unpaid. Totals are shown separately for each currency.</p>
                    </div>
                    <button id="add-initial-tender" type="button" class="rounded-lg border border-cyan-700 px-3 py-2 text-xs font-bold text-cyan-800 hover:bg-cyan-50 focus:outline-none focus:ring-2 focus:ring-cyan-600" {{ $tenderMethodOptions->isEmpty() || $tenderCurrencyOptions->isEmpty() ? 'disabled' : '' }}>Add tender</button>
                </div>
                @if($tenderMethodOptions->isEmpty() || $tenderCurrencyOptions->isEmpty())
                    <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">Payment method and currency options have not been provided. No tender options were invented.</p>
                @endif
                @if($errors->has('tenders') || collect($errors->keys())->contains(fn ($key) => str_starts_with($key, 'tenders.')))
                    <p class="mt-3 rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm font-bold text-rose-900" role="alert">{{ $errors->first('tenders') ?: __('يرجى مراجعة صفوف التحصيل.') }}</p>
                @endif
                <div id="initial-tender-rows" class="mt-3 space-y-3"></div>
                <div id="initial-tender-totals" class="mt-3 space-y-1 text-sm font-bold text-slate-700" aria-live="polite"></div>
            </section>

        </div>

    </div>



    {{-- ================= ACTIONS ================= --}}

    <div class="flex flex-col-reverse gap-2 border-t-2 border-slate-200 pt-3 sm:flex-row sm:justify-end">

        {{-- Cancel --}}
        <button
            type="submit"
            form="cancel-operation-form"
            class="rounded-lg border-2 border-slate-300 bg-white px-5 py-2 text-xs font-black text-slate-700 transition hover:border-slate-400 hover:bg-slate-50"
        >
            Cancel
        </button>


        {{-- Save --}}
        <button
            type="submit"
            class="btn-primary rounded-lg bg-gradient-to-r from-cyan-600 to-sky-700 px-6 py-2 text-xs font-black shadow-md shadow-cyan-600/30 transition hover:from-cyan-700 hover:to-sky-800 focus:outline-none focus:ring-4 focus:ring-cyan-300/40"
        >
            ⚓ Save Booking
        </button>

    </div>

</form>

<script>
(() => {
    const methods = @json($tenderMethodOptions);
    const currencies = @json($tenderCurrencyOptions);
    const initialTenders = @json($initialTenders);
    const overpaymentMessage = @json(__('إجمالي الدفعات بعد تحويل العملات: :converted :currency. المتبقي على الحجز: :remaining :currency. الزيادة: :excess :currency. قلّل مبالغ دفعة واحدة أو أكثر بمقدار الزيادة على الأقل ثم أعد المحاولة.'));
    const remainingMessage = @json(__('إجمالي الدفعات بعد التحويل: :converted :currency. المتبقي على الحجز بعد الدفع: :remaining :currency.'));
    const rows = document.getElementById('initial-tender-rows');
    const totals = document.getElementById('initial-tender-totals');
    const addButton = document.getElementById('add-initial-tender');
    if (!rows || !totals || !addButton) return;
    let nextIndex = 0;
    const formatMessage = (template, values) => Object.entries(values).reduce(
        (message, [key, value]) => message.split(`:${key}`).join(value),
        template,
    );

    function makeSelect(field, labelText, options, selected, index) {
        const wrapper = document.createElement('div');
        const id = `initial-tender-${index}-${field}`;
        const label = document.createElement('label');
        label.htmlFor = id;
        label.className = 'form-label';
        label.textContent = labelText;
        const select = document.createElement('select');
        select.id = id;
        select.name = `tenders[${index}][${field}]`;
        select.required = true;
        select.className = 'form-select';
        const placeholder = new Option(field === 'payment_method' ? 'Select method' : 'Select currency', '');
        select.add(placeholder);
        options.forEach(option => select.add(new Option(option.label, field === 'payment_method' ? option.value : option.id)));
        select.value = String(selected || '');
        select.addEventListener('change', updateTotals);
        wrapper.append(label, select);
        return wrapper;
    }

    function addRow(tender) {
        const index = nextIndex++;
        const row = document.createElement('fieldset');
        row.className = 'grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-3';
        const legend = document.createElement('legend');
        legend.className = 'px-1 text-xs font-bold text-slate-600';
        legend.textContent = `Tender ${index + 1}`;
        row.append(legend);
        row.append(makeSelect('payment_method', 'Payment method', methods, tender.payment_method, index));
        row.append(makeSelect('currency_id', 'Tender currency', currencies, tender.currency_id, index));

        const amountWrap = document.createElement('div');
        const amountId = `initial-tender-${index}-amount`;
        const amountLabel = document.createElement('label');
        amountLabel.htmlFor = amountId;
        amountLabel.className = 'form-label';
        amountLabel.textContent = 'Amount';
        const amount = document.createElement('input');
        amount.id = amountId;
        amount.type = 'number';
        amount.name = `tenders[${index}][amount]`;
        amount.min = '0.01';
        amount.step = '0.01';
        amount.required = true;
        amount.value = tender.amount || '';
        amount.className = 'form-control';
        amount.addEventListener('input', updateTotals);
        amountWrap.append(amountLabel, amount);
        row.append(amountWrap);

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'justify-self-start rounded-lg border border-rose-300 px-3 py-2 text-xs font-bold text-rose-800 hover:bg-rose-50 focus:outline-none focus:ring-2 focus:ring-rose-600 sm:col-span-3';
        remove.textContent = 'Remove tender';
        remove.addEventListener('click', () => { row.remove(); updateTotals(); });
        row.append(remove);
        rows.append(row);
        updateTotals();
    }

    function updateTotals() {
        const sums = new Map();
        const tenderRows = Array.from(rows.querySelectorAll('fieldset'));
        const roundMoney = value => Math.round((value + Number.EPSILON) * 100) / 100;
        let convertedBookingTotal = 0;
        let hasIncompleteTender = false;
        let hasInvalidRate = false;
        const totalElement = document.getElementById('total');
        const bookingNativeTotal = Number.parseFloat((totalElement?.textContent || '').replace(/,/g, '').trim());
        const bookingCurrencySelect = document.getElementById('currency_id');
        const bookingCurrency = bookingCurrencySelect?.selectedOptions[0];
        const bookingCurrencyRate = Number(bookingCurrency?.dataset.rate);
        const bookingTotalEgp = roundMoney(bookingNativeTotal * bookingCurrencyRate);
        const bookingRate = bookingTotalEgp / bookingNativeTotal;
        const hasInvalidBookingRate = !Number.isFinite(bookingNativeTotal)
            || bookingNativeTotal <= 0
            || !Number.isFinite(bookingCurrencyRate)
            || bookingCurrencyRate <= 0
            || bookingTotalEgp <= 0;
        tenderRows.forEach(row => {
            const methodSelect = row.querySelector('select[name$="[payment_method]"]');
            const currencySelect = row.querySelector('select[name$="[currency_id]"]');
            const amountInput = row.querySelector('input[type="number"]');
            const rawAmount = amountInput?.value.trim() || '';
            const amount = Number(rawAmount);
            if (!methodSelect?.value
                || !currencySelect?.value
                || !rawAmount
                || !Number.isFinite(amount)
                || amount <= 0) {
                hasIncompleteTender = true;
                return;
            }
            const selected = currencySelect.options[currencySelect.selectedIndex];
            const label = selected ? selected.textContent : currencySelect.value;
            sums.set(label, (sums.get(label) || 0) + amount);
            const currency = currencies.find(option => String(option.id) === String(currencySelect.value));
            const rate = Number(currency?.exchange_rate);
            if (!Number.isFinite(rate) || rate <= 0) {
                hasInvalidRate = true;
                return;
            }
            if (!hasInvalidBookingRate) {
                const tenderAmount = roundMoney(amount);
                convertedBookingTotal += roundMoney((tenderAmount * rate) / bookingRate);
            }
        });
        totals.replaceChildren();
        if (!tenderRows.length) {
            const empty = document.createElement('p');
            empty.textContent = 'No tenders entered — booking will be unpaid/credit.';
            totals.append(empty);
            return;
        }
        sums.forEach((amount, currency) => {
            const line = document.createElement('p');
            line.textContent = `${currency}: ${amount.toFixed(2)}`;
            totals.append(line);
        });
        if (hasIncompleteTender) {
            const warning = document.createElement('p');
            warning.className = 'mt-2 text-amber-800';
            warning.textContent = 'Complete the payment method, currency, and amount for each tender row.';
            totals.append(warning);
            return;
        }
        if (hasInvalidRate || hasInvalidBookingRate) {
            const warning = document.createElement('p');
            warning.className = 'mt-2 text-rose-800';
            warning.textContent = 'Cannot calculate the payment total because the booking total or a currency exchange rate is invalid.';
            totals.append(warning);
            return;
        }
        convertedBookingTotal = roundMoney(convertedBookingTotal);
        const remainingBookingAmount = bookingNativeTotal - convertedBookingTotal;
        const bookingCurrencyLabel = bookingCurrency?.textContent.trim() || 'booking currency';
        const isOverpayment = remainingBookingAmount < -0.001;
        const balanceLine = document.createElement('p');
        balanceLine.className = isOverpayment
            ? 'mt-2 rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm font-bold text-rose-900'
            : 'mt-2 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm font-bold text-emerald-900';
        balanceLine.setAttribute('role', isOverpayment ? 'alert' : 'status');
        balanceLine.textContent = isOverpayment
            ? formatMessage(overpaymentMessage, {
                converted: convertedBookingTotal.toFixed(2),
                currency: bookingCurrencyLabel,
                remaining: bookingNativeTotal.toFixed(2),
                excess: Math.abs(remainingBookingAmount).toFixed(2),
            })
            : formatMessage(remainingMessage, {
                converted: convertedBookingTotal.toFixed(2),
                currency: bookingCurrencyLabel,
                remaining: Math.max(0, remainingBookingAmount).toFixed(2),
            });
        totals.append(balanceLine);
    }

    addButton.addEventListener('click', () => addRow({}));
    initialTenders.forEach(tender => addRow(tender || {}));
    updateTotals();
    const bookingTotal = document.getElementById('total');
    if (bookingTotal) {
        new MutationObserver(updateTotals).observe(bookingTotal, {
            childList: true,
            characterData: true,
            subtree: true,
        });
    }
    document.getElementById('currency_id')?.addEventListener('change', updateTotals);
})();
</script>

            <form id="cancel-operation-form" action="{{ route('cancel.operations') }}" method="POST" class="hidden">
                @csrf
            </form>

        </div>
        {{-- /.booking-modal-body --}}

    </div>
    {{-- /.booking-modal --}}

</div>
{{-- /#bookingModal --}}


<script>
    function openBookingModal() {
        document.getElementById('bookingModal').classList.remove('hidden');
        document.getElementById('bookingModal').classList.add('flex');
    }
    function closeBookingModal() {
        document.getElementById('bookingModal').classList.add('hidden');
        document.getElementById('bookingModal').classList.remove('flex');
    }

    document.addEventListener('DOMContentLoaded', function () {

        // Open automatically — this page's whole purpose is the booking popup,
        // and it also needs to reopen itself after a validation error or
        // after the "Add Customer" sub-form redirects back.
        openBookingModal();

        /*
        |--------------------------------------------------------------------------
        | Extras
        |--------------------------------------------------------------------------
        */

        const enableExtras = document.getElementById('enableExtras');
        const extrasContainer = document.getElementById('extrasContainer');
        const extrasTotalSummary = document.getElementById('extras-total-summary');
        const extraAmount = document.getElementById('extra');
        const currencySelect = document.getElementById('currency_id');
        const guestInputs = ['adults', 'children', 'info']
            .map(name => document.querySelector(`[name="${name}"]`));

        function updateExtraAmount() {
            if (!extraAmount) return;

            const guestCount = guestInputs.reduce(
                (total, input) => total + (input ? Number(input.value) || 0 : 0),
                0
            );
            const selectedCurrency = currencySelect
                ? currencySelect.selectedOptions[0]
                : null;
            const exchangeRate = Number(selectedCurrency?.dataset.rate) || 1;
            const currencySymbol = selectedCurrency?.dataset.symbol
                || selectedCurrency?.textContent.trim()
                || '';
            const checkedExtras = Array.from(
                document.querySelectorAll('.extra-checkbox:checked')
            );
            const amount = checkedExtras.reduce((total, checkbox) => {
                const unitPrice = Math.round(
                    (Number(checkbox.dataset.extra) / exchangeRate) * 100
                ) / 100;
                return total + Math.round(unitPrice * guestCount * 100) / 100;
            }, 0);

            extraAmount.value = amount.toFixed(2);
            if (extrasTotalSummary) {
                extrasTotalSummary.replaceChildren();

                const heading = document.createElement('p');
                heading.className = 'font-bold';
                heading.textContent = `إجمالي الإضافات: ${amount.toFixed(2)} ${currencySymbol}`;
                extrasTotalSummary.append(heading);

                checkedExtras.forEach(checkbox => {
                    const unitPrice = Math.round(
                        (Number(checkbox.dataset.extra) / exchangeRate) * 100
                    ) / 100;
                    const lineTotal = Math.round(unitPrice * guestCount * 100) / 100;
                    const extraName = checkbox.closest('label')
                        ?.querySelector('p')
                        ?.textContent
                        ?.trim() || '';
                    const line = document.createElement('p');
                    line.textContent = `${extraName}: ${unitPrice.toFixed(2)} × ${guestCount} = ${lineTotal.toFixed(2)} ${currencySymbol}`;
                    extrasTotalSummary.append(line);
                });
            }

            window.calculateTotal?.();
        }

        guestInputs.forEach(input => input?.addEventListener('input', updateExtraAmount));
        document.querySelectorAll('.extra-checkbox').forEach(checkbox => {
            checkbox.addEventListener('change', updateExtraAmount);
        });
        currencySelect?.addEventListener('change', updateExtraAmount);
        updateExtraAmount();

        if (enableExtras && extrasContainer) {

            function toggleExtras() {

                if (enableExtras.checked) {

                    extrasContainer.classList.remove('hidden');
                    extrasTotalSummary?.classList.remove('hidden');

                } else {

                    extrasContainer.classList.add('hidden');
                    extrasTotalSummary?.classList.add('hidden');
                    document.querySelectorAll('.extra-checkbox').forEach(checkbox => {
                        checkbox.checked = false;
                    });

                }

                updateExtraAmount();
            }

            enableExtras.addEventListener('change', toggleExtras);

            // Restore state after validation/error
            toggleExtras();
        }


        /*
        |--------------------------------------------------------------------------
        | Hotel
        |--------------------------------------------------------------------------
        */

        const hotelName = document.getElementById('hotel_name');
        const hotelId = document.getElementById('hotel_id');
        const pickupTime = document.getElementById('pick_time');
        const withoutTransfer = document.getElementById('without_transfer');
        const withoutTransferToggle = document.getElementById('without-transfer-toggle');
        const withoutTransferIcon = document.getElementById('without-transfer-icon');
        const pickupTimeField = document.getElementById('pickup-time-field');

        const hotelOptions = document.querySelectorAll(
            '#hotel-options option'
        );

        function syncWithoutTransfer() {
            const enabled = withoutTransfer && withoutTransfer.value === '1';

            if (withoutTransferToggle) {
                withoutTransferToggle.setAttribute('aria-pressed', enabled ? 'true' : 'false');
                withoutTransferToggle.classList.toggle('border-rose-400', enabled);
                withoutTransferToggle.classList.toggle('bg-rose-50', enabled);
                withoutTransferToggle.classList.toggle('text-rose-800', enabled);
                if (withoutTransferIcon) withoutTransferIcon.textContent = enabled ? '✓' : '○';
            }

            if (pickupTimeField) {
                pickupTimeField.classList.toggle('hidden', enabled);
            }

            if (enabled && pickupTime) {
                pickupTime.value = '';
            }
        }

        if (withoutTransferToggle) {
            withoutTransferToggle.addEventListener('click', function () {
                withoutTransfer.value = withoutTransfer.value === '1' ? '0' : '1';
                syncWithoutTransfer();
            });
        }
        syncWithoutTransfer();

        if (hotelName) {

            hotelName.addEventListener('input', function () {

                const selectedHotel = Array.from(hotelOptions)
                    .find(option => option.value === this.value);

                if (selectedHotel) {

                    hotelId.value =
                        selectedHotel.dataset.hotelId || '';

                    pickupTime.value =
                        selectedHotel.dataset.pickupTime?.slice(0, 5) || '';

                } else {

                    if (hotelId.value) {
                        pickupTime.value = '';
                    }

                    hotelId.value = '';

                }

            });
        }

    });
</script>

@php
    $pricesCompany = session('prices_company');

    $bookingPrices = [
        'adult' => (float) data_get($pricesCompany, 'price_adult', 0),
        'child' => (float) data_get($pricesCompany, 'price_child', 0),
        'infant' => (float) data_get($pricesCompany, 'price_infant', 0),
    ];
@endphp

<script>
    window.bookingPrices = @json($bookingPrices);
    window.currencies = @json($currencies);
    window.companyPricesUrl = @json(route('company.prices'));
    console.log('BOOKING PRICES:', window.bookingPrices);
</script>

<script src="{{ asset('js/main.js') }}"></script>

</div>
</div>
@endsection
