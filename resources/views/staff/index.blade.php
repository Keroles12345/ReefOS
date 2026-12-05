@extends('staff.main')

@section('title', 'لوحة الموظف')
@section('page-title', 'لوحة الموظف')

@section('body')
    <div class="reef-dashboard">
    <header class="reef-page-intro">
        <div>
            <p class="reef-page-eyebrow">{{ __('ملخص العمل') }}</p>
            <h1>{{ __('لوحة الموظف') }}</h1>
            <p class="reef-page-description">{{ __('نظرة عامة على الحجوزات والمناطق المرتبطة بحسابك.') }}</p>
        </div>
    </header>

    <div class="quick-actions reef-page-actions">
        @systemPermission('daily_operations', 'view')
        <a href="{{ route('daily-ops.boats.index') }}" class="btn btn-teal">⛵ {{ __('توزيع العمليات - المراكب') }}</a>
        <a href="{{ route('daily-ops.vehicles.index') }}" class="btn btn-teal">🚐 {{ __('توزيع العمليات - السيارات والأتوبيسات') }}</a>
        @endsystemPermission
        @systemPermission('operations', 'view')
            <a href="{{ route('operatoins.dashboard') }}" class="btn btn-gold">🧭 {{ __('اختيار الرحلة') }}</a>
        @endsystemPermission
        @systemPermission('staff_bookings', 'view')
            <a href="{{ route('staff.bookings.index') }}" class="btn btn-dark">📋 {{ __('حجوزات المناطق') }}</a>
        @endsystemPermission
        @systemPermission('operation_assignments', 'view')
        <a href="{{ route('operation-assignments.index') }}" class="btn btn-dark">👥 {{ __('توزيع العمليات') }}</a>
        @endsystemPermission
    </div>

    <div class="cards-grid">
        @if($canViewBookings)
            <div class="card teal">
                <div class="lbl">{{ __('إجمالي الحجوزات في مناطقك') }}</div>
                <div class="val teal">{{ number_format($operationCount) }}</div>
            </div>
        @endif
        <div class="card">
            <div class="lbl">{{ __('المناطق المسموح بها') }}</div>
            <div class="val gold">{{ number_format($regions->count()) }}</div>
        </div>
    </div>

    @if($regions->isEmpty())
        <div class="panel">
            <div class="panel-body hint">
                {{ __('لا توجد مناطق مرتبطة بحسابك حتى الآن. تواصل مع الإدارة لتحديد المناطق المسموح لك بالعمل عليها.') }}
            </div>
        </div>
    @else
        <div class="grid-2 staff-dashboard-grid {{ $canViewBookings ? '' : 'staff-dashboard-grid-single' }}">
            <section class="panel">
                <div class="panel-head">
                    <h3>🗺️ {{ __('المناطق المسموح بها') }}</h3>
                </div>
                <div class="panel-body staff-region-list">
                    @foreach($regions as $region)
                        <span class="badge region">{{ $region->name }}</span>
                    @endforeach
                </div>
            </section>

            @if($canViewBookings)
                <section class="panel">
                    <div class="panel-head">
                        <h3>📋 {{ __('الحجوزات في مناطقك') }}</h3>
                        <span class="hint">{{ __('إجمالي الحجوزات:') }} {{ number_format($operationCount) }}</span>
                    </div>
                    <div class="tbl-wrap">
                        <table class="tbl">
                            <thead>
                                <tr>
                                    <th>{{ __('رقم الحجز') }}</th>
                                    <th>{{ __('الفندق') }}</th>
                                    <th>{{ __('المنطقة') }}</th>
                                    <th>{{ __('تاريخ الرحلة') }}</th>
                                    <th>{{ __('الحالة') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($operations as $operation)
                                    <tr>
                                        <td class="num">{{ $operation->booking_id }}</td>
                                        <td>{{ $operation->custom_hotel_name ?: ($operation->tripHotel?->hotel?->name ?? '—') }}</td>
                                        <td>{{ $operation->tripHotel?->hotel?->region?->name ?? $operation->trip?->region?->name ?? '—' }}</td>
                                        <td class="num">{{ $operation->trip_date?->format('Y-m-d') ?? '—' }}</td>
                                        <td>{{ $operation->status }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="empty-state">
                                            <div class="big">📭</div>
                                            {{ __('لا توجد حجوزات في مناطقك حاليًا.') }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </div>
    @endif

    <style>
        .reef-dashboard .staff-dashboard-grid{grid-template-columns:minmax(240px,.7fr) minmax(0,1.3fr)}
        .reef-dashboard .staff-dashboard-grid-single{grid-template-columns:minmax(0,1fr)}
        .reef-dashboard .staff-region-list{display:flex;flex-wrap:wrap;gap:8px}
        @media(max-width:900px){.reef-dashboard .staff-dashboard-grid{grid-template-columns:1fr}}
    </style>
    </div>
@endsection
