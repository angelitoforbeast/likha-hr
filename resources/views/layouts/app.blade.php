<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'HR Attendance & Payroll')</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; }
        .sidebar {
            height: 100vh;
            background: #212529;
            color: #fff;
            width: 250px;
            position: fixed;
            top: 0; left: 0;
            z-index: 100;
            overflow-y: auto;
            overflow-x: hidden;
            scrollbar-width: thin;
            scrollbar-color: rgba(255,255,255,.3) transparent;
        }
        .sidebar::-webkit-scrollbar { width: 6px; }
        .sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,.3); border-radius: 3px; }
        .sidebar::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,.5); }
        .sidebar .nav-link { color: rgba(255,255,255,.7); padding: .75rem 1.25rem; }
        .sidebar .nav-link:hover, .sidebar .nav-link.active { color: #fff; background: rgba(255,255,255,.1); }
        .sidebar .nav-link i { margin-right: .5rem; width: 20px; text-align: center; }
        .main-content { margin-left: 250px; padding: 1.5rem; }
        .sidebar-brand { padding: 1rem 1.25rem; font-size: 1.1rem; font-weight: 600; border-bottom: 1px solid rgba(255,255,255,.1); }
        .top-bar { background: #fff; border-bottom: 1px solid #dee2e6; padding: .75rem 1.5rem; margin: -1.5rem -1.5rem 1.5rem; }
        .nav-toggle { display: none; }
        /* A phone: the menu slides in over the page, so the page has the whole width. */
        @media screen and (max-width: 767.98px) {
            .sidebar { transform: translateX(-100%); visibility: hidden; transition: transform .2s, visibility .2s; z-index: 1040; }
            .nav-open .sidebar { transform: none; visibility: visible; box-shadow: 0 0 0 100vmax rgba(0, 0, 0, .5); }
            .nav-toggle { display: inline-block; }
            .main-content { margin-left: 0; padding: 1rem; }
            .top-bar { margin: -1rem -1rem 1rem; padding: .5rem 1rem; flex-wrap: wrap; gap: .5rem; }
        }
        @media print {
            .sidebar, .top-bar, .no-print { display: none !important; }
            .main-content { margin-left: 0 !important; padding: 0 !important; }
        }
    </style>
    @stack('styles')
</head>
<body>
    {{-- Sidebar --}}
    <div class="sidebar d-print-none">
        <div class="sidebar-brand">
            <i class="bi bi-clock-history"></i> HR Attendance
        </div>
        @php
            $userRole = Auth::user()->role ?? '';
            // Sidebar uses canSeeInSidebar — respects CEO's own checkbox so CEO can declutter.
            // URL access is separately protected by middleware (which bypasses for CEO).
            $canNav = fn($key) => \App\Models\FeaturePermission::canSeeInSidebar($userRole, $key);
        @endphp
        <nav class="nav flex-column mt-2">
            @if($canNav('nav_dashboard'))
            <a class="nav-link {{ request()->is('dashboard*') ? 'active' : '' }}" href="{{ url('/dashboard') }}">
                <i class="bi bi-speedometer2"></i> Dashboard
            </a>
            @endif
            @if($canNav('nav_import'))
            <a class="nav-link {{ request()->is('import*') ? 'active' : '' }}" href="{{ url('/import') }}">
                <i class="bi bi-upload"></i> Import Attendance
            </a>
            @endif
            @if($canNav('nav_attendance'))
            <a class="nav-link {{ request()->is('attendance', 'attendance/*') ? 'active' : '' }}" href="{{ url('/attendance') }}">
                <i class="bi bi-calendar-check"></i> Attendance Viewer
            </a>
            @endif
            @if($canNav('nav_attendance_calendar'))
            <a class="nav-link {{ request()->is("attendance-calendar*") ? "active" : "" }}" href="{{ url("/attendance-calendar") }}">
                <i class="bi bi-calendar2-week"></i> Attendance Calendar
            </a>
            @endif
            @if($userRole === 'ceo')
            @php $pendingApprovals = \App\Models\AttendanceChangeRequest::pendingCardCount(); @endphp
            <a class="nav-link {{ request()->is('approvals*') && !request()->is('approvals/rates*') ? 'active' : '' }}" href="{{ url('/approvals') }}">
                <i class="bi bi-check2-square"></i> Approvals
                @if($pendingApprovals > 0)
                    <span class="badge bg-danger ms-1" id="navApprovalsCount">{{ $pendingApprovals }}</span>
                @endif
            </a>
            @php $pendingRateApprovals = \App\Models\EmployeeRate::anyStatus()->where('status', \App\Models\EmployeeRate::STATUS_PENDING)->count(); @endphp
            <a class="nav-link {{ request()->is('approvals/rates*') ? 'active' : '' }}" href="{{ url('/approvals/rates') }}">
                <i class="bi bi-cash-coin"></i> Rate Approvals
                @if($pendingRateApprovals > 0)
                    <span class="badge bg-danger ms-1" id="navRateApprovalsCount">{{ $pendingRateApprovals }}</span>
                @endif
            </a>
            @endif
            {{-- HR may create a run, check the Excel and add lines without nav_payroll (specs 023 and 025). --}}
            @if($canNav('nav_payroll') || ($userRole !== 'ceo' && ($canNav('payroll_create') || $canNav('payroll_excel_check') || $canNav('payroll_adjustments'))))
            <a class="nav-link {{ request()->is('payroll*') ? 'active' : '' }}" href="{{ url('/payroll') }}">
                <i class="bi bi-cash-stack"></i> Payroll
            </a>
            @endif
            @if($canNav('nav_employees'))
            <a class="nav-link {{ request()->is('employees*') && !request()->is('employees/missing-status') ? 'active' : '' }}" href="{{ url('/employees') }}">
                <i class="bi bi-people"></i> Employees
            </a>
            @endif
            @php $missingStatus = \App\Services\MissingStatusService::countFor(Auth::user()); @endphp
            @if($missingStatus > 0)
            <a class="nav-link {{ request()->is('employees/missing-status') ? 'active' : '' }}" href="{{ route('employees.missing-status') }}">
                <i class="bi bi-person-exclamation"></i> Missing Status
                <span class="badge bg-danger ms-1" id="navMissingStatusCount">{{ $missingStatus }}</span>
            </a>
            @endif
            @if($canNav('nav_shifts'))
            <a class="nav-link {{ request()->is('shifts*') ? 'active' : '' }}" href="{{ url('/shifts') }}">
                <i class="bi bi-clock"></i> Shifts
            </a>
            @endif
            @if($canNav('nav_departments'))
            <a class="nav-link {{ request()->is('departments*') ? 'active' : '' }}" href="{{ url('/departments') }}">
                <i class="bi bi-diagram-3"></i> Departments
            </a>
            @endif
            @if($canNav('nav_day_off_calendar'))
            <a class="nav-link {{ request()->is('day-off-calendar*') ? 'active' : '' }}" href="{{ url('/day-off-calendar') }}">
                <i class="bi bi-calendar-x"></i> Day Off Calendar
            </a>
            @endif
            @if($canNav('nav_users'))
            <a class="nav-link {{ request()->is('users*') ? 'active' : '' }}" href="{{ url('/users') }}">
                <i class="bi bi-person-gear"></i> User Management
            </a>
            @endif
            @if($canNav('nav_edit_logs'))
            <a class="nav-link {{ request()->is("manus-edit-logs*") ? "active" : "" }}" href="{{ url("/manus-edit-logs") }}">
                <i class="bi bi-journal-code"></i> Edit Logs
            </a>
            @endif
            @if($userRole === 'ceo')
            <a class="nav-link {{ request()->is('audit-logs*') ? 'active' : '' }}" href="{{ url('/audit-logs') }}">
                <i class="bi bi-shield-check"></i> Audit Logs
            </a>
            @endif
            @php
                $showEmpStatuses = $canNav('nav_settings_employment_statuses');
                $showHolidays    = $canNav('nav_settings_holidays');
                $showFeaturePerms = ($userRole === 'ceo'); // Failsafe: CEO ALWAYS sees Feature Permissions link
                // Settings parent is shown when:
                //  - CEO: always (so Feature Permissions failsafe is reachable), regardless of nav_settings checkbox
                //  - Others: only if nav_settings is checked AND at least one sub-item is visible
                $showSettingsParent = $userRole === 'ceo'
                    ? true
                    : ($canNav('nav_settings') && ($showEmpStatuses || $showHolidays));
            @endphp
            @if($showSettingsParent)
            <div class="nav-item">
                <a class="nav-link d-flex justify-content-between align-items-center {{ request()->is('settings*') ? 'active' : '' }}" data-bs-toggle="collapse" href="#settingsMenu" role="button">
                    <span><i class="bi bi-gear"></i> Settings</span>
                    <i class="bi bi-chevron-down small"></i>
                </a>
                <div class="collapse {{ request()->is('settings*') ? 'show' : '' }}" id="settingsMenu">
                    @if($showEmpStatuses)
                    <a class="nav-link ps-4 py-2 {{ request()->is('settings/employment-statuses*') ? 'active' : '' }}" href="{{ url('/settings/employment-statuses') }}">
                        <i class="bi bi-tags"></i> Employment Statuses
                    </a>
                    @endif
                    @if($showHolidays)
                    <a class="nav-link ps-4 py-2 {{ request()->is('settings/holidays*') ? 'active' : '' }}" href="{{ url('/settings/holidays') }}">
                        <i class="bi bi-calendar-heart"></i> Holiday Calendar
                    </a>
                    @endif
                    @if($showFeaturePerms)
                    <a class="nav-link ps-4 py-2 {{ request()->is('settings/feature-permissions*') ? 'active' : '' }}" href="{{ url('/settings/feature-permissions') }}">
                        <i class="bi bi-shield-lock"></i> Feature Permissions
                    </a>
                    @endif
                </div>
            </div>
            @endif
        </nav>
    </div>

    {{-- Main Content --}}
    <div class="main-content">
        <div class="top-bar d-flex justify-content-between align-items-center d-print-none">
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="nav-toggle btn btn-sm btn-outline-secondary" id="navToggle" aria-expanded="false"><i class="bi bi-list"></i> Menu</button>
                <h5 class="mb-0">@yield('page-title', 'Dashboard')</h5>
            </div>
            <div class="d-flex align-items-center gap-3">
                <span class="text-muted small">
                    {{ Auth::user()->name ?? '' }}
                    @if(Auth::user())
                        <span class="badge bg-secondary">{{ Auth::user()->role_label }}</span>
                    @endif
                </span>
                <form method="POST" action="{{ url('/logout') }}" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-box-arrow-right"></i> Logout
                    </button>
                </form>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show">
                {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if(session('warning'))
            <div class="alert alert-warning alert-dismissible fade show">
                {{ session('warning') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if(session('error'))
            <div class="alert alert-danger alert-dismissible fade show">
                {{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if($errors->any())
            <div class="alert alert-danger alert-dismissible fade show">
                <ul class="mb-0">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if($missingStatus > 0 && request()->routeIs('dashboard', 'employees.index'))
            @include('partials.missing-status-notice')
        @endif

        @yield('content')
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script>
        // The menu of a phone: the button opens it, a tap beside it closes it.
        document.addEventListener('click', function (event) {
            const open = !!event.target.closest('#navToggle') || (document.body.classList.contains('nav-open') && !!event.target.closest('.sidebar'));
            document.body.classList.toggle('nav-open', open);
            document.getElementById('navToggle').setAttribute('aria-expanded', String(open));
        });
    </script>
    @stack('scripts')
</body>
</html>
