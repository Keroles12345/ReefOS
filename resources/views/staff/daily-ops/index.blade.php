@extends('staff.main')

@section('body')
    {{--
        Styling is 100% Tailwind utility classes (no custom <style> block).
        Requires Tailwind CSS v3.2+ (or v4) scanning resources/views/**/*.blade.php.
        Quick preview without a build step: uncomment the CDN line below.
    --}}
    {{-- <script src="https://cdn.tailwindcss.com"></script> --}}

    @php
        $assignmentType = $assignmentType ?? null;
        $selectedTripId = $selectedTripId ?? null;
        $plannerRoute = $assignmentType === 'boat'
            ? 'daily-ops.boats.index'
            : ($assignmentType === 'vehicle' ? 'daily-ops.vehicles.index' : 'daily-ops.index');
        $saveRoute = $assignmentType === 'boat'
            ? 'daily-ops.boats.save'
            : ($assignmentType === 'vehicle' ? 'daily-ops.vehicles.save' : 'daily-ops.save');
        $plannerFilters = ['date' => $date, 'trip_id' => $selectedTripId];
    @endphp
    <div class="daily-ops -mx-4 px-3 py-6 text-slate-800 sm:-mx-6 sm:px-4 lg:-mx-8 lg:px-4" id="daily-ops"
         data-save-url="{{ route($saveRoute) }}" data-date="{{ $date }}" data-assignment-type="{{ $assignmentType ?? 'all' }}"
         data-trip-id="{{ $selectedTripId ?? '' }}"
         data-message-cancelled="{{ __('لا يمكن توزيع عملية ملغاة.') }}"
         data-message-duplicate="{{ __('هذا الحجز موزع بالفعل على مورد آخر من النوع نفسه.') }}"
         data-message-saving="{{ __('جارٍ حفظ التوزيع...') }}"
         data-message-save-failed="{{ __('تعذر حفظ التوزيع.') }}"
         data-message-saved="{{ __('تم حفظ التوزيع بنجاح.') }}"
         data-message-capacity="{{ __('تحذير: تجاوزت السعة المحددة (:total/:capacity).') }}"
         data-assigned-template="{{ __('تم توزيع :assigned من :total حجز') }}"
         data-remove-booking-template="{{ __('إزالة الحجز #:booking') }}">

        {{-- ================= Header / toolbar ================= --}}
        <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                    {{ $assignmentType === 'boat' ? __('توزيع العمليات اليومية للمراكب') : ($assignmentType === 'vehicle' ? __('توزيع العمليات اليومية للسيارات') : __('توزيع العمليات اليومية')) }}
                </h1>
                <p class="mt-0.5 text-sm text-slate-500">
                    {{ $assignmentType === 'boat' ? __('اسحب الحجوزات إلى المركب، واختر السائق، ثم احفظ التوزيع.') : ($assignmentType === 'vehicle' ? __('اسحب الحجوزات إلى السيارة، واختر السائق، ثم احفظ التوزيع.') : __('اسحب الحجوزات إلى مركب أو سيارة، واختر السائق، ثم احفظ التوزيع.')) }}
                </p>
            </div>

            <form class="flex flex-wrap items-end gap-3" method="GET" action="{{ route($plannerRoute) }}">
                <label class="grid gap-1 text-xs font-medium text-slate-600">
                    {{ __('التاريخ') }}
                    <input type="date" name="date" value="{{ $date }}" onchange="this.form.submit()"
                        class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 shadow-sm transition focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">
                    {{ __('الرحلة') }}
                    <select name="trip_id" onchange="this.form.submit()"
                        class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 shadow-sm transition focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">
                        <option value="">{{ __('كل الرحلات') }}</option>
                        @foreach($trips as $trip)
                            <option value="{{ $trip->id }}" @selected((int) $selectedTripId === (int) $trip->id)>{{ $trip->name }}</option>
                        @endforeach
                    </select>
                </label>
                @systemPermission('daily_operations', 'update')
                <button type="button" id="save-planner"
                    class="inline-flex items-center gap-2 rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2 active:translate-y-px disabled:cursor-wait disabled:opacity-60">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>
                    {{ __('حفظ التوزيع') }}
                </button>
                @endsystemPermission
            </form>
        </div>

        <nav class="mb-5 flex flex-wrap gap-2" aria-label="{{ __('نوع المورد') }}">
            <a href="{{ route('daily-ops.boats.index', $plannerFilters) }}" @class(['rounded-full px-4 py-2 text-sm font-semibold', 'bg-sky-700 text-white' => $assignmentType === 'boat', 'border border-slate-200 bg-white text-slate-700' => $assignmentType !== 'boat']) @if($assignmentType === 'boat') aria-current="page" @endif>{{ __('المراكب') }}</a>
            <a href="{{ route('daily-ops.vehicles.index', $plannerFilters) }}" @class(['rounded-full px-4 py-2 text-sm font-semibold', 'bg-amber-600 text-white' => $assignmentType === 'vehicle', 'border border-slate-200 bg-white text-slate-700' => $assignmentType !== 'vehicle']) @if($assignmentType === 'vehicle') aria-current="page" @endif>{{ __('السيارات والأتوبيسات') }}</a>
        </nav>

        <p id="planner-message" role="status" aria-live="polite" class="mb-4 hidden"></p>

        @if (session('status'))
            <p class="mb-4 rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800">
                <ul class="list-inside list-disc">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </div>
        @endif

        @if($assignmentType !== 'vehicle')
        @systemPermission('daily_operations', 'create')
        <details class="mb-5 rounded-xl border border-slate-200 bg-white p-4">
            <summary class="cursor-pointer text-sm font-semibold text-slate-900">{{ __('إضافة مركب') }}</summary>
            <form method="POST" action="{{ route('daily-ops.boats.store') }}" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @csrf
                <input type="hidden" name="date" value="{{ $date }}">
                @if($selectedTripId)<input type="hidden" name="trip_id" value="{{ $selectedTripId }}">@endif
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('اسم المركب') }}
                    <input name="name" value="{{ old('name') }}" required maxlength="100" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('الكود') }}
                    <input name="code" value="{{ old('code') }}" required maxlength="50" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
     
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('نوع التشغيل') }}
                    <select name="ownership_type" id="boat-ownership-type" required class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="internal" @selected(old('ownership_type', 'external') === 'internal')>{{ __('داخلي') }}</option>
                        <option value="external" @selected(old('ownership_type', 'external') === 'external')>{{ __('خارجي') }}</option>
                    </select>
                </label>
                <label class="boat-external-field grid gap-1 text-xs font-medium text-slate-600">{{ __('المورد') }}
                    <select name="supplier_id" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="">{{ __('اختر المورد') }}</option>
                        @foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected(old('supplier_id') == $supplier->id)>{{ $supplier->name }}</option>@endforeach
                    </select>
                </label>
                <label class="boat-external-field grid gap-1 text-xs font-medium text-slate-600">{{ __('تكلفة المورد') }}
                    <input type="number" name="supplier_price" value="{{ old('supplier_price') }}" min="0.01" step="0.01" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="boat-external-field grid gap-1 text-xs font-medium text-slate-600">{{ __('طريقة احتساب تكلفة المورد') }}
                    <select name="supplier_cost_basis" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="fixed" @selected(old('supplier_cost_basis', 'fixed') === 'fixed')>{{ __('إيجار المركب بالكامل') }}</option>
                        <option value="per_participant" @selected(old('supplier_cost_basis') === 'per_participant')>{{ __('لكل مشارك') }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('السعة') }}
                    <input type="number" name="capacity" value="{{ old('capacity') }}" min="1" required class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('المنطقة') }}
                    <select name="region_id" required class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="">{{ __('اختر المنطقة') }}</option>
                        @foreach ($regions as $region)<option value="{{ $region->id }}" @selected(old('region_id') == $region->id)>{{ $region->name }}</option>@endforeach
                    </select>
                </label>
                <div class="flex items-end"><button class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">{{ __('حفظ المركب') }}</button></div>
            </form>
        </details>
        @endsystemPermission
        @endif
        <script>
            (() => {
                const type = document.getElementById('boat-ownership-type');
                const syncFields = () => document.querySelectorAll('.boat-external-field').forEach((field) => {
                    const isExternal = type.value === 'external';
                    field.classList.toggle('hidden', !isExternal);
                    const input = field.querySelector('input, select');
                    input.required = isExternal;
                    input.disabled = !isExternal;
                });
                if (type) {
                    type.addEventListener('change', syncFields);
                    syncFields();
                }
            })();
        </script>
        @if($assignmentType !== 'boat')
        @systemPermission('daily_operations', 'create')
        <details class="mb-5 rounded-xl border border-slate-200 bg-white p-4">
            <summary class="cursor-pointer text-sm font-semibold text-slate-900">{{ __('إضافة سيارة') }}</summary>
            <form method="POST" action="{{ route('daily-ops.vehicles.store') }}" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @csrf
                <input type="hidden" name="date" value="{{ $date }}">
                @if($selectedTripId)<input type="hidden" name="trip_id" value="{{ $selectedTripId }}">@endif
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('اسم السيارة') }}
                    <input name="name" value="{{ old('name') }}" required maxlength="100" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('الكود') }}
                    <input name="code" value="{{ old('code') }}" required maxlength="50" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('نوع السيارة') }}
                    <select name="vehicle_type_id" required class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="">{{ __('اختر النوع') }}</option>
                        @foreach($vehicleTypes as $vehicleType)
                            <option value="{{ $vehicleType->id }}" @selected(old('vehicle_type_id') == $vehicleType->id)>{{ $vehicleType->name }}</option>
                        @endforeach
                    </select>
                    @if($vehicleTypes->isEmpty())<span class="text-amber-700">{{ __('لا توجد أنواع سيارات معرفة.') }}</span>@endif
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('السعة') }}
                    <input type="number" name="capacity" value="{{ old('capacity', 20) }}" min="1" step="1" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('نوع التشغيل') }}
                    <select name="ownership_type" id="vehicle-ownership-type" required class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="internal" @selected(old('ownership_type', 'internal') === 'internal')>{{ __('داخلي') }}</option>
                        <option value="external" @selected(old('ownership_type') === 'external')>{{ __('خارجي') }}</option>
                    </select>
                </label>
                <label class="vehicle-external-field grid gap-1 text-xs font-medium text-slate-600">{{ __('المورد') }}
                    <select name="supplier_id" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="">{{ __('اختر المورد') }}</option>
                        @foreach($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" @selected(old('supplier_id') == $supplier->id)>{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="vehicle-external-field grid gap-1 text-xs font-medium text-slate-600">{{ __('تكلفة المورد') }}
                    <input type="number" name="supplier_price" value="{{ old('supplier_price') }}" min="0.01" step="0.01" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="vehicle-external-field grid gap-1 text-xs font-medium text-slate-600">{{ __('طريقة احتساب تكلفة المورد') }}
                    <select name="supplier_cost_basis" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="fixed" @selected(old('supplier_cost_basis', 'fixed') === 'fixed')>{{ __('تكلفة ثابتة للمركبة') }}</option>
                        <option value="per_participant" @selected(old('supplier_cost_basis') === 'per_participant')>{{ __('لكل مشارك') }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('المنطقة') }}
                    <select name="region_id" required class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                        <option value="">{{ __('اختر المنطقة') }}</option>
                        @foreach($regions as $region)
                            <option value="{{ $region->id }}" @selected(old('region_id') == $region->id)>{{ $region->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('اللون') }}
                    <input name="color" value="{{ old('color') }}" maxlength="50" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('كود إضافي') }}
                    <input name="codes" value="{{ old('codes') }}" maxlength="50" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <label class="grid gap-1 text-xs font-medium text-slate-600">{{ __('الوصف / الفئة') }}
                    <input name="codee" value="{{ old('codee') }}" maxlength="50" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </label>
                <div class="flex items-end">
                    <button class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800" @disabled($vehicleTypes->isEmpty())>{{ __('حفظ السيارة') }}</button>
                </div>
            </form>
        </details>
        @endsystemPermission
        @endif
        <script>
            (() => {
                const ownership = document.getElementById('vehicle-ownership-type');
                if (!ownership) return;
                const syncFields = () => document.querySelectorAll('.vehicle-external-field').forEach((field) => {
                    const isExternal = ownership.value === 'external';
                    field.classList.toggle('hidden', !isExternal);
                    const input = field.querySelector('input, select');
                    input.required = isExternal;
                    input.disabled = !isExternal;
                });
                ownership.addEventListener('change', syncFields);
                syncFields();
            })();
        </script>

        <div class="grid items-start gap-5 xl:grid-cols-[300px_minmax(0,1fr)]">

            {{-- ================= Operations (source list) ================= --}}
            <section class="rounded-xl border border-slate-200 bg-slate-50 p-4 xl:sticky xl:top-4">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-slate-900">{{ __('الحجوزات') }}</h2>
                    <span id="assigned-counter" class="rounded-full bg-teal-50 px-2 py-0.5 text-xs font-semibold tabular-nums text-teal-700 ring-1 ring-teal-100">{{ __('تم توزيع :assigned من :total حجز', ['assigned' => 0, 'total' => count($operations)]) }}</span>
                </div>

                <label class="sr-only" for="operation-search">{{ __('البحث عن الحجوزات') }}</label>
                <div class="relative mb-3">
                    <svg class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input id="operation-search" type="search" placeholder="{{ __('ابحث برقم الحجز أو الفندق') }}"
                        class="w-full rounded-lg border border-slate-300 bg-white py-2 pl-8 pr-3 text-sm text-slate-800 shadow-sm placeholder:text-slate-400 focus:border-teal-600 focus:outline-none focus:ring-2 focus:ring-teal-600/20">
                </div>

                <div class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-500">
                    @if($assignmentType !== 'vehicle')<span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-sky-500"></span>{{ __('على مركب') }}</span>@endif
                    @if($assignmentType !== 'boat')<span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-amber-500"></span>{{ __('في سيارة') }}</span>@endif
                    @if(!$assignmentType)<span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-violet-500"></span>{{ __('كليهما') }}</span>@endif
                </div>

                <div id="operations-list" aria-label="{{ __('العمليات اليومية') }}"
                     class="min-h-[90px] space-y-2 xl:max-h-[calc(100vh-14rem)] xl:overflow-y-auto xl:pr-1">
                    @forelse ($operations as $operation)
                        @include('staff.daily-ops.partials.card', ['operation' => $operation])
                    @empty
                        <p class="empty-hint rounded-lg border border-dashed border-slate-200 p-4 text-center text-sm text-slate-400">{{ __('لا توجد عمليات متاحة للتوزيع في هذا التاريخ.') }}</p>
                    @endforelse
                </div>
            </section>

            {{-- ================= Resources ================= --}}
            <div class="min-w-0 space-y-5">
                @if($assignmentType !== 'vehicle')
                <section class="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-900">
                        {{ __('المراكب') }}
                        <span class="rounded-full bg-white px-2 py-0.5 text-xs font-medium tabular-nums text-slate-500 ring-1 ring-slate-200">{{ count($boats) }}</span>
                    </h2>
                    <div class="grid min-w-0 grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
                        @forelse ($boats as $resource)
                            @include('staff.daily-ops.partials.resource-column', ['type' => 'boat', 'resource' => $resource])
                        @empty
                            <p class="empty-hint text-sm text-slate-400">{{ __('لا توجد مراكب متاحة.') }}</p>
                        @endforelse
                    </div>
                </section>
                @endif

                @if($assignmentType !== 'boat')
                <section class="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-900">
                        {{ __('السيارات والأتوبيسات') }}
                        <span class="rounded-full bg-white px-2 py-0.5 text-xs font-medium tabular-nums text-slate-500 ring-1 ring-slate-200">{{ count($vehicles) }}</span>
                    </h2>
                    <div class="grid min-w-0 grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
                        @forelse ($vehicles as $resource)
                            @include('staff.daily-ops.partials.resource-column', ['type' => 'vehicle', 'resource' => $resource])
                        @empty
                            <p class="empty-hint text-sm text-slate-400">{{ __('لا توجد سيارات متاحة.') }}</p>
                        @endforelse
                    </div>
                </section>
                @endif
            </div>
        </div>
    </div>

       @vite('resources/js/daily-ops.js')
@endsection
