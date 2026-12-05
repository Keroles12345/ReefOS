<aside class="staff-sidebar">
    <div class="staff-brand"><img src="{{ asset('images/reefos-logo.png') }}" alt="ReefOS"></div>

    <nav class="staff-nav" aria-label="{{ __('الرئيسية') }}">
        @systemPermission('staff_dashboard', 'view')
            <details class="staff-nav-category">
                <summary class="staff-nav-title">{{ __('الرئيسية') }}</summary>
                <div class="staff-nav-links">
                    <a href="{{ route('dashboard') }}" class="{{ request()->routeIs('dashboard') ? 'active' : '' }}">
                        <span class="staff-nav-icon">🏠</span>{{ __('لوحة الموظف') }}
                    </a>
                </div>
            </details>
        @endsystemPermission

        @systemPermission('staff_bookings', 'view')
            <div class="staff-nav-links">
                <a href="{{ route('staff.bookings.index') }}" class="focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-2 {{ request()->routeIs('staff.bookings.*') ? 'active' : '' }}">
                    <span class="staff-nav-icon" aria-hidden="true">▤</span>{{ __('حجوزات الموظفين') }}
                </a>
            </div>
        @endsystemPermission

        @if(
            \App\Support\SystemPermissions::allows(auth('staff')->user(), 'operations', 'view')
            || \App\Support\SystemPermissions::allows(auth('staff')->user(), 'daily_operations', 'view')
            || \App\Support\SystemPermissions::allows(auth('staff')->user(), 'operation_assignments', 'view')
        )
            <details class="staff-nav-category" {{ request()->routeIs('operatoins.dashboard', 'daily-ops.*', 'operation-assignments.*') ? 'open' : '' }}>
                <summary class="staff-nav-title">{{ __('العمليات') }}</summary>
                <div class="staff-nav-links">
                @systemPermission('operations', 'view')
                    <a href="{{ route('operatoins.dashboard') }}" class="{{ request()->routeIs('operatoins.dashboard') ? 'active' : '' }}">
                        <span class="staff-nav-icon">🧭</span>{{ __('اختيار الرحلة') }}
                    </a>
                @endsystemPermission
                @systemPermission('daily_operations', 'view')
                <a href="{{ route('daily-ops.boats.index') }}" class="{{ request()->routeIs('daily-ops.boats.*') ? 'active' : '' }}">
                    <span class="staff-nav-icon">⛵</span>{{ __('توزيع العمليات - المراكب') }}
                </a>
                <a href="{{ route('daily-ops.vehicles.index') }}" class="{{ request()->routeIs('daily-ops.vehicles.*') ? 'active' : '' }}">
                    <span class="staff-nav-icon">🚐</span>{{ __('توزيع العمليات - السيارات والأتوبيسات') }}
                </a>
                @endsystemPermission
                @systemPermission('operation_assignments', 'view')
                <a href="{{ route('operation-assignments.index') }}" class="{{ request()->routeIs('operation-assignments.*') ? 'active' : '' }}">
                    <span class="staff-nav-icon">👥</span>{{ __('توزيع العمليات') }}
                </a>
                @endsystemPermission
                </div>
            </details>
        @endif

        @if(Route::has('staff.logout'))
            <form action="{{ route('staff.logout') }}" method="POST">
                @csrf
                <button type="submit" class="staff-logout">
                    <span class="staff-nav-icon">🚪</span>{{ __('تسجيل الخروج') }}
                </button>
            </form>
        @endif
    </nav>

    <div class="staff-sidebar-footer">© {{ __('جميع الحقوق محفوظة') }}</div>
</aside>
