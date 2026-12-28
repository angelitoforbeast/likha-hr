@extends('layouts.app')

@section('title', 'Attendance Calendar')
@section('page-title', 'Attendance Calendar')

@section('content')
<style>
    .cal-table { font-size: .8rem; }
    .cal-table th { text-align: center; padding: .35rem .25rem; }
    .cal-table td { text-align: center; padding: .35rem .25rem; cursor: pointer; position: relative; min-width: 32px; }
    .cal-table td:hover { background: #e9ecef; }
    .cal-cell-present { background: #d1e7dd !important; color: #0f5132; font-weight: 600; }
    .cal-cell-undertime { background: #fff3cd !important; color: #664d03; font-weight: 600; }
    .cal-cell-absent { background: #f8d7da !important; color: #842029; font-weight: 600; }
    .cal-cell-dayoff { background: #cfe2ff !important; color: #084298; font-weight: 600; }
    .cal-cell-rdpresent { background: #ff4444 !important; color: #fff !important; font-weight: 700; animation: rdp-blink 1.2s ease-in-out infinite; }
    .cal-cell-sil { background: #a0e7e5 !important; color: #007a72 !important; font-weight: 700; }
    @keyframes rdp-blink { 0%, 100% { opacity: 1; } 50% { opacity: 0.6; } }
    .cal-cell-today { border: 2px solid #0d6efd !important; }
    .cal-cell-edited::after { content: ''; position: absolute; top: 2px; right: 2px; width: 6px; height: 6px; background: #6f42c1; border-radius: 50%; }
    .cal-legend { display: inline-flex; align-items: center; gap: .25rem; margin-right: 1rem; font-size: .8rem; }
    .cal-legend-box { width: 16px; height: 16px; border-radius: 3px; display: inline-block; }
    .employee-name-col { white-space: nowrap; font-weight: 600; font-size: .8rem; min-width: 140px; max-width: 180px; overflow: hidden; text-overflow: ellipsis; }
    .time-editable { cursor: pointer; border-bottom: 1px dashed #999; padding: 1px 3px; border-radius: 2px; }
    .time-editable:hover { background: #e2e6ea; }
    .time-edited { color: #6f42c1 !important; font-weight: 600; background: #fff3cd; border: 1px solid #ffc107; border-radius: 3px; padding: 1px 4px; }
    .time-input.time-input-edited { border-color: #ffc107; box-shadow: 0 0 0 .1rem rgba(255, 193, 7, .25); background: #fff8e1; font-weight: 600; }
    .time-display-value { cursor: pointer; padding: 2px 4px; border-radius: 3px; border-bottom: 1px dashed #999; }
    .time-display-value:hover { background: #e9ecef; }
    .time-display-value.time-display-edited { background: #fff3cd; border: 1px solid #ffc107; color: #6f42c1; font-weight: 600; }
    /* Hide the up/down spinner arrows on the approved-OT input */
    input.no-spinner::-webkit-outer-spin-button,
    input.no-spinner::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    input.no-spinner { -moz-appearance: textfield; }
    .override-dot { color: #6f42c1; font-size: .6rem; vertical-align: super; }
    .override-history { font-size: .78rem; background: #f8f9fa; border-radius: 4px; padding: 6px 8px; margin-top: 4px; }
    .override-history .ov-entry { border-bottom: 1px solid #e9ecef; padding: 3px 0; }
    .override-history .ov-entry:last-child { border-bottom: none; }
    .dayoff-action-btn { font-size: .75rem; padding: 2px 8px; }
    /* Shift overlay inside each cell (when Show Shift toggle is on) */
    .cal-shift-line { display: block; font-size: .6rem; font-weight: 500; line-height: 1; margin-top: 2px; opacity: .85; white-space: nowrap; }
    .cal-shift-name { font-weight: 600; }
    .cal-shift-time { font-size: .55rem; opacity: .8; }
    .with-shift td { min-width: 55px; }
    .date-col-header { cursor: pointer; transition: background 0.15s; }
    .date-col-header:hover { background: #d0ebff !important; color: #0d6efd !important; }
    .date-col-header:hover i { opacity: 1 !important; }
    .date-col-header.locked { background: #fde2e2 !important; color: #842029 !important; }
    .cal-cell-locked { position: relative; }
    /* A day with a request waiting for the CEO: the colour stays that of the official status. */
    .cal-cell-pending { box-shadow: inset 0 0 0 2px #fd7e14; }
    .cal-pending-mark { display: block; font-size: .55rem; font-weight: 700; color: #b45309; line-height: 1; }
    #dPendingPanel { overflow-wrap: anywhere; }
    #dPendingPanel .req-entry { border-bottom: 1px solid #f0e2b6; padding: 4px 0; }
    #dPendingPanel .req-entry:last-child { border-bottom: none; }
    /* Photos picked for an overtime request, not sent yet */
    .photo-picked { width: 72px; }
    .photo-remove { width: 100%; min-height: 28px; padding: 0; border: 0; background: none; color: #b02a37; font-size: .72rem; white-space: nowrap; }
    .photo-camera-btn { display: none; }
    @media (pointer: coarse) {
        .photo-camera-btn { display: inline-block; }
        .photo-paste-hint { display: none; }
    }
    .cal-cell-locked::before { content: '\F47C'; font-family: 'bootstrap-icons'; position: absolute; top: 1px; right: 2px; color: #842029; opacity: .6; font-size: .55rem; }
</style>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-2">
        <form method="GET" action="{{ url('/attendance-calendar') }}" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">View</label>
                <select name="filter_type" id="filterType" class="form-select form-select-sm" onchange="toggleFilters()">
                    <option value="all" {{ $filterType === 'all' ? 'selected' : '' }}>All Employees</option>
                    <option value="department" {{ $filterType === 'department' ? 'selected' : '' }}>By Department</option>
                    <option value="employee" {{ $filterType === 'employee' ? 'selected' : '' }}>By Employee</option>
                </select>
            </div>
            <div class="col-auto" id="deptFilterCol" style="{{ $filterType === 'department' ? '' : 'display:none' }}">
                <label class="form-label small fw-semibold mb-1">Department</label>
                <select name="department_id" class="form-select form-select-sm">
                    <option value="">Select...</option>
                    @foreach($departments as $dept)
                        <option value="{{ $dept->id }}" {{ $departmentId == $dept->id ? 'selected' : '' }}>{{ $dept->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto" id="empFilterCol" style="{{ $filterType === 'employee' ? '' : 'display:none' }}">
                <label class="form-label small fw-semibold mb-1">Employee</label>
                <select name="employee_id" class="form-select form-select-sm">
                    <option value="">Select...</option>
                    @foreach($employees as $emp)
                        <option value="{{ $emp->id }}" {{ $employeeId == $emp->id ? 'selected' : '' }}>{{ $emp->display_name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">From</label>
                <input type="date" name="date_from" class="form-control form-control-sm" value="{{ $dateFrom }}">
            </div>
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1">To</label>
                <input type="date" name="date_to" class="form-control form-control-sm" value="{{ $dateTo }}">
            </div>
            <div class="col-auto">
                <label class="form-label small fw-semibold mb-1 d-block">&nbsp;</label>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="show_shift" value="1" id="showShiftToggle" {{ !empty($showShift) ? 'checked' : '' }}>
                    <label class="form-check-label small" for="showShiftToggle">Show Shift</label>
                </div>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search"></i> View</button>
            </div>
            <div class="col-auto">
                {{-- Semi-monthly cutoff quick buttons: 11-25 and 26-10. --}}
                @php
                    // Compute Last Cutoff and This Cutoff based on today's date.
                    // Semi-monthly: 11-25 (first half) and 26-10 (spans to next month).
                    $todayCarbon = \Carbon\Carbon::now();
                    $todayDay    = (int) $todayCarbon->day;
                    if ($todayDay >= 11 && $todayDay <= 25) {
                        // Currently inside cutoff 11-25 (this month)
                        $thisFrom = $todayCarbon->copy()->day(11)->format('Y-m-d');
                        $thisTo   = $todayCarbon->copy()->day(25)->format('Y-m-d');
                        $lastFrom = $todayCarbon->copy()->subMonth()->day(26)->format('Y-m-d');
                        $lastTo   = $todayCarbon->copy()->day(10)->format('Y-m-d');
                    } elseif ($todayDay >= 26) {
                        // Currently in cutoff 26-10 that starts this month
                        $thisFrom = $todayCarbon->copy()->day(26)->format('Y-m-d');
                        $thisTo   = $todayCarbon->copy()->addMonth()->day(10)->format('Y-m-d');
                        $lastFrom = $todayCarbon->copy()->day(11)->format('Y-m-d');
                        $lastTo   = $todayCarbon->copy()->day(25)->format('Y-m-d');
                    } else {
                        // Day 1-10: still inside cutoff 26-10 that started previous month
                        $thisFrom = $todayCarbon->copy()->subMonth()->day(26)->format('Y-m-d');
                        $thisTo   = $todayCarbon->copy()->day(10)->format('Y-m-d');
                        $lastFrom = $todayCarbon->copy()->subMonth()->day(11)->format('Y-m-d');
                        $lastTo   = $todayCarbon->copy()->subMonth()->day(25)->format('Y-m-d');
                    }
                @endphp
                <button type="button" class="btn btn-sm btn-outline-primary"
                        onclick="setCutoffDates('{{ $lastFrom }}', '{{ $lastTo }}')"
                        title="Last Cutoff: {{ \Carbon\Carbon::parse($lastFrom)->format('M d') }} — {{ \Carbon\Carbon::parse($lastTo)->format('M d') }}">
                    <i class="bi bi-calendar-minus"></i> Last Cutoff
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary"
                        onclick="setCutoffDates('{{ $thisFrom }}', '{{ $thisTo }}')"
                        title="This Cutoff: {{ \Carbon\Carbon::parse($thisFrom)->format('M d') }} — {{ \Carbon\Carbon::parse($thisTo)->format('M d') }}">
                    <i class="bi bi-calendar-plus"></i> This Cutoff
                </button>
            </div>
            <div class="col-auto">
                <button type="button" class="btn btn-sm btn-warning" id="computeAttendanceBtn" title="Recompute attendance for the visible date range (respects manual overrides)">
                    <i class="bi bi-calculator"></i> <span id="computeAttendanceLabel">Compute Attendance</span>
                </button>
            </div>
            <div class="col-auto">
                @php
                    $rangeDays = \Carbon\Carbon::parse($dateFrom)->diffInDays(\Carbon\Carbon::parse($dateTo)) + 1;
                    $prevFrom = \Carbon\Carbon::parse($dateFrom)->subDays($rangeDays)->format('Y-m-d');
                    $prevTo = \Carbon\Carbon::parse($dateTo)->subDays($rangeDays)->format('Y-m-d');
                    $nextFrom = \Carbon\Carbon::parse($dateFrom)->addDays($rangeDays)->format('Y-m-d');
                    $nextTo = \Carbon\Carbon::parse($dateTo)->addDays($rangeDays)->format('Y-m-d');
                @endphp
                <a href="{{ url('/attendance-calendar') }}?filter_type={{ $filterType }}&department_id={{ $departmentId }}&employee_id={{ $employeeId }}&date_from={{ $prevFrom }}&date_to={{ $prevTo }}"
                   class="btn btn-sm btn-outline-secondary" title="Previous period"><i class="bi bi-chevron-left"></i></a>
                <a href="{{ url('/attendance-calendar') }}?filter_type={{ $filterType }}&department_id={{ $departmentId }}&employee_id={{ $employeeId }}&date_from={{ $nextFrom }}&date_to={{ $nextTo }}"
                   class="btn btn-sm btn-outline-secondary" title="Next period"><i class="bi bi-chevron-right"></i></a>
            </div>
        </form>
    </div>
</div>

{{-- What this user asked for and the CEO rejected, until asked again --}}
@if(isset($myRejected) && $myRejected->isNotEmpty())
<div class="alert alert-danger py-2 small" id="myRejectedList" style="overflow-wrap: anywhere;">
    <div class="fw-semibold mb-1">Your requests that were not approved</div>
    <ul class="mb-0 ps-3">
        @foreach($myRejected as $item)
            <li>{{ $item['date'] }} &middot; {{ $item['employee'] }} ({{ $item['fields'] }}) &mdash; Rejected: {{ $item['reason'] }}</li>
        @endforeach
    </ul>
</div>
<span id="myRejectedListEnd"></span>
@endif

{{-- Legend --}}
<div class="mb-2">
    <span class="cal-legend"><span class="cal-legend-box" style="background:#d1e7dd"></span> Present</span>
    <span class="cal-legend"><span class="cal-legend-box" style="background:#fff3cd"></span> Undertime</span>
    <span class="cal-legend"><span class="cal-legend-box" style="background:#f8d7da"></span> Absent</span>
    <span class="cal-legend"><span class="cal-legend-box" style="background:#cfe2ff"></span> Rest Day</span>
    <span class="cal-legend"><span class="cal-legend-box" style="background:#ff4444"></span> <strong style="color:#ff4444">RD-P (Rest Day Worked!)</strong></span>
    <span class="cal-legend"><span class="cal-legend-box" style="background:#a0e7e5"></span> SIL (Service Incentive Leave)</span>
    <span class="cal-legend"><span style="display:inline-block;width:8px;height:8px;background:#6f42c1;border-radius:50%;margin-right:2px"></span> Edited</span>
    <span class="cal-legend"><i class="bi bi-lock-fill text-danger"></i> Locked (no edits)</span>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white">
        <h6 class="mb-0">
            {{ \Carbon\Carbon::parse($dateFrom)->format('M d, Y') }} — {{ \Carbon\Carbon::parse($dateTo)->format('M d, Y') }}
            <span class="text-muted small ms-2">({{ $totalDays }} days, {{ count($calendarData) }} employee(s))</span>
        </h6>
    </div>
    <div class="card-body p-0" style="overflow-x: auto;">
        @if(count($calendarData) > 0)
        <table class="table table-bordered cal-table mb-0 {{ !empty($showShift) ? 'with-shift' : '' }}">
            <thead class="table-light">
                <tr>
                    <th class="text-start" style="min-width:140px; position:sticky; left:0; background:#f8f9fa; z-index:2;">Employee</th>
                    @foreach($dates as $idx => $dayDate)
                        @php
                            $isToday = $dayDate->isToday();
                            $isSunday = $dayDate->dayOfWeek === 0;
                            $isSaturday = $dayDate->dayOfWeek === 6;
                            $dateStrHdr = $dayDate->format('Y-m-d');
                            $lockForDate = $dateLocks[$dateStrHdr] ?? null;
                        @endphp
                        <th class="date-col-header {{ $isToday ? 'bg-primary text-white' : ($isSunday ? 'text-danger' : ($isSaturday ? 'text-primary' : '')) }} {{ $lockForDate ? 'locked' : '' }}"
                            role="button"
                            data-date="{{ $dateStrHdr }}"
                            data-day-label="{{ $dayDate->format('M d, Y (D)') }}"
                            data-locked="{{ $lockForDate ? '1' : '0' }}"
                            data-lock-reason="{{ $lockForDate ? e($lockForDate->reason) : '' }}"
                            data-lock-by="{{ $lockForDate ? e($lockForDate->locker->name ?? 'CEO') : '' }}"
                            data-lock-at="{{ $lockForDate ? $lockForDate->locked_at?->format('M d, Y g:i A') : '' }}"
                            onclick="openBulkActionModal(this)"
                            title="{{ $lockForDate ? '🔒 LOCKED — ' . $lockForDate->reason : 'Click to bulk-apply an action to all employees on this date' }}">
                            {{ $dayDate->format('j') }}<br>
                            <small>{{ $dayDate->format('D') }}</small>
                            @if($lockForDate)
                                <i class="bi bi-lock-fill d-block small" style="font-size:.7rem; color:#842029"></i>
                            @else
                                <i class="bi bi-list-check d-block small" style="font-size:.65rem; opacity:.6"></i>
                            @endif
                        </th>
                    @endforeach
                    <th title="Present">P</th>
                    <th title="Absent">A</th>
                    <th title="Undertime">UT</th>
                </tr>
            </thead>
            <tbody>
                @foreach($calendarData as $empCal)
                @php
                    $countP = 0; $countA = 0; $countUT = 0;
                @endphp
                <tr>
                    <td class="employee-name-col text-start" style="position:sticky; left:0; background:#fff; z-index:1;" title="{{ $empCal['employee']->display_name }}">
                        <a href="{{ route('employees.edit', $empCal['employee']) }}" class="text-decoration-none">
                            {{ $empCal['employee']->display_name }}
                        </a>
                    </td>
                    @foreach($dates as $idx => $dayDate)
                        @php
                            $dayInfo = $empCal['days'][$idx];
                            $cellClass = '';
                            $cellText = '';
                            $isToday = $dayDate->isToday();
                            $att = $dayInfo['attendance'];
                            $hasOverrides = $dayInfo['has_overrides'] ?? false;

                            switch ($dayInfo['status']) {
                                case 'present':
                                    $cellClass = 'cal-cell-present';
                                    $cellText = 'P';
                                    $countP++;
                                    break;
                                case 'undertime':
                                    $cellClass = 'cal-cell-undertime';
                                    $cellText = 'UT';
                                    $countP++;
                                    $countUT++;
                                    break;
                                case 'rd_present':
                                    $cellClass = 'cal-cell-rdpresent';
                                    $cellText = 'RD-P';
                                    break;
                                case 'absent':
                                    $cellClass = 'cal-cell-absent';
                                    $cellText = 'A';
                                    $countA++;
                                    break;
                                case 'day_off':
                                    $cellClass = 'cal-cell-dayoff';
                                    $cellText = 'RD';
                                    break;
                                case 'sil':
                                    $cellClass = 'cal-cell-sil';
                                    $cellText = \App\Models\SilApplication::labelFor((float) ($dayInfo['sil']['days'] ?? 1));
                                    break;
                            }

                            if ($isToday) $cellClass .= ' cal-cell-today';
                            if ($hasOverrides) $cellClass .= ' cal-cell-edited';
                            // Cell-level lock indicator (small 🔒 in corner) — cell inherits
                            // the date-level lock so users see it before opening the modal.
                            $cellIsLocked = isset($dateLocks[$dayInfo['date']]);
                            if ($cellIsLocked) $cellClass .= ' cal-cell-locked';

                            // Build data attributes for modal
                            $dataAttrs = 'data-date="' . $dayInfo['date'] . '"'
                                . ' data-status="' . $dayInfo['status'] . '"'
                                . ' data-employee="' . e($empCal['employee']->display_name) . '"'
                                . ' data-employee-id="' . $empCal['employee']->id . '"'
                                . ' data-locked="' . ($cellIsLocked ? '1' : '0') . '"';

                            // Shift info for this date (from shift assignment or fallback default)
                            $shiftForCell = $dayInfo['shift'] ?? null;
                            $shiftIdForCell = $dayInfo['shift_id'] ?? null;
                            if ($shiftForCell) {
                                $dataAttrs .= ' data-shift-name="' . e($shiftForCell['name']) . '"'
                                    . ' data-shift-schedule="' . e($shiftForCell['start'] . ' — ' . $shiftForCell['end']) . '"'
                                    . ' data-shift-lunch="' . e($shiftForCell['lunch_start'] . ' — ' . $shiftForCell['lunch_end']) . '"';
                                if ($shiftIdForCell) {
                                    $dataAttrs .= ' data-shift-id="' . $shiftIdForCell . '"';
                                }
                            }

                            // SIL info for this date (if any) — used by the modal to prefill state.
                            $silInfo = $dayInfo['sil'] ?? null;
                            $dataAttrs .= ' data-sil-eligible="' . ($empCal['employee']->sil_eligible ? '1' : '0') . '"';
                            $silBalance = $empCal['employee']->getSilBalance((int) $dayDate->year);
                            $silRemaining = $empCal['employee']->getSilRemainingDays((int) $dayDate->year);
                            $dataAttrs .= ' data-sil-total="' . number_format((float) $silBalance->total_days, 2, '.', '') . '"'
                                . ' data-sil-remaining="' . number_format((float) $silRemaining, 2, '.', '') . '"'
                                . ' data-sil-year="' . (int) $dayDate->year . '"';
                            if ($silInfo) {
                                $dataAttrs .= ' data-sil-applied="1"'
                                    . ' data-sil-days="' . ((float) ($silInfo['days'] ?? 1) < 1 ? '0.5' : '1') . '"'
                                    . ' data-sil-reason="' . e($silInfo['reason']) . '"'
                                    . ' data-sil-by="' . e($silInfo['applied_by']) . '"'
                                    . ' data-sil-at="' . e($silInfo['applied_at']) . '"';
                            } else {
                                $dataAttrs .= ' data-sil-applied="0"';
                            }

                            // Edit-history attrs — always emitted so absent/day-off cells with day-off
                            // logs also render their history in the modal.
                            $ovDetailsJson = json_encode($dayInfo['override_details'] ?? []);
                            $editedFields = collect($dayInfo['override_details'] ?? [])
                                ->where('kind', 'time')
                                ->pluck('field')
                                ->unique()
                                ->toArray();
                            $dataAttrs .= ' data-has-overrides="' . ($hasOverrides ? '1' : '0') . '"'
                                . ' data-override-details="' . e($ovDetailsJson) . '"'
                                . ' data-edited-fields="' . e(implode(',', $editedFields)) . '"';

                            // Requests waiting for the CEO, and rejected ones not yet replaced. The
                            // cell keeps its official status and values; these only add a marker.
                            $cellRequests = array_merge($dayInfo['pending'] ?? [], $dayInfo['notices'] ?? []);
                            $pendingCount = count($dayInfo['pending'] ?? []);
                            if ($pendingCount > 0) {
                                $cellClass .= ' cal-cell-pending';
                                $dataAttrs .= ' data-pending-count="' . $pendingCount . '"';
                            }
                            if (!empty($cellRequests)) {
                                $dataAttrs .= ' data-requests="' . e(json_encode($cellRequests, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
                            }

                            if ($att) {
                                $dataAttrs .= ' data-att-id="' . $att->id . '"'
                                    . ' data-shift="' . e($att->shift->name ?? 'N/A') . '"'
                                    // Keep seconds (H:i:s) so Save All compares raw values 1:1 with the DB
                                    // and only fields the user actually changed get logged as overrides.
                                    . ' data-time-in="' . ($att->time_in ? \Carbon\Carbon::parse($att->time_in)->format('H:i:s') : '') . '"'
                                    . ' data-lunch-out="' . ($att->lunch_out ? \Carbon\Carbon::parse($att->lunch_out)->format('H:i:s') : '') . '"'
                                    . ' data-lunch-in="' . ($att->lunch_in ? \Carbon\Carbon::parse($att->lunch_in)->format('H:i:s') : '') . '"'
                                    . ' data-time-out="' . ($att->time_out ? \Carbon\Carbon::parse($att->time_out)->format('H:i:s') : '') . '"'
                                    . ' data-time-in-display="' . ($att->time_in ? \Carbon\Carbon::parse($att->time_in)->format('g:i A') : '-') . '"'
                                    . ' data-lunch-out-display="' . ($att->lunch_out ? \Carbon\Carbon::parse($att->lunch_out)->format('g:i A') : '-') . '"'
                                    . ' data-lunch-in-display="' . ($att->lunch_in ? \Carbon\Carbon::parse($att->lunch_in)->format('g:i A') : '-') . '"'
                                    . ' data-time-out-display="' . ($att->time_out ? $att->timeOutLabel('g:i A') : '-') . '"'
                                    . ' data-work="' . ($att->computed_work_minutes ?? 0) . '"'
                                    . ' data-late="' . ($att->computed_late_minutes ?? 0) . '"'
                                    . ' data-early="' . ($att->computed_early_minutes ?? 0) . '"'
                                    . ' data-ot="' . ($att->computed_overtime_minutes ?? 0) . '"'
                                    . ' data-approved-ot="' . ($att->approved_overtime_minutes ?? '') . '"'
                                    . ' data-effective-ot="' . ($att->approved_overtime_minutes ?? $att->computed_overtime_minutes ?? 0) . '"'
                                    . ' data-notes="' . e($att->notes ?? '') . '"';
                            }
                        @endphp
                        <td class="{{ $cellClass }}"
                            {!! $dataAttrs !!}
                            onclick="openDetail(this)"
                            title="{{ $empCal['employee']->display_name }} — {{ $dayInfo['date'] }}@if($shiftForCell) — {{ $shiftForCell['name'] }} ({{ $shiftForCell['start'] }} to {{ $shiftForCell['end'] }})@endif">
                            {{ $cellText }}
                            @if($pendingCount > 0)<span class="cal-pending-mark" title="Pending approval">Pending{{ $cellIsLocked ? ' (date locked)' : '' }}</span>@endif
                            @if(!empty($showShift) && $shiftForCell)
                                <span class="cal-shift-line">
                                    <span class="cal-shift-name">{{ $shiftForCell['name'] }}</span><br>
                                    <span class="cal-shift-time">{{ $shiftForCell['start_short'] }}-{{ $shiftForCell['end_short'] }}</span>
                                </span>
                            @endif
                        </td>
                    @endforeach
                    <td class="fw-bold text-success">{{ $countP }}</td>
                    <td class="fw-bold text-danger">{{ $countA }}</td>
                    <td class="fw-bold" style="color:#664d03">{{ $countUT }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @else
        <div class="text-center text-muted py-5">
            <i class="bi bi-calendar-x" style="font-size: 2rem;"></i>
            <p class="mt-2">No employees with attendance records found for this date range. Adjust filters above.</p>
        </div>
        @endif
    </div>
</div>

{{-- Detail Modal --}}
<div class="modal fade" id="detailModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title" id="detailTitle">Attendance Detail</h6>
                <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body py-2">
                {{-- Present/Undertime detail --}}
                <div id="detailBody">
                    {{-- Requests for this day that wait for the CEO, and rejected ones not yet replaced --}}
                    <div id="dPendingPanel" class="alert alert-warning py-2 mb-2" style="display:none">
                        <div class="fw-semibold small mb-1"><i class="bi bi-hourglass-split"></i> <span id="dPendingTitle">Pending approval</span></div>
                        <div id="dPendingList" class="small"></div>
                        {{-- More proof for a waiting overtime request of one's own --}}
                        <div id="dMorePhotos" class="border-top pt-2 mt-2" style="display:none">
                            <div class="small fw-semibold mb-1">Add more photos to your overtime request</div>
                            @include('attendance-calendar._photo-tray', ['tray' => 'more'])
                            <button type="button" class="btn btn-sm btn-success mt-1" id="dSendMorePhotosBtn" onclick="sendMorePhotos()" style="display:none">
                                <i class="bi bi-send"></i> Send photos
                            </button>
                        </div>
                        <div id="dPendingMsg" class="small mt-1" style="display:none"></div>
                    </div>
                    {{-- Lock banner (visible when the date is locked; hides all edit intent) --}}
                    <div id="dLockBanner" class="alert alert-danger py-2 mb-2" style="display:none">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <i class="bi bi-lock-fill"></i>
                                <strong>Date locked</strong> — no attendance edits allowed.
                                <div class="small mt-1" id="dLockDetails"></div>
                            </div>
                            @if(auth()->user() && auth()->user()->role === 'ceo')
                                <button type="button" class="btn btn-sm btn-outline-light bg-danger" onclick="unlockThisDate()">
                                    <i class="bi bi-unlock"></i> Unlock (CEO)
                                </button>
                            @endif
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-7">
                        {{-- LEFT COLUMN: editable controls (times, shift, OT, SIL, day-off) --}}
                    <table class="table table-sm table-borderless mb-0" style="font-size:.85rem">
                        <tr><td class="text-muted" style="width:100px">Employee</td><td class="fw-semibold" id="dEmployee"></td></tr>
                        <tr><td class="text-muted">Date</td><td class="fw-semibold" id="dDate"></td></tr>
                        <tr><td class="text-muted">Status</td><td class="fw-semibold" id="dStatus"></td></tr>
                        <tr>
                            <td class="text-muted">Shift</td>
                            <td>
                                <select class="form-select form-select-sm" id="dShiftSelect" style="max-width:320px" onchange="onShiftDropdownChange()">
                                    @foreach($shifts as $shift)
                                        @php
                                            $sStart = \Carbon\Carbon::parse($shift->start_time)->format('g:i A');
                                            $sEnd   = \Carbon\Carbon::parse($shift->end_time)->format('g:i A');
                                            $lStart = \Carbon\Carbon::parse($shift->lunch_start)->format('g:i A');
                                            $lEnd   = \Carbon\Carbon::parse($shift->lunch_end)->format('g:i A');
                                        @endphp
                                        <option value="{{ $shift->id }}"
                                                data-start="{{ \Carbon\Carbon::parse($shift->start_time)->format('g:i A') }}"
                                                data-end="{{ \Carbon\Carbon::parse($shift->end_time)->format('g:i A') }}"
                                                data-lunch-start="{{ \Carbon\Carbon::parse($shift->lunch_start)->format('g:i A') }}"
                                                data-lunch-end="{{ \Carbon\Carbon::parse($shift->lunch_end)->format('g:i A') }}">{{ $shift->name }} ({{ $sStart }} - {{ $sEnd }}, Lunch {{ $lStart }} - {{ $lEnd }})</option>
                                    @endforeach
                                </select>
                                <div class="small text-muted mt-1" id="dShiftChangedNote" style="display:none">
                                    <i class="bi bi-exclamation-circle text-warning"></i> Shift changed — will save on <strong>Save All Changes</strong>.
                                </div>
                            </td>
                        </tr>
                        <tr id="dScheduleRow"><td class="text-muted">Schedule</td><td id="dSchedule"></td></tr>
                        <tr id="dLunchBreakRow"><td class="text-muted">Lunch Break</td><td id="dLunchBreak" class="text-info"></td></tr>
                        <tr>
                            <td colspan="2" class="pt-2">
                                <button type="button" class="btn btn-sm btn-outline-primary w-100" id="dFillFromShiftBtn" onclick="showFillFromShiftForm()">
                                    <i class="bi bi-calendar-check"></i> Fill Whole Day from Shift Schedule
                                </button>
                                <div id="dFillFromShiftForm" class="mt-2" style="display:none">
                                    <input type="text" class="form-control form-control-sm mb-1"
                                           id="dFillReason"
                                           placeholder="Reason (required, min 3 chars)"
                                           minlength="3" maxlength="500">
                                    <div class="d-flex gap-1">
                                        <button type="button" class="btn btn-sm btn-success flex-fill" onclick="submitFillFromShift()">
                                            <i class="bi bi-check-lg"></i> Apply
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="hideFillFromShiftForm()">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </div>
                                    <div id="dFillMsg" class="small mt-1" style="display:none"></div>
                                </div>
                            </td>
                        </tr>
                        <tr><td colspan="2"><hr class="my-1"></td></tr>
                        @foreach([['field'=>'time_in','label'=>'Time In'],['field'=>'lunch_out','label'=>'Lunch Out'],['field'=>'lunch_in','label'=>'Lunch In'],['field'=>'time_out','label'=>'Time Out']] as $tf)
                        <tr>
                            <td class="text-muted align-top pt-2">{{ $tf['label'] }}</td>
                            <td>
                                <div class="d-flex gap-1 align-items-center flex-wrap">
                                    <input type="text" class="form-control form-control-sm time-input"
                                           data-time-box placeholder="7:00 PM" autocomplete="off" aria-label="{{ $tf['label'] }}"
                                           id="dInput_{{ $tf['field'] }}" data-field="{{ $tf['field'] }}"
                                           oninput="markAllDirty()"
                                           style="max-width:130px">
                                    <select class="form-select form-select-sm punch-picker"
                                            data-target="dInput_{{ $tf['field'] }}"
                                            title="Pick from raw punches"
                                            style="max-width:130px">
                                        <option value="">Punches…</option>
                                    </select>
                                    <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 time-clear-btn"
                                            data-field="{{ $tf['field'] }}" title="Mark for deletion (applies on Save All)"
                                            onclick="markFieldForClear('{{ $tf['field'] }}')">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                    <span class="small text-danger" id="dClearFlag_{{ $tf['field'] }}" style="display:none">
                                        <i class="bi bi-trash-fill"></i> will be cleared
                                        <a href="#" class="ms-1" onclick="unmarkFieldForClear('{{ $tf['field'] }}'); return false;">undo</a>
                                    </span>
                                </div>
                            </td>
                        </tr>
                        @endforeach
                        {{-- Shared reason + Save All button --}}
                        <tr>
                            <td colspan="2" class="pt-3">
                                <label class="fw-semibold small mb-1">Reason (required for any edit, min 3 chars):</label>
                                <input type="text" class="form-control form-control-sm mb-2" id="dSaveAllReason"
                                       placeholder="One reason applied to all changes below"
                                       minlength="3" maxlength="500">
                                <button type="button" class="btn btn-primary btn-sm w-100" id="dSaveAllBtn" onclick="saveAllChanges()">
                                    <i class="bi bi-save"></i> Save All Changes
                                </button>
                                <div id="dSaveAllMsg" class="small mt-1" style="display:none"></div>
                            </td>
                        </tr>
                        <tr class="computed-row"><td colspan="2"><hr class="my-1"></td></tr>
                        <tr class="computed-row"><td class="text-muted">Work</td><td id="dWork"></td></tr>
                        <tr class="computed-row"><td class="text-muted">Late</td><td id="dLate"></td></tr>
                        <tr class="computed-row"><td class="text-muted">Undertime</td><td id="dEarly"></td></tr>
                        <tr id="dNotesRow" class="computed-row"><td class="text-muted">Notes</td><td id="dNotes"></td></tr>
                    </table>

                    {{-- ============================================================
                         Overtime section — approved OT hours with its OWN save button
                         (separate from Save All Changes above; own reason input).
                         ============================================================ --}}
                    <div class="border rounded p-2 mt-2 bg-light">
                        <div class="fw-semibold small mb-2"><i class="bi bi-stopwatch"></i> Overtime (approved)</div>
                        <div class="d-flex gap-1 align-items-center flex-wrap mb-2">
                            <input type="number" step="0.25" min="0" max="24" class="form-control form-control-sm no-spinner"
                                   id="dApprovedOtHours" placeholder="hours"
                                   style="max-width:130px">
                            <span class="small text-muted">hours</span>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2"
                                    id="dClearApprovedOtBtn" title="Revert to auto-computed OT"
                                    onclick="revertOtToAuto()">
                                <i class="bi bi-arrow-counterclockwise"></i> revert to auto
                            </button>
                        </div>
                        <input type="text" class="form-control form-control-sm mb-2" id="dOtReason"
                               placeholder="Reason (required, min 3 chars)"
                               minlength="3" maxlength="500">
                        <div class="small mb-1">
                            Photos as proof: a screenshot of the chat, or a picture.
                            <span class="text-muted">Sent photos can't be removed.</span>
                        </div>
                        <div class="mb-2">@include('attendance-calendar._photo-tray', ['tray' => 'ot'])</div>
                        <button type="button" class="btn btn-success btn-sm w-100" id="dSaveOtBtn" onclick="saveApprovedOt()">
                            <i class="bi bi-save"></i> Save OT Only
                        </button>
                        <div class="small text-muted mt-1">
                            Effective OT: <span id="dOT" class="fw-semibold">—</span>
                            <span id="dApprovedOtHint" class="ms-2" style="display:none"></span>
                        </div>
                        <div id="dOtMsg" class="small mt-1" style="display:none"></div>
                    </div>
                    {{-- Day-off actions (same as day-off-calendar) — available on Present cells too --}}
                    <hr class="my-2">
                    <p class="text-muted small mb-2 text-center">Manage rest day for this date:</p>
                    <input type="text" class="form-control form-control-sm mb-2" id="dDayOffReason"
                           placeholder="Reason (required, min 3 chars) — needed for any rest-day action"
                           minlength="3" maxlength="500">
                    <div class="d-flex gap-2 justify-content-center flex-wrap">
                        <button class="btn btn-sm btn-outline-primary dayoff-action-btn" onclick="toggleDayOff('add_day_off')">
                            <i class="bi bi-calendar-x"></i> Mark as Rest Day
                        </button>
                        <button class="btn btn-sm btn-outline-warning dayoff-action-btn" onclick="toggleDayOff('cancel_day_off')">
                            <i class="bi bi-calendar-check"></i> Cancel Rest Day
                        </button>
                        <button class="btn btn-sm btn-outline-secondary dayoff-action-btn" onclick="toggleDayOff('remove_override')">
                            <i class="bi bi-arrow-counterclockwise"></i> Remove Override
                        </button>
                    </div>
                    <div id="dayOffMsgPresent" class="small mt-2 text-center" style="display:none"></div>

                    {{-- ============================================================
                         SIL section — apply / remove Service Incentive Leave for this date.
                         Also lets CEO toggle eligibility and adjust the year's total balance.
                         ============================================================ --}}
                    <hr class="my-2">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div class="fw-semibold small"><i class="bi bi-cup-hot"></i> Service Incentive Leave</div>
                        <div class="small">
                            <span id="dSilBalanceLabel" class="badge bg-info text-dark">SIL: — remaining</span>
                        </div>
                    </div>
                    <div id="dSilEligibleNote" class="alert alert-warning py-1 px-2 small mb-2" style="display:none">
                        <i class="bi bi-exclamation-triangle"></i> Employee is not SIL-eligible.
                        Enable SIL and set the yearly balance on
                        <a href="#" id="dSilManageLink" target="_blank">the Employee edit page</a>.
                    </div>
                    <div id="dSilAppliedNote" class="alert alert-info py-1 px-2 small mb-2" style="display:none">
                        <i class="bi bi-check-circle"></i> <strong id="dSilAppliedTitle">SIL is applied</strong> for this date.
                        <div class="small text-muted mt-1"><span id="dSilAppliedDetails"></span></div>
                    </div>
                    {{-- Spec 015: a whole day or half a day. To change one into the other, remove the SIL and apply it again. --}}
                    <select class="form-select form-select-sm mb-1" id="dSilDays" aria-label="SIL length">
                        <option value="1" selected>Whole day</option>
                        <option value="0.5">Half day</option>
                    </select>
                    <input type="text" class="form-control form-control-sm mb-1" id="dSilReason"
                           placeholder="Reason for applying SIL (required, min 3 chars)"
                           minlength="3" maxlength="500">
                    <div class="d-flex gap-2 justify-content-center flex-wrap">
                        <button type="button" class="btn btn-sm btn-outline-info flex-fill" id="dApplySilBtn" onclick="applySilForDate()">
                            <i class="bi bi-cup-hot"></i> Apply SIL
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger flex-fill" id="dRemoveSilBtn" onclick="removeSilForDate()" style="display:none">
                            <i class="bi bi-x-circle"></i> Remove SIL
                        </button>
                    </div>
                    <div id="dSilMsg" class="small mt-2 text-center" style="display:none"></div>
                        </div>{{-- /col-md-7 --}}

                        <div class="col-md-5">
                            {{-- RIGHT COLUMN: Edit History + Raw Punches viewer --}}
                            <div class="mb-2 text-center">
                                <button type="button" class="btn btn-sm btn-outline-info w-100" onclick="openPunchesModal()">
                                    <i class="bi bi-clock-history"></i> View Raw Punches
                                </button>
                            </div>
                            <div id="dOverrideHistory" class="override-history" style="display:none">
                                <div class="fw-semibold mb-1" style="color:#6f42c1"><i class="bi bi-pencil-square"></i> Edit History</div>
                                <div id="dOverrideList"></div>
                            </div>
                            <div id="dOverrideEmpty" class="text-muted small text-center py-3">
                                <i class="bi bi-info-circle"></i> No edit history for this date yet.
                            </div>
                        </div>{{-- /col-md-5 --}}
                    </div>{{-- /row --}}
                </div>

                {{-- Absent / Day Off detail --}}
                {{-- Legacy container (no longer used; kept as empty stub so JS won't crash on missing element) --}}
                <div id="detailNoData" style="display:none"></div>
            </div>
        </div>
    </div>
</div>

{{-- Edit Time Modal --}}
<div class="modal fade" id="editTimeModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title">Edit Time</h6>
                <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="editAttDayId">
                <input type="hidden" id="editField">
                <div class="mb-2">
                    <label class="form-label small fw-semibold" id="editFieldLabel" for="editTimeValue">Time</label>
                    <input type="text" class="form-control form-control-sm" id="editTimeValue" data-time-box placeholder="7:00 PM" autocomplete="off">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Reason <span class="text-danger">*</span></label>
                    <input type="text" class="form-control form-control-sm" id="editReason" placeholder="Reason for override..." minlength="3" maxlength="500">
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-sm btn-primary flex-fill" onclick="saveOverride()"><i class="bi bi-check-lg"></i> Save</button>
                    <button class="btn btn-sm btn-outline-danger" onclick="clearTimeValue()" title="Clear this time value"><i class="bi bi-x-lg"></i> Clear</button>
                </div>
                <div id="editError" class="text-danger small mt-2" style="display:none"></div>
                <div id="editSuccess" class="text-success small mt-2" style="display:none"></div>
            </div>
        </div>
    </div>
</div>

{{-- Raw Punches Modal --}}
<div class="modal fade" id="punchesModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title">
                    <i class="bi bi-clock-history"></i>
                    Raw Punches
                </h6>
                <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body py-2">
                <div class="small text-muted mb-2">
                    <span id="pEmployee" class="fw-semibold"></span> — <span id="pDate"></span>
                </div>
                <div id="punchesLoading" class="text-center text-muted py-3" style="display:none">
                    <div class="spinner-border spinner-border-sm" role="status"></div>
                    <div class="small mt-1">Loading...</div>
                </div>
                <div id="punchesEmpty" class="text-center text-muted py-3" style="display:none">
                    <i class="bi bi-info-circle"></i> No raw punches recorded for this date.
                </div>
                <ol id="punchesList" class="list-group list-group-numbered list-group-flush" style="font-family: monospace;"></ol>
                <div class="small text-muted mt-2"><span id="pCount">0</span> punches total.</div>
            </div>
        </div>
    </div>
</div>

{{-- ============================================================
     Bulk Action Modal — opens when the user clicks a date column header.
     Applies a chosen action to many (employee, date) pairs in one call.
     ============================================================ --}}
<div class="modal fade" id="bulkActionModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title">
                    <i class="bi bi-list-check"></i>
                    Bulk Action — <span id="bulkDateLabel"></span>
                </h6>
                <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                {{-- Date lock banner + CEO lock/unlock controls --}}
                <div id="bulkLockBanner" class="alert alert-danger py-2 mb-3" style="display:none">
                    <i class="bi bi-lock-fill"></i>
                    <strong>Date locked</strong> — no attendance edits allowed.
                    <div class="small mt-1" id="bulkLockDetails"></div>
                </div>
                @if(auth()->user() && auth()->user()->role === 'ceo')
                <div id="bulkLockControls" class="mb-3 border rounded p-2 bg-light">
                    <div class="fw-semibold small mb-2"><i class="bi bi-lock"></i> Lock / Unlock this date (CEO only):</div>
                    <input type="text" class="form-control form-control-sm mb-2" id="bulkLockReason"
                           placeholder="Reason for lock/range-lock (required, min 3 chars)"
                           minlength="3" maxlength="500">
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" class="btn btn-sm btn-outline-danger" id="bulkLockDateBtn" onclick="bulkLockDate()">
                            <i class="bi bi-lock-fill"></i> Lock This Date
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="bulkLockRangeBtn" onclick="bulkLockRangeAskDates()">
                            <i class="bi bi-calendar-x"></i> Lock Range (Cutoff)
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-success" id="bulkUnlockDateBtn" onclick="bulkUnlockDate()" style="display:none">
                            <i class="bi bi-unlock"></i> Unlock This Date
                        </button>
                    </div>
                </div>
                @endif

                <div class="mb-3">
                    <label class="fw-semibold small mb-1">Employees on this date:</label>
                    <div class="d-flex gap-2 mb-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="bulkSelectAll(true)">Select all</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="bulkSelectAll(false)">Clear</button>
                        <span class="small text-muted align-self-center ms-2"><span id="bulkSelectedCount">0</span> selected</span>
                    </div>
                    <div id="bulkEmployeeList" class="border rounded p-2" style="max-height:220px; overflow-y:auto; font-size:.85rem;">
                        <!-- populated by JS -->
                    </div>
                </div>

                <div class="mb-3">
                    <label class="fw-semibold small mb-1">Reason (required, min 3 chars) — applied to all actions below:</label>
                    <input type="text" class="form-control form-control-sm" id="bulkReason"
                           placeholder="e.g., All punched together — device offline"
                           minlength="3" maxlength="500">
                </div>

                {{-- Quick fill: uses each employee's own shift (no manual times needed) --}}
                <div class="mb-3">
                    <button type="button" class="btn btn-outline-primary w-100" id="bulkFillFromShiftBtn" onclick="doBulkFillFromShift()">
                        <i class="bi bi-calendar-check"></i>
                        <strong>Fill Whole Day from each employee's Shift Schedule</strong>
                    </button>
                    <div class="small text-muted mt-1"><i class="bi bi-info-circle"></i> Uses each employee's own shift's start/end/lunch — no typing needed.</div>
                </div>

                {{-- Custom times: type once, applies same to all --}}
                <div class="mb-3 border rounded p-2 bg-light">
                    <div class="fw-semibold small mb-2"><i class="bi bi-stopwatch"></i> Set custom times (same for ALL selected):</div>
                    <div class="row g-2 mb-2">
                        <div class="col-6 col-md-3">
                            <label class="small text-muted" for="bulkTimeIn">Time In</label>
                            <input type="text" class="form-control form-control-sm" id="bulkTimeIn" data-time-box placeholder="7:00 PM" autocomplete="off">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="small text-muted" for="bulkLunchOut">Lunch Out</label>
                            <input type="text" class="form-control form-control-sm" id="bulkLunchOut" data-time-box placeholder="7:00 PM" autocomplete="off">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="small text-muted" for="bulkLunchIn">Lunch In</label>
                            <input type="text" class="form-control form-control-sm" id="bulkLunchIn" data-time-box placeholder="7:00 PM" autocomplete="off">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="small text-muted" for="bulkTimeOut">Time Out</label>
                            <input type="text" class="form-control form-control-sm" id="bulkTimeOut" data-time-box placeholder="7:00 PM" autocomplete="off">
                        </div>
                    </div>
                    <button type="button" class="btn btn-success btn-sm w-100" onclick="doBulkSetTimes()">
                        <i class="bi bi-check-lg"></i> Save Custom Times
                    </button>
                    <div class="small text-muted mt-1"><i class="bi bi-info-circle"></i> Blank fields are left unchanged.</div>
                </div>

                {{-- Rest-day toggles --}}
                <div class="mb-3">
                    <div class="fw-semibold small mb-2"><i class="bi bi-calendar2-week"></i> Manage rest day for this date:</div>
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" class="btn btn-sm btn-outline-primary flex-fill" onclick="doBulkDayOffAction('add_day_off')">
                            <i class="bi bi-calendar-x"></i> Mark all as Rest Day
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-warning flex-fill" onclick="doBulkDayOffAction('cancel_day_off')">
                            <i class="bi bi-calendar-check"></i> Cancel Rest Day
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary flex-fill" onclick="doBulkDayOffAction('remove_override')">
                            <i class="bi bi-arrow-counterclockwise"></i> Remove Override
                        </button>
                    </div>
                </div>

                <div id="bulkResult" class="small" style="display:none"></div>

                {{-- Hidden mirror of selection so existing submitBulkAction can still read from #bulkActionSelect --}}
                <select id="bulkActionSelect" class="d-none">
                    <option value="fill_from_shift"></option>
                    <option value="set_times"></option>
                    <option value="add_day_off"></option>
                    <option value="cancel_day_off"></option>
                    <option value="remove_override"></option>
                </select>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@include('partials.photo-viewer')
@include('attendance-calendar._photo-tray-script')
@endsection

@push('scripts')
@include('partials.time-box')
<script>
    function toggleFilters() {
        const ft = document.getElementById('filterType').value;
        document.getElementById('deptFilterCol').style.display = ft === 'department' ? '' : 'none';
        document.getElementById('empFilterCol').style.display = ft === 'employee' ? '' : 'none';
    }

    // Cutoff quick-set: fills the date inputs then submits the filter form.
    function setCutoffDates(from, to) {
        const fromInput = document.querySelector('input[name="date_from"]');
        const toInput   = document.querySelector('input[name="date_to"]');
        if (fromInput) fromInput.value = from;
        if (toInput)   toInput.value = to;
        // Submit the surrounding filter form so results reload with new range.
        (fromInput?.closest('form') || toInput?.closest('form'))?.submit();
    }

    const detailModal = new bootstrap.Modal(document.getElementById('detailModal'));
    const editTimeModal = new bootstrap.Modal(document.getElementById('editTimeModal'));
    const punchesModal = new bootstrap.Modal(document.getElementById('punchesModal'));
    const bulkActionModal = new bootstrap.Modal(document.getElementById('bulkActionModal'));

    // ================= BULK ACTION (click a date column header) =================
    // Track the current bulk-modal date + affected employees so submitBulkAction can send them.
    let bulkCurrentDate = null;

    function openBulkActionModal(th) {
        bulkCurrentDate = th.dataset.date;
        document.getElementById('bulkDateLabel').textContent = th.dataset.dayLabel || bulkCurrentDate;

        // Lock banner + toggle button in bulk modal.
        const isLocked = th.dataset.locked === '1';
        const banner   = document.getElementById('bulkLockBanner');
        const details  = document.getElementById('bulkLockDetails');
        const lockBtn  = document.getElementById('bulkLockDateBtn');
        const unlockBtn= document.getElementById('bulkUnlockDateBtn');
        if (banner)  banner.style.display  = isLocked ? '' : 'none';
        if (details && isLocked) details.textContent =
            'By ' + (th.dataset.lockBy || 'CEO') + ' on ' + (th.dataset.lockAt || '') + ' — "' + (th.dataset.lockReason || '') + '"';
        if (lockBtn)   lockBtn.style.display   = isLocked ? 'none' : '';
        if (unlockBtn) unlockBtn.style.display = isLocked ? '' : 'none';
        // When locked, disable the actionable buttons so users can't fire them (server also blocks).
        const disable = isLocked;
        document.getElementById('bulkFillFromShiftBtn').disabled = disable;
        document.querySelectorAll('#bulkActionModal .dayoff-action-btn, #bulkActionModal button[onclick^="doBulk"]').forEach(b => { b.disabled = disable; });

        // Scan the calendar table to find every cell in this date column and collect
        // each row's employee id/name/status (so the modal can show a checkbox list).
        const rows = document.querySelectorAll('table.cal-table tbody tr');
        const list = document.getElementById('bulkEmployeeList');
        list.innerHTML = '';
        rows.forEach(row => {
            const cell = row.querySelector('td[data-date="' + bulkCurrentDate + '"]');
            if (!cell) return;
            const empId = cell.dataset.employeeId;
            const empName = cell.dataset.employee || 'Unknown';
            const status = cell.dataset.status || '';
            const statusLabel = ({present:'Present', undertime:'UT', absent:'Absent', day_off:'Rest Day', rd_present:'RD-Present'})[status] || status;
            const statusColor = ({present:'#0f5132', undertime:'#664d03', absent:'#842029', day_off:'#084298', rd_present:'#ff4444'})[status] || '#666';
            const div = document.createElement('div');
            div.className = 'form-check';
            div.innerHTML = '<input class="form-check-input bulk-emp-cb" type="checkbox" checked '
                + 'value="' + empId + '" id="bulkCb_' + empId + '">'
                + '<label class="form-check-label" for="bulkCb_' + empId + '">'
                + empName + ' <small style="color:' + statusColor + '">(' + statusLabel + ')</small>'
                + '</label>';
            list.appendChild(div);
        });
        updateBulkSelectedCount();
        list.querySelectorAll('.bulk-emp-cb').forEach(cb => cb.addEventListener('change', function () {
            updateBulkSelectedCount();
            updateBulkTimeSuggestions();
        }));

        // Reset reason + result but let updateBulkTimeSuggestions() populate time inputs
        // from existing cell values (or leave blank + placeholder if none/varies).
        document.getElementById('bulkReason').value = '';
        document.getElementById('bulkResult').style.display = 'none';
        updateBulkTimeSuggestions();

        bulkActionModal.show();
    }

    function bulkSelectAll(checked) {
        document.querySelectorAll('.bulk-emp-cb').forEach(cb => cb.checked = checked);
        updateBulkSelectedCount();
        updateBulkTimeSuggestions();
    }

    function updateBulkSelectedCount() {
        const n = document.querySelectorAll('.bulk-emp-cb:checked').length;
        document.getElementById('bulkSelectedCount').textContent = n;
    }

    // Read the existing time values from the calendar cells for every selected employee.
    // If they all agree on a field, prefill that field so the user isn't re-typing what's already
    // there. If they differ, leave blank and hint via placeholder that values vary.
    function updateBulkTimeSuggestions() {
        const fields = [
            { field: 'time_in',   dataKey: 'timeIn',   inputId: 'bulkTimeIn' },
            { field: 'lunch_out', dataKey: 'lunchOut', inputId: 'bulkLunchOut' },
            { field: 'lunch_in',  dataKey: 'lunchIn',  inputId: 'bulkLunchIn' },
            { field: 'time_out',  dataKey: 'timeOut',  inputId: 'bulkTimeOut' },
        ];
        const selected = Array.from(document.querySelectorAll('.bulk-emp-cb:checked'));

        fields.forEach(f => {
            const input = document.getElementById(f.inputId);
            if (!input) return;
            if (selected.length === 0) {
                TimeBox.set(input, '');
                input.placeholder = '7:00 PM';
                return;
            }
            const values = new Set();
            selected.forEach(cb => {
                const cell = document.querySelector(
                    'table.cal-table tbody tr td[data-employee-id="' + cb.value + '"][data-date="' + bulkCurrentDate + '"]'
                );
                if (cell) {
                    const v = (cell.dataset[f.dataKey] || '').trim();
                    if (v) values.add(v);
                }
            });
            if (values.size === 1) {
                // All selected employees share the same value — prefill (its seconds are kept).
                TimeBox.set(input, Array.from(values)[0]);
                input.placeholder = 'same for all selected';
            } else if (values.size > 1) {
                // Selected employees have different existing values — leave blank; hint at variance.
                TimeBox.set(input, '');
                input.placeholder = 'varies (' + values.size + ' different) — type to override';
            } else {
                // Nobody has a value yet — blank with default placeholder.
                TimeBox.set(input, '');
                input.placeholder = 'blank — no existing value';
            }
        });
    }

    function onBulkActionChange() { /* no-op — retained for compat with old modal open reset */ }

    // Per-action wrappers — each validates its own inputs then delegates to sendBulkAction.
    function doBulkFillFromShift() {
        sendBulkAction('fill_from_shift', '📅 Fill Whole Day from Shift', {});
    }
    function doBulkSetTimes() {
        if (!TimeBox.ready(['bulkTimeIn', 'bulkLunchOut', 'bulkLunchIn', 'bulkTimeOut'])) {
            const unclear = document.getElementById('bulkResult');
            unclear.textContent = TimeBox.UNCLEAR;
            unclear.className = 'small text-danger';
            unclear.style.display = '';
            return;
        }
        const t = {
            time_in:   TimeBox.get('bulkTimeIn')   || null,
            lunch_out: TimeBox.get('bulkLunchOut') || null,
            lunch_in:  TimeBox.get('bulkLunchIn')  || null,
            time_out:  TimeBox.get('bulkTimeOut')  || null,
        };
        if (!t.time_in && !t.lunch_out && !t.lunch_in && !t.time_out) {
            const result = document.getElementById('bulkResult');
            result.textContent = 'Enter at least one time to save.';
            result.className = 'small text-danger';
            result.style.display = '';
            return;
        }
        sendBulkAction('set_times', '⏱ Save Custom Times', t);
    }
    function doBulkDayOffAction(action) {
        const labels = {
            add_day_off:    '🗓 Mark as Rest Day',
            cancel_day_off: '✅ Cancel Rest Day',
            remove_override:'↩ Remove Rest-Day Override',
        };
        sendBulkAction(action, labels[action] || action, {});
    }

    // Shared submission logic — validates reason + selection, confirms, POSTs, shows result.
    function sendBulkAction(action, actionLabel, extras) {
        const reason = (document.getElementById('bulkReason').value || '').trim();
        const empIds = Array.from(document.querySelectorAll('.bulk-emp-cb:checked')).map(cb => parseInt(cb.value, 10));
        const result = document.getElementById('bulkResult');

        result.style.display = 'none';

        if (empIds.length === 0) {
            result.textContent = 'Select at least one employee.';
            result.className = 'small text-danger';
            result.style.display = '';
            return;
        }
        if (reason.length < 3) {
            result.textContent = 'Reason is required (min 3 chars).';
            result.className = 'small text-danger';
            result.style.display = '';
            document.getElementById('bulkReason').focus();
            return;
        }

        if (!confirm('Apply "' + actionLabel + '" to ' + empIds.length + ' employee(s) on ' + bulkCurrentDate + '?')) return;

        const payload = Object.assign({
            date: bulkCurrentDate,
            employee_ids: empIds,
            action: action,
            reason: reason,
        }, extras);

        fetch('{{ url("/attendance-calendar/bulk-action") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify(payload),
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                // Refused as a whole (a locked date, nothing to set): nothing was written.
                result.textContent = data.message || 'Error.';
                result.className = 'small text-danger';
                result.style.display = '';
                return;
            }
            const f = (data.failures || []).length;
            // The server words the outcome: done at once, sent for approval, failed.
            let html = '<div class="alert alert-' + (f === 0 ? 'success' : 'warning') + ' py-2 mb-0">'
                + '<strong>' + escHtml(data.message || '') + '</strong> Page will reload…';
            if (f > 0) {
                html += '<ul class="mb-0 mt-1 small">';
                (data.failures || []).forEach(fl => {
                    html += '<li>' + escHtml(fl.name) + ' — ' + escHtml(fl.error || 'error') + '</li>';
                });
                html += '</ul>';
            }
            html += '</div>';
            result.innerHTML = html;
            result.className = 'small';
            result.style.display = '';
            setTimeout(() => location.reload(), 1500);
        })
        .catch(() => {
            result.textContent = 'Network error.';
            result.className = 'small text-danger';
            result.style.display = '';
        });
    }
    // ================= BULK LOCK / UNLOCK =================
    function bulkLockDate() {
        const reason = (document.getElementById('bulkLockReason').value || '').trim();
        if (reason.length < 3) { alert('Reason is required (min 3 chars) to lock.'); return; }
        if (!confirm('Lock ' + bulkCurrentDate + '? No attendance edits will be allowed until unlocked.')) return;
        fetch('{{ url("/attendance-calendar/lock-date") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ date: bulkCurrentDate, reason: reason }),
        })
        .then(r => r.json()).then(data => {
            if (data.success) location.reload();
            else alert(data.message || 'Error');
        }).catch(() => alert('Network error.'));
    }
    function bulkUnlockDate() {
        if (!confirm('Unlock ' + bulkCurrentDate + '?')) return;
        fetch('{{ url("/attendance-calendar/unlock-date") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ date: bulkCurrentDate }),
        })
        .then(r => r.json()).then(data => {
            if (data.success) location.reload();
            else alert(data.message || 'Error');
        }).catch(() => alert('Network error.'));
    }
    function bulkLockRangeAskDates() {
        const reason = (document.getElementById('bulkLockReason').value || '').trim();
        if (reason.length < 3) { alert('Reason is required (min 3 chars) to range-lock.'); return; }
        // Default the range to the visible calendar's date_from → date_to.
        const from = document.querySelector('input[name="date_from"]')?.value || bulkCurrentDate;
        const to   = document.querySelector('input[name="date_to"]')?.value   || bulkCurrentDate;
        const start = prompt('Start date (YYYY-MM-DD):', from);
        if (!start) return;
        const end = prompt('End date (YYYY-MM-DD):', to);
        if (!end) return;
        if (!confirm('Lock all dates from ' + start + ' to ' + end + '? This affects every day in the range.')) return;
        fetch('{{ url("/attendance-calendar/lock-range") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ start_date: start, end_date: end, reason: reason }),
        })
        .then(r => r.json()).then(data => {
            if (data.success) { alert(data.message); location.reload(); }
            else alert(data.message || 'Error');
        }).catch(() => alert('Network error.'));
    }
    // ================= /BULK LOCK =================

    // ================= /BULK ACTION =================

    let currentTd = null;
    // Set to true whenever a save/delete happens inside the current modal session.
    // We defer the calendar reload until the modal is dismissed so the user can make several
    // edits in a row without the pop-up disappearing after each one.
    let modalHasChanges = false;
    // Tracks whether the user pressed "revert to auto" on the OT input so Save All knows to clear
    // the approved value rather than treat blank as "no change".
    let clearApprovedOt = false;

    // "Revert to auto" — clears the approved OT via the save-all endpoint with a stock reason.
    // Uses its own confirm + reason input flow, independent of Save All Changes above.
    function revertOtToAuto() {
        if (!currentTd) return;
        const reason = (document.getElementById('dOtReason').value || '').trim();
        if (reason.length < 3) {
            otShowMessage('Reason is required (min 3 chars) to revert.', false);
            document.getElementById('dOtReason').focus();
            return;
        }
        if (!confirm('Revert approved OT back to the auto-computed value?')) return;
        sendOtSaveRequest({ clear_approved_ot: true, reason: reason });
    }

    // Save just the approved OT hours (own reason, own button, separate from Save All).
    function saveApprovedOt() {
        if (!currentTd) return;
        const hoursStr = document.getElementById('dApprovedOtHours').value;
        const reason   = (document.getElementById('dOtReason').value || '').trim();
        if (hoursStr === '') {
            otShowMessage('Enter OT hours (or click "revert to auto" to clear).', false);
            return;
        }
        if (reason.length < 3) {
            otShowMessage('Reason is required (min 3 chars).', false);
            document.getElementById('dOtReason').focus();
            return;
        }
        sendOtSaveRequest({ approved_ot_hours: hoursStr, reason: reason });
    }

    function otShowMessage(text, isSuccess) {
        const el = document.getElementById('dOtMsg');
        if (!el) return;
        el.textContent = text;
        el.className = 'small mt-1 ' + (isSuccess === null ? 'text-muted' : isSuccess ? 'text-success' : 'text-danger');
        el.style.display = '';
        if (isSuccess) setTimeout(() => { el.style.display = 'none'; }, 2000);
    }

    // Internal: POST just the OT portion to the same save-all endpoint (server processes OT
    // independently of the time fields since it's a separate section).
    async function sendOtSaveRequest(extras) {
        const btn = document.getElementById('dSaveOtBtn');
        if (btn) btn.disabled = true;
        const td = currentTd;
        const payload = Object.assign({
            employee_id: td.dataset.employeeId,
            date:        td.dataset.date,
        }, extras);
        const photos = await photoTrays.ot.blobs();
        if (td !== currentTd) return; // another day was opened while the photos were made smaller
        if (photos.length) otShowMessage('Sending the photos…', null);
        sendWithPhotos('{{ url("/attendance-calendar/save-all") }}', payload, photos)
        .then(data => {
            if (btn) btn.disabled = false;
            if (!data.success) { otShowMessage(data.message || 'Error.', false); return; }
            photoTrays.ot.clear();
            if (data.pending) {
                // Stored as a request: the overtime on screen stays the official one.
                document.getElementById('dOtReason').value = '';
                otShowMessage(data.message || 'Sent for approval.', true);
                modalHasChanges = true;
                showRequestSaved(data);
                return;
            }
            // Reflect updated OT + metrics
            if (data.metrics) {
                document.getElementById('dOT').textContent = fmtMin(data.metrics.overtime_minutes);
                if (currentTd) {
                    currentTd.dataset.effectiveOt = String(data.metrics.overtime_minutes);
                    if (data.metrics.approved_ot_hours !== null && data.metrics.approved_ot_hours !== undefined) {
                        currentTd.dataset.approvedOt = String(Math.round(data.metrics.approved_ot_hours * 60));
                        document.getElementById('dApprovedOtHours').value = data.metrics.approved_ot_hours;
                    } else {
                        currentTd.dataset.approvedOt = '';
                        document.getElementById('dApprovedOtHours').value = '';
                    }
                }
            }
            document.getElementById('dOtReason').value = '';
            otShowMessage(data.message || 'OT saved.', true);
            modalHasChanges = true;
        })
        .catch(() => { if (btn) btn.disabled = false; otShowMessage('Network error.', false); });
    }

    // "Add at least one photo" has been answered once one is added.
    photoTrays.ot.box.addEventListener('photos', function (event) {
        if (event.detail) document.getElementById('dOtMsg').style.display = 'none';
    });
    // "Send photos" shows once there is something to send.
    photoTrays.more.box.addEventListener('photos', function (event) {
        document.getElementById('dSendMorePhotosBtn').style.display = event.detail ? '' : 'none';
    });

    // Reload the calendar once, when the detail modal is closed, if any edits happened while open.
    document.getElementById('detailModal').addEventListener('hidden.bs.modal', function () {
        if (modalHasChanges) {
            modalHasChanges = false;
            location.reload();
        }
    });

    function openPunchesModal() {
        if (!currentTd) return;
        const employeeId = currentTd.getAttribute('data-employee-id');
        const employeeName = currentTd.getAttribute('data-employee') || '';
        const date = currentTd.getAttribute('data-date');

        document.getElementById('pEmployee').textContent = employeeName;
        document.getElementById('pDate').textContent = date;
        document.getElementById('punchesList').innerHTML = '';
        document.getElementById('punchesEmpty').style.display = 'none';
        document.getElementById('punchesLoading').style.display = '';
        document.getElementById('pCount').textContent = '0';
        punchesModal.show();

        fetch(`{{ route('attendance.punches') }}?employee_id=${encodeURIComponent(employeeId)}&date=${encodeURIComponent(date)}`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
            document.getElementById('punchesLoading').style.display = 'none';
            document.getElementById('pCount').textContent = data.count || 0;
            const list = document.getElementById('punchesList');
            list.innerHTML = '';
            if (!data.punches || data.punches.length === 0) {
                document.getElementById('punchesEmpty').style.display = '';
                return;
            }
            data.punches.forEach(p => {
                const li = document.createElement('li');
                li.className = 'list-group-item py-1 px-2';
                li.textContent = rawPunchText(p);
                if (p.next_day) {
                    const on = document.createElement('span');
                    on.className = 'small text-muted ms-2';
                    on.textContent = p.date;
                    li.appendChild(on);
                }
                list.appendChild(li);
            });
        })
        .catch(() => {
            document.getElementById('punchesLoading').style.display = 'none';
            document.getElementById('punchesEmpty').style.display = '';
            document.getElementById('punchesEmpty').textContent = 'Failed to load punches.';
        });
    }

    const statusLabels = {
        'present': 'Present',
        'undertime': 'Undertime',
        'absent': 'Absent',
        'day_off': 'Rest Day',
        'rd_present': 'Rest Day Worked',
        'sil': 'SIL (Service Incentive Leave)',
    };

    const statusColors = {
        'present': '#0f5132',
        'undertime': '#664d03',
        'absent': '#842029',
        'day_off': '#084298',
        'rd_present': '#ff4444',
        'sil': '#007a72',
    };

    const fieldLabels = {
        'time_in': 'Time In',
        'lunch_out': 'Lunch Out',
        'lunch_in': 'Lunch In',
        'time_out': 'Time Out',
    };

    function fmtMin(m) {
        m = parseInt(m) || 0;
        if (m === 0) return '0 min';
        const h = Math.floor(m / 60);
        const r = m % 60;
        if (h > 0 && r > 0) return h + 'h ' + r + 'm';
        if (h > 0) return h + 'h';
        return r + ' min';
    }

    function fmtTime12(hhmm) {
        if (!hhmm) return '-';
        const [h, m] = hhmm.split(':').map(Number);
        const ampm = h >= 12 ? 'PM' : 'AM';
        const h12 = h % 12 || 12;
        return h12 + ':' + String(m).padStart(2, '0') + ' ' + ampm;
    }

    // Manual "Compute Attendance" button — bulk recompute for the visible date range.
    // Uses the calendar's date_from / date_to inputs. Respects manual overrides.
    document.addEventListener('DOMContentLoaded', function () {
        const btn = document.getElementById('computeAttendanceBtn');
        if (!btn) return;
        btn.addEventListener('click', function () {
            const dateFrom = document.querySelector('input[name="date_from"]')?.value;
            const dateTo   = document.querySelector('input[name="date_to"]')?.value;
            if (!dateFrom || !dateTo) { alert('Please set a date range first.'); return; }

            const label = document.getElementById('computeAttendanceLabel');
            const origText = label.textContent;
            label.textContent = 'Computing...';
            btn.disabled = true;

            fetch('{{ url("/attendance-calendar/compute") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ start_date: dateFrom, end_date: dateTo }),
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    label.textContent = 'Done — reloading...';
                    setTimeout(() => location.reload(), 500);
                } else {
                    label.textContent = origText;
                    btn.disabled = false;
                    alert('Error: ' + (data.message || 'Unknown'));
                }
            })
            .catch(() => {
                label.textContent = origText;
                btn.disabled = false;
                alert('Network error. Please try again.');
            });
        });
    });

    // Shift dropdown is always visible now; changes are batched into Save All.
    // These two helpers are kept as no-ops so any leftover callers don't crash.
    function showShiftEditor() { onShiftDropdownChange(); }
    function cancelShiftEditor() {
        // Revert dropdown to the original shift for this cell if one is stored
        if (currentTd && currentTd.dataset.shiftId) {
            const sel = document.getElementById('dShiftSelect');
            if (sel) sel.value = currentTd.dataset.shiftId;
            onShiftDropdownChange();
        }
    }
    // Called whenever the shift dropdown changes: refresh the schedule/lunch preview rows and
    // flip the "changed" indicator if the new value differs from the cell's original shift.
    function onShiftDropdownChange() {
        updateShiftPreview();
        const sel = document.getElementById('dShiftSelect');
        const note = document.getElementById('dShiftChangedNote');
        if (!sel || !note) return;
        const originalId = currentTd?.dataset.shiftId || '';
        note.style.display = (originalId && sel.value !== originalId) ? '' : 'none';
        // Refresh the Schedule / Lunch Break rows to reflect the previewed shift immediately.
        const opt = sel.selectedOptions[0];
        if (opt) {
            const sched = (opt.dataset.start || '') + ' — ' + (opt.dataset.end || '');
            const lunch = (opt.dataset.lunchStart || '') + ' — ' + (opt.dataset.lunchEnd || '');
            const s = document.getElementById('dSchedule');
            const l = document.getElementById('dLunchBreak');
            if (s) s.textContent = sched;
            if (l) l.textContent = lunch;
        }
    }
    // Reads data-* attributes from the selected <option> to show the shift's schedule + lunch preview.
    function updateShiftPreview() {
        const sel = document.getElementById('dShiftSelect');
        if (!sel) return;
        const opt = sel.selectedOptions[0];
        if (!opt) return;
        const sched = (opt.dataset.start || '') + ' — ' + (opt.dataset.end || '');
        const lunch = (opt.dataset.lunchStart || '') + ' — ' + (opt.dataset.lunchEnd || '');
        // Legacy preview elements were removed with the old shift editor — guard against missing ids.
        const s = document.getElementById('dShiftPreviewSched');
        const l = document.getElementById('dShiftPreviewLunch');
        if (s) s.textContent = sched;
        if (l) l.textContent = lunch;
    }
    function saveShiftForDay() {
        if (!currentTd) return;
        const empId  = currentTd.dataset.employeeId;
        const date   = currentTd.dataset.date;
        const shiftId = document.getElementById('dShiftSelect').value;
        const msg    = document.getElementById('dShiftEditorMsg');
        msg.style.display = 'none';

        fetch('{{ url("/attendance-calendar/assign-shift") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            // The reason matters when the change has to wait for approval; the server decides that.
            body: JSON.stringify({
                employee_id: empId, date: date, shift_id: shiftId,
                reason: (document.getElementById('dSaveAllReason')?.value || '').trim() || null,
            }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                msg.textContent = data.message + ' Reloading...';
                msg.className = 'small mt-1 text-success';
                msg.style.display = '';
                setTimeout(() => location.reload(), 700);
            } else {
                msg.textContent = data.message || 'Error.';
                msg.className = 'small mt-1 text-danger';
                msg.style.display = '';
            }
        })
        .catch(() => {
            msg.textContent = 'Network error. Please try again.';
            msg.className = 'small mt-1 text-danger';
            msg.style.display = '';
        });
    }

    // Populate the Schedule and Lunch Break rows in the detail modal from the cell's data-* attributes.
    // Hides the rows entirely when no shift is resolved for the date.
    function setShiftScheduleRows(td) {
        const schedule = td.dataset.shiftSchedule || '';
        const lunch    = td.dataset.shiftLunch || '';
        const schedRow = document.getElementById('dScheduleRow');
        const lunchRow = document.getElementById('dLunchBreakRow');
        if (schedule) {
            document.getElementById('dSchedule').textContent = schedule;
            if (schedRow) schedRow.style.display = '';
        } else if (schedRow) {
            schedRow.style.display = 'none';
        }
        if (lunch) {
            document.getElementById('dLunchBreak').textContent = lunch;
            if (lunchRow) lunchRow.style.display = '';
        } else if (lunchRow) {
            lunchRow.style.display = 'none';
        }
    }

    // ===== requests: pure part =====
    // No page element and no server address in these three functions: they turn the list of a
    // day's requests, as the server sends it, into what the cell and the modal show.

    // Text typed by people (names, reasons) goes into the page as text, never as markup.
    function escHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    // What the cell shows: how many requests wait, and the text of its marker.
    function summarizeDayRequests(items, locked) {
        const pendingCount = (items || []).filter(r => r.status === 'pending').length;
        return {
            pendingCount: pendingCount,
            markText: pendingCount > 0 ? 'Pending' + (locked ? ' (date locked)' : '') : '',
        };
    }

    // The photos of an overtime request as thumbnails, as partials/photo-strip has them on the
    // other pages. A tap opens them large.
    function photoStrip(urls) {
        if (!urls) return '';
        if (!urls.length) return '<div class="photo-strip"><span class="photo-none"><i class="bi bi-image"></i> No photo</span></div>';
        return '<div class="photo-strip">' + urls.map((url, n) =>
            '<button type="button" class="photo-thumb" data-photo="' + escHtml(url) + '" aria-label="Open photo ' + (n + 1) + ' of ' + urls.length + '">'
            + '<img src="' + escHtml(url) + '" alt="Photo ' + (n + 1) + '" loading="lazy"></button>').join('') + '</div>';
    }

    // What the modal's panel shows. confirmingId is the request whose "Withdraw" was pressed:
    // it gets "Yes, withdraw" and "Cancel" in place of its buttons.
    function requestsPanel(items, locked, confirmingId) {
        let html = '';
        let anyPending = false;
        (items || []).forEach(function (r) {
            if (r.status === 'rejected') {
                html += '<div class="req-entry"><strong>' + escHtml(r.label) + '</strong>: asked ' + escHtml(r.requested)
                    + '<br><span class="text-danger fw-semibold">' + escHtml('Rejected: ' + r.reason) + '</span>'
                    + '<br><small class="text-muted">asked by ' + escHtml(r.requester) + ', rejected by ' + escHtml(r.by) + '</small>' + photoStrip(r.photos) + '</div>';
                return;
            }
            anyPending = true;
            const id = parseInt(r.id, 10);
            html += '<div class="req-entry" data-request-id="' + id + '"><strong>' + escHtml(r.label) + '</strong>: asked <strong>' + escHtml(r.requested) + '</strong>'
                + ' <span class="text-muted">(official: ' + escHtml(r.official) + ')</span>'
                + '<br><span class="fst-italic">"' + escHtml(r.reason) + '"</span>'
                + '<br><small class="text-muted">asked by ' + escHtml(r.requester) + ' on ' + escHtml(r.asked_at) + '</small>' + photoStrip(r.photos);
            if (r.mine && confirmingId === id) {
                html += '<div class="mt-1 req-confirm"><span class="me-2 fw-semibold">Withdraw this request?</span>'
                    + '<button type="button" class="btn btn-sm btn-danger py-0 me-1" onclick="withdrawRequest(' + id + ')">Yes, withdraw</button>'
                    + '<button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="cancelWithdrawRequest()">Cancel</button></div>';
            } else if (r.mine) {
                html += '<div class="mt-1">';
                if (r.changeable && !locked) {
                    html += '<button type="button" class="btn btn-sm btn-outline-secondary py-0 me-1" onclick="changeRequest(' + id + ', \'' + escHtml(r.field) + '\')">Change</button>';
                }
                html += '<button type="button" class="btn btn-sm btn-outline-danger py-0" onclick="askWithdrawRequest(' + id + ')">Withdraw</button></div>';
            }
            html += '</div>';
        });
        return {
            html: html,
            title: anyPending ? (locked ? 'Pending approval (date locked)' : 'Pending approval') : 'Request not approved',
        };
    }
    // ===== /requests: pure part =====

    // ===== requests: page part =====
    let withdrawConfirmId = null;

    function cellRequests(td) {
        try { return JSON.parse(td.dataset.requests || '[]'); } catch (e) { return []; }
    }

    // The requests of the opened day in the modal's panel. What a day's requests are always
    // comes from the server, with the page or with the reply to a save.
    function renderRequests(td) {
        const panel = document.getElementById('dPendingPanel');
        const list  = document.getElementById('dPendingList');
        const title = document.getElementById('dPendingTitle');
        if (!panel || !list) return;

        const items = cellRequests(td);
        const more = document.getElementById('dMorePhotos');
        if (more) more.style.display = items.some(r => r.can_add_photos) && td.dataset.locked !== '1' ? '' : 'none';
        if (!items.length) { panel.style.display = 'none'; list.innerHTML = ''; return; }

        const view = requestsPanel(items, td.dataset.locked === '1', withdrawConfirmId);
        if (title) title.textContent = view.title;
        list.innerHTML = view.html;
        panel.style.display = '';
    }

    // Put the day's requests, as a reply from the server lists them, on the cell (marker and
    // data) and, when that day is open, in the modal: the page shows what was saved at once.
    function applyDayRequests(td, items) {
        if (!td) return;
        items = items || [];
        td.dataset.requests = JSON.stringify(items);

        const summary = summarizeDayRequests(items, td.dataset.locked === '1');
        let mark = td.querySelector('.cal-pending-mark');
        if (summary.pendingCount > 0) {
            td.dataset.pendingCount = String(summary.pendingCount);
            td.classList.add('cal-cell-pending');
            if (!mark) {
                mark = document.createElement('span');
                mark.className = 'cal-pending-mark';
                mark.title = 'Pending approval';
                td.appendChild(mark);
            }
            mark.textContent = summary.markText;
        } else {
            delete td.dataset.pendingCount;
            td.classList.remove('cal-cell-pending');
            if (mark) mark.remove();
        }
        if (td === currentTd) renderRequests(td);
    }

    // The message of the pending panel, at the top of the modal. It stays until the next action.
    function requestMessage(text, isSuccess) {
        const msg = document.getElementById('dPendingMsg');
        if (!msg) return;
        msg.textContent = text;
        msg.className = 'small mt-1 fw-semibold ' + (isSuccess ? 'text-success' : 'text-danger');
        msg.style.display = text ? '' : 'none';
    }

    // After a save that was stored as a request: the cell gets its marker, the panel at the top
    // of the modal lists the request with the server's message, and the modal stays open, as it
    // does after a direct save.
    function showRequestSaved(data) {
        if (!currentTd || !data || !data.day_requests) return;
        withdrawConfirmId = null;
        applyDayRequests(currentTd, data.day_requests);
        requestMessage(data.message || 'Sent for approval.', true);
        const panel = document.getElementById('dPendingPanel');
        if (panel && panel.scrollIntoView) panel.scrollIntoView({ block: 'nearest' });
    }

    function requestPost(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify(body || {}),
        }).then(r => r.json());
    }

    // "Withdraw" asks in the page, in the row of the request itself.
    function askWithdrawRequest(id) {
        withdrawConfirmId = id;
        requestMessage('', true);
        if (currentTd) renderRequests(currentTd);
    }
    function cancelWithdrawRequest() {
        withdrawConfirmId = null;
        if (currentTd) renderRequests(currentTd);
    }

    // Take a pending request of one's own back. The server checks whose it is.
    function withdrawRequest(id) {
        const td = currentTd;
        withdrawConfirmId = null;
        requestPost('{{ url("/attendance-requests") }}/' + id + '/withdraw')
            .then(data => {
                if (data.success) {
                    modalHasChanges = true;
                    applyDayRequests(td, data.day_requests || []);
                    requestMessage(data.message || 'Request withdrawn.', true);
                    // With nothing left to show the panel is gone: say it where the save messages are.
                    if (!(data.day_requests || []).length) {
                        flashMessage(document.getElementById('dSaveAllMsg'), data.message || 'Request withdrawn.', true);
                    }
                } else {
                    if (td) renderRequests(td);
                    requestMessage(data.message || 'Error.', false);
                }
            })
            .catch(() => { if (td) renderRequests(td); requestMessage('Network error.', false); });
    }

    // Add the photos picked in the panel to one's own waiting overtime request.
    async function sendMorePhotos() {
        const td = currentTd;
        const request = td ? cellRequests(td).find(r => r.can_add_photos) : null;
        if (!request) return;
        const btn = document.getElementById('dSendMorePhotosBtn');
        btn.disabled = true;
        const photos = await photoTrays.more.blobs();
        if (td !== currentTd) return;
        sendWithPhotos('{{ url("/attendance-requests") }}/' + request.id + '/photos', {}, photos)
            .then(data => {
                btn.disabled = false;
                if (data.success) {
                    modalHasChanges = true;
                    photoTrays.more.clear();
                    if (data.day_requests) applyDayRequests(td, data.day_requests);
                }
                requestMessage(data.message || 'Error.', !!data.success);
            })
            .catch(() => { btn.disabled = false; requestMessage('Network error.', false); });
    }

    // Correct a pending time request of one's own with the time and the reason typed in the
    // form of this modal: the same form as for a new entry, nothing else to learn.
    function changeRequest(id, field) {
        const td     = currentTd;
        const input  = document.getElementById('dInput_' + field);
        const reason = (document.getElementById('dSaveAllReason').value || '').trim();
        if (input && !TimeBox.ready([input])) {
            requestMessage(TimeBox.UNCLEAR, false);
            return;
        }
        if (!input || !TimeBox.get(input) || reason.length < 3) {
            requestMessage('Type the new time and a reason in the form below, then press Change again.', false);
            if (input) input.focus();
            return;
        }
        requestPost('{{ url("/attendance-requests") }}/' + id + '/change', { new_value: TimeBox.get(input), reason: reason })
            .then(data => {
                if (data.success) {
                    modalHasChanges = true;
                    document.getElementById('dSaveAllReason').value = '';
                    if (data.day_requests) applyDayRequests(td, data.day_requests);
                    requestMessage(data.message || 'Request changed.', true);
                } else {
                    requestMessage(data.message || 'Error.', false);
                }
            })
            .catch(() => requestMessage('Network error.', false));
    }
    // ===== /requests: page part =====

    function openDetail(td) {
        currentTd = td;
        modalHasChanges = false; // fresh session — reload only if edits happen this time around
        const status = td.dataset.status;
        const empName = td.dataset.employee;
        const date = td.dataset.date;

        // Lock banner + edit disable: if the date is locked, show a red banner and disable every
        // input/button in the detail body so the user cannot even attempt edits.
        applyLockStateToDetailModal(td.dataset.locked === '1', td);
        withdrawConfirmId = null;
        requestMessage('', true);
        resetPhotoTrays();
        document.getElementById('dSendMorePhotosBtn').disabled = false;
        renderRequests(td);

        // Clear any lingering day-off status messages + reason from a previous modal open
        const presentMsg = document.getElementById('dayOffMsgPresent');
        if (presentMsg) presentMsg.style.display = 'none';
        const dayOffReason = document.getElementById('dDayOffReason');
        if (dayOffReason) dayOffReason.value = '';

        // Reset the inline shift editor and preselect the current shift for this cell
        const editorRow = document.getElementById('dShiftEditorRow');
        if (editorRow) editorRow.style.display = 'none';
        const shiftSelect = document.getElementById('dShiftSelect');
        if (shiftSelect && td.dataset.shiftId) {
            shiftSelect.value = td.dataset.shiftId;
        }
        const shiftMsg = document.getElementById('dShiftEditorMsg');
        if (shiftMsg) shiftMsg.style.display = 'none';

        // Reset the "Fill from Shift" inline form
        if (typeof hideFillFromShiftForm === 'function') hideFillFromShiftForm();

        document.getElementById('detailTitle').textContent = empName + ' — ' + date;

        // Always show detailBody — the time editors, shift editor, day-off actions all live there
        // so the modal works uniformly for present / absent / day-off cells.
        document.getElementById('detailBody').style.display = '';
        const nodata = document.getElementById('detailNoData');
        if (nodata) nodata.style.display = 'none';

        // Toggle computed-values and edit-history rows: only meaningful when an attendance_day exists.
        const hasAttendance = !!td.dataset.attId;
        toggleComputedRowsVisibility(hasAttendance);

        document.getElementById('dEmployee').textContent = empName;
        document.getElementById('dDate').textContent = date;

        const statusEl = document.getElementById('dStatus');
        statusEl.textContent = status === 'sil' && td.dataset.silDays === '0.5'
            ? 'SIL ½ (half-day Service Incentive Leave)'
            : (statusLabels[status] || status);
        statusEl.style.color = statusColors[status] || '#000';

        // Shift is now a dropdown — select the current shift (if known) and refresh the
        // Schedule / Lunch Break preview rows from the freshly-picked option's data-* attributes.
        const dShiftEl = document.getElementById('dShift');
        if (dShiftEl) dShiftEl.textContent = td.dataset.shiftName || td.dataset.shift || 'N/A';
        setShiftScheduleRows(td);

        // Populate display value + prefill input for each time field.
        // Editors are collapsed by default; user clicks to reveal.
        const rowConfig = {
            time_in:   { display: td.dataset.timeInDisplay,   raw: td.dataset.timeIn },
            lunch_out: { display: td.dataset.lunchOutDisplay, raw: td.dataset.lunchOut },
            lunch_in:  { display: td.dataset.lunchInDisplay,  raw: td.dataset.lunchIn },
            time_out:  { display: td.dataset.timeOutDisplay,  raw: td.dataset.timeOut },
        };
        const editedFieldsStr = td.dataset.editedFields || '';
        const editedFields = editedFieldsStr ? editedFieldsStr.split(',') : [];

        Object.entries(rowConfig).forEach(([field, cfg]) => {
            // Populate the always-visible time input with the current value.
            setTimeInputValue('dInput_' + field, cfg.raw);
            // Re-enable the input in case it was disabled by a previous "mark for clear".
            const input = document.getElementById('dInput_' + field);
            if (input) input.disabled = false;
            // Reset the clear-flag indicator per field.
            const flag = document.getElementById('dClearFlag_' + field);
            if (flag) flag.style.display = 'none';
            // Visually mark inputs that already carry an override.
            if (input) input.classList.toggle('time-input-edited', editedFields.includes(field));
        });
        // Reset the shared Save-All state for a fresh modal session.
        fieldsToClear.clear();
        const saveAllReason = document.getElementById('dSaveAllReason');
        if (saveAllReason) saveAllReason.value = '';
        const saveAllMsg = document.getElementById('dSaveAllMsg');
        if (saveAllMsg) saveAllMsg.style.display = 'none';
        const shiftNote = document.getElementById('dShiftChangedNote');
        if (shiftNote) shiftNote.style.display = 'none';

        // Fetch raw punches once and populate all 4 punch pickers
        loadPunchesIntoPickers(td.dataset.employeeId, td.dataset.date);

        // Refresh the SIL section (balance, apply/remove state, eligibility banner)
        refreshSilSectionFromCell();

        document.getElementById('dWork').textContent = fmtMin(td.dataset.work);
        document.getElementById('dLate').textContent = fmtMin(td.dataset.late);
        document.getElementById('dEarly').textContent = fmtMin(td.dataset.early);
        // OT: show effective (approved ?? computed), prefill approved-hours input for editing.
        const effectiveOt = parseInt(td.dataset.effectiveOt || td.dataset.ot || '0', 10);
        document.getElementById('dOT').textContent = fmtMin(effectiveOt);
        const approvedOtMin = td.dataset.approvedOt || '';
        const otInput = document.getElementById('dApprovedOtHours');
        if (otInput) {
            otInput.disabled = false;
            otInput.value = approvedOtMin !== '' ? (parseInt(approvedOtMin, 10) / 60).toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1') : '';
        }
        const otReason = document.getElementById('dOtReason');
        if (otReason) otReason.value = '';
        const otMsg = document.getElementById('dOtMsg');
        if (otMsg) otMsg.style.display = 'none';
        const otHint = document.getElementById('dApprovedOtHint');
        if (otHint) {
            if (approvedOtMin !== '') {
                otHint.textContent = '(approved override active — auto was ' + fmtMin(parseInt(td.dataset.ot || '0', 10)) + ')';
                otHint.className = 'ms-2 text-info';
                otHint.style.display = '';
            } else {
                otHint.style.display = 'none';
            }
        }

        const notes = td.dataset.notes || '';
        const notesRow = document.getElementById('dNotesRow');
        if (notes) {
            notesRow.style.display = '';
            document.getElementById('dNotes').textContent = notes;
        } else {
            notesRow.style.display = 'none';
        }

        // Override history
        const hasOverrides = td.dataset.hasOverrides === '1';
        const overrideHistoryDiv = document.getElementById('dOverrideHistory');
        const overrideListDiv = document.getElementById('dOverrideList');

        const emptyDiv = document.getElementById('dOverrideEmpty');
        if (hasOverrides) {
            if (emptyDiv) emptyDiv.style.display = 'none';
            try {
                const overrideDetails = JSON.parse(td.dataset.overrideDetails || '[]');
                let html = '';
                const dayOffActionLabels = {
                    'add_day_off':     '🗓️ Marked as Rest Day',
                    'cancel_day_off':  '✅ Cancelled Rest Day',
                    'remove_override': '↩️ Removed Rest-Day Override',
                };
                overrideDetails.forEach(function(ov) {
                    const isDayOff = ov.kind === 'day_off';
                    let label, body;
                    if (isDayOff) {
                        // Extract action from field e.g. "day_off:add_day_off"
                        const action = (ov.field || '').replace(/^day_off:/, '');
                        label = dayOffActionLabels[action] || action;
                        const oldT = ov.old_value === '(none)' ? '<em>none</em>' : ov.old_value;
                        const newT = ov.new_value === '(none)' ? '<em>none</em>' : ov.new_value;
                        body = '<span class="text-danger text-decoration-line-through">' + oldT + '</span>'
                             + ' &rarr; <span class="text-success fw-semibold">' + newT + '</span>';
                    } else {
                        label = fieldLabels[ov.field] || ov.field;
                        const oldVal = escHtml(TimeBox.label(ov.old_value, true) || '(empty)');
                        const newVal = escHtml(TimeBox.label(ov.new_value, true) || '(empty)');
                        body = '<span class="text-danger text-decoration-line-through">' + oldVal + '</span>'
                             + ' &rarr; <span class="text-success fw-semibold">' + newVal + '</span>';
                    }
                    html += '<div class="ov-entry">'
                        + '<strong>' + label + '</strong>: '
                        + body
                        + '<br><small class="text-muted">'
                        + (ov.requested_by
                            ? 'asked by ' + escHtml(ov.requested_by) + ', approved by ' + escHtml(ov.approved_by || ov.updater)
                            : 'by ' + escHtml(ov.updater))
                        + ' on ' + escHtml(ov.date) + '</small>'
                        + (ov.reason ? '<br><small class="fst-italic text-muted">"' + escHtml(ov.reason) + '"</small>' : '')
                        + photoStrip(ov.photos)
                        + '</div>';
                });
                overrideListDiv.innerHTML = html;
                overrideHistoryDiv.style.display = '';
                if (emptyDiv) emptyDiv.style.display = 'none';
            } catch (e) {
                overrideHistoryDiv.style.display = 'none';
                if (emptyDiv) emptyDiv.style.display = '';
            }
        } else {
            overrideHistoryDiv.style.display = 'none';
            if (emptyDiv) emptyDiv.style.display = '';
        }

        detailModal.show();
    }

    function setTimeDisplay(elId, displayVal, rawVal, isEdited) {
        const el = document.getElementById(elId);
        if (!el) return;
        el.textContent = displayVal || '-';
        el.dataset.rawValue = rawVal || '';
        if (isEdited) {
            el.classList.add('time-edited');
            el.innerHTML = (displayVal || '-') + ' <i class="bi bi-pencil-fill" style="font-size:.6rem;color:#6f42c1"></i>';
        } else {
            el.classList.remove('time-edited');
        }
    }

    // Puts a stored time (24-hour, with its seconds) in a time box, which shows it as 7:00 PM.
    function setTimeInputValue(inputId, stored) {
        TimeBox.set(inputId, stored || '');
    }

    /* raw-punch-render */
    // How one raw punch reads. A punch of the next date (the time out of a shift that ran past
    // midnight) is marked, so it never reads as a punch of this date.
    function rawPunchText(p) {
        return p.next_day ? `${p.time_display} (next day)` : p.time_display;
    }
    // The options of one punch picker. A next-day punch can only be picked as the time out, and
    // only when the day already has a time in: the save stores the time of day and the compute
    // moves it to the next date only when it is before the time in. A time in or a lunch saved
    // from it, or a time out on a day without a time in, would land on this date.
    function punchPickerOptions(punches, field, hasTimeIn) {
        let html = '<option value="">Punches…</option>';
        punches.forEach(pu => {
            if (!pu.next_day) {
                html += `<option value="${pu.time}">${rawPunchText(pu)}</option>`;
                return;
            }
            const disabled = field === 'time_out' && hasTimeIn ? '' : ' disabled';
            html += `<option value="${pu.time}"${disabled}>${rawPunchText(pu)}</option>`;
        });
        return html;
    }
    /* /raw-punch-render */

    // Fetch raw punches for this employee/date once, populate all 4 punch-picker dropdowns.
    function loadPunchesIntoPickers(employeeId, date) {
        const pickers = document.querySelectorAll('.punch-picker');
        // Reset dropdowns while loading
        pickers.forEach(p => {
            p.innerHTML = '<option value="">Loading…</option>';
            p.disabled = true;
        });
        fetch(`{{ route('attendance.punches') }}?employee_id=${encodeURIComponent(employeeId)}&date=${encodeURIComponent(date)}`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
            const punches = data.punches || [];
            const hasTimeIn = !!(currentTd && currentTd.dataset.timeIn);
            pickers.forEach(p => {
                p.innerHTML = punchPickerOptions(punches, p.dataset.target.replace('dInput_', ''), hasTimeIn);
                p.disabled = false;
            });
        })
        .catch(() => {
            pickers.forEach(p => {
                p.innerHTML = '<option value="">(failed to load)</option>';
                p.disabled = false;
            });
        });
    }

    // "Fill Whole Day from Shift" — show the reason input inline (so user can enter it and hit Apply).
    function showFillFromShiftForm() {
        document.getElementById('dFillFromShiftForm').style.display = '';
        document.getElementById('dFillFromShiftBtn').style.display = 'none';
        document.getElementById('dFillMsg').style.display = 'none';
        document.getElementById('dFillReason').focus();
    }
    function hideFillFromShiftForm() {
        document.getElementById('dFillFromShiftForm').style.display = 'none';
        document.getElementById('dFillFromShiftBtn').style.display = '';
        document.getElementById('dFillReason').value = '';
        document.getElementById('dFillMsg').style.display = 'none';
    }
    function submitFillFromShift() {
        if (!currentTd) return;
        const empId  = currentTd.dataset.employeeId;
        const date   = currentTd.dataset.date;
        const reason = (document.getElementById('dFillReason').value || '').trim();
        const msg    = document.getElementById('dFillMsg');
        msg.style.display = 'none';

        if (reason.length < 3) {
            flashMessage(msg, 'Reason is required (min 3 chars).', false);
            document.getElementById('dFillReason').focus();
            return;
        }

        fetch('{{ url("/attendance-calendar/fill-from-shift") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ employee_id: empId, date: date, reason: reason }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.pending) {
                hideFillFromShiftForm();
                flashMessage(msg, data.message || 'Sent for approval.', true);
                modalHasChanges = true;
                showRequestSaved(data);
            } else if (data.success) {
                // Apply all 4 field values + metrics in one pass so the modal reflects the whole day.
                ['time_in','lunch_out','lunch_in','time_out'].forEach(f => {
                    const v = data.values?.[f];
                    if (v) applyTimeFieldUpdate(f, v.display, v.raw, data.metrics);
                });
                hideFillFromShiftForm();
                // Show fleeting success on the whole-day button area for feedback
                const btn = document.getElementById('dFillFromShiftBtn');
                if (btn) {
                    const oldHtml = btn.innerHTML;
                    btn.innerHTML = '<i class="bi bi-check-lg"></i> Applied — will refresh on close';
                    btn.classList.add('btn-success'); btn.classList.remove('btn-outline-primary');
                    setTimeout(() => {
                        btn.innerHTML = oldHtml;
                        btn.classList.remove('btn-success'); btn.classList.add('btn-outline-primary');
                    }, 2000);
                }
            } else {
                flashMessage(msg, data.message || 'Error.', false);
            }
        })
        .catch(() => flashMessage(msg, 'Network error.', false));
    }

    // After a successful save/delete: reflect the new value in the display + collapse the editor,
    // update the source cell dataset (so the modal shows the fresh value on re-open in the same session),
    // and mark modalHasChanges so we reload once when the modal is dismissed.
    function applyTimeFieldUpdate(field, displayVal, rawVal, metrics) {
        const text = document.getElementById('dText_' + field);
        if (text) {
            text.textContent = displayVal || '-';
            text.classList.add('time-display-edited');
        }
        setTimeInputValue('dInput_' + field, rawVal || '');
        if (currentTd) {
            // Convert snake_case field to camelCase for dataset (data-time-in -> timeIn)
            const camel = field.replace(/_([a-z])/g, (_, c) => c.toUpperCase());
            currentTd.dataset[camel] = rawVal || '';
            currentTd.dataset[camel + 'Display'] = displayVal || '-';
        }
        // Refresh computed metrics (Work / Late / UT / OT) in the modal so the user sees the impact
        // of their edit without waiting for a reload.
        if (metrics) {
            toggleComputedRowsVisibility(true);
            document.getElementById('dWork').textContent  = fmtMin(metrics.work_minutes);
            document.getElementById('dLate').textContent  = fmtMin(metrics.late_minutes);
            document.getElementById('dEarly').textContent = fmtMin(metrics.early_minutes);
            document.getElementById('dOT').textContent    = fmtMin(metrics.overtime_minutes);
            if (currentTd) {
                currentTd.dataset.work = metrics.work_minutes;
                currentTd.dataset.late = metrics.late_minutes;
                currentTd.dataset.early = metrics.early_minutes;
                currentTd.dataset.ot = metrics.overtime_minutes;
            }
        }
        cancelTimeEditor(field);
        modalHasChanges = true;
    }

    // Show a short-lived success/error message and hide it after 2 seconds on success.
    function flashMessage(el, text, isSuccess) {
        if (!el) return;
        el.textContent = text;
        el.className = 'small mt-1 ' + (isSuccess ? 'text-success' : 'text-danger');
        el.style.display = '';
        if (isSuccess) setTimeout(() => { el.style.display = 'none'; }, 2000);
    }

    // ================= DATE LOCK helpers =================
    // Show/hide the lock banner and disable/enable every edit control in the detail modal.
    function applyLockStateToDetailModal(isLocked, td) {
        const banner = document.getElementById('dLockBanner');
        const details = document.getElementById('dLockDetails');
        if (isLocked) {
            if (banner) banner.style.display = '';
            if (details && td) {
                // Pull lock info from the date column header (data-* attributes emitted server-side).
                const hdr = document.querySelector('th.date-col-header[data-date="' + td.dataset.date + '"]');
                if (hdr) {
                    details.textContent = 'By ' + (hdr.dataset.lockBy || 'CEO')
                        + ' on ' + (hdr.dataset.lockAt || '')
                        + ' — "' + (hdr.dataset.lockReason || '') + '"';
                } else {
                    details.textContent = 'Locked.';
                }
            }
        } else {
            if (banner) banner.style.display = 'none';
        }
        // Disable every input/select/button inside #detailBody. Explicit exceptions: the "View Raw
        // Punches" button and the unlock button in the lock banner stay clickable.
        const body = document.getElementById('detailBody');
        if (!body) return;
        body.querySelectorAll('input, select, button, textarea').forEach(el => {
            if (el.closest('#dLockBanner')) return; // keep the unlock button clickable
            if (el.closest('#dPendingPanel')) return; // a request can still be withdrawn on a locked date
            if (el.getAttribute('onclick') === 'openPunchesModal()') return; // read-only viewer stays open
            el.disabled = isLocked;
        });
    }

    // Unlock this date from inside the detail modal (CEO only).
    function unlockThisDate() {
        if (!currentTd) return;
        if (!confirm('Unlock this date so edits are allowed again?')) return;
        fetch('{{ url("/attendance-calendar/unlock-date") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ date: currentTd.dataset.date }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) { alert(data.message); location.reload(); }
            else { alert(data.message || 'Error'); }
        })
        .catch(() => alert('Network error.'));
    }
    // ================= /DATE LOCK =================

    // ================= SIL (Service Incentive Leave) — modal handlers =================
    // Reads the SIL data-* attributes on the current cell and orchestrates apply / remove /
    // eligibility toggle / balance-adjust against the calendar endpoints.
    function refreshSilSectionFromCell() {
        if (!currentTd) return;
        const eligible = currentTd.dataset.silEligible === '1';
        const applied  = currentTd.dataset.silApplied === '1';
        const remaining = parseFloat(currentTd.dataset.silRemaining || '0');
        const total    = parseFloat(currentTd.dataset.silTotal || '0');
        const balLabel = document.getElementById('dSilBalanceLabel');
        if (balLabel) balLabel.textContent =
            'SIL: ' + remaining.toFixed(2).replace(/\.00$/, '') + ' / ' + total.toFixed(2).replace(/\.00$/, '') + ' remaining';
        const elNote = document.getElementById('dSilEligibleNote');
        if (elNote) elNote.style.display = eligible ? 'none' : '';
        // Link to the Employee edit page (SIL section anchor)
        const manageLink = document.getElementById('dSilManageLink');
        if (manageLink && currentTd) {
            manageLink.href = '{{ url("/employees") }}/' + currentTd.dataset.employeeId + '/edit#sil-section';
        }
        // Whole or half day (spec 015). A new date starts at "Whole day"; an applied SIL shows its own length.
        const daysSel = document.getElementById('dSilDays');
        if (daysSel) {
            daysSel.value = applied && currentTd.dataset.silDays === '0.5' ? '0.5' : '1';
            daysSel.style.display = applied ? 'none' : '';
        }
        updateSilApplyButton();
        const removeBtn = document.getElementById('dRemoveSilBtn');
        if (removeBtn) removeBtn.style.display = applied ? '' : 'none';
        const appliedNote = document.getElementById('dSilAppliedNote');
        if (appliedNote) appliedNote.style.display = applied ? '' : 'none';
        const appliedTitle = document.getElementById('dSilAppliedTitle');
        if (appliedTitle) appliedTitle.textContent = currentTd.dataset.silDays === '0.5' ? 'Half-day SIL (½) is applied' : 'SIL is applied';
        if (applied) {
            const d = document.getElementById('dSilAppliedDetails');
            if (d) d.textContent = 'By ' + (currentTd.dataset.silBy || 'Unknown')
                + ' on ' + (currentTd.dataset.silAt || '')
                + ' — "' + (currentTd.dataset.silReason || '') + '"';
        }
        const reason = document.getElementById('dSilReason');
        if (reason) reason.value = '';
        const msg = document.getElementById('dSilMsg');
        if (msg) msg.style.display = 'none';
        const editor = document.getElementById('dSilBalanceEditor');
        if (editor) editor.style.display = 'none';
    }
    // Apply is open only when the remaining balance covers the days chosen.
    function updateSilApplyButton() {
        const applyBtn = document.getElementById('dApplySilBtn');
        if (!applyBtn || !currentTd) return;
        const eligible = currentTd.dataset.silEligible === '1';
        const applied  = currentTd.dataset.silApplied === '1';
        const remaining = parseFloat(currentTd.dataset.silRemaining || '0');
        const days = parseFloat(document.getElementById('dSilDays')?.value || '1');
        applyBtn.disabled = !eligible || applied || remaining < days;
        applyBtn.style.display = applied ? 'none' : '';
    }
    document.getElementById('dSilDays')?.addEventListener('change', updateSilApplyButton);
    function silShowMessage(text, isSuccess) {
        const el = document.getElementById('dSilMsg');
        if (!el) return;
        el.textContent = text;
        el.className = 'small mt-2 text-center ' + (isSuccess ? 'text-success' : 'text-danger');
        el.style.display = '';
        if (isSuccess) setTimeout(() => { el.style.display = 'none'; }, 2000);
    }
    function applySilForDate() {
        if (!currentTd) return;
        const reason = (document.getElementById('dSilReason').value || '').trim();
        if (reason.length < 3) { silShowMessage('Reason is required (min 3 chars).', false); return; }
        const days = document.getElementById('dSilDays')?.value === '0.5' ? 0.5 : 1;
        fetch('{{ url("/attendance-calendar/apply-sil") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ employee_id: currentTd.dataset.employeeId, date: currentTd.dataset.date, reason: reason, days: days }),
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) { silShowMessage(data.message || 'Error', false); return; }
            if (data.pending) { silShowMessage(data.message || 'Sent for approval.', true); modalHasChanges = true; showRequestSaved(data); return; }
            currentTd.dataset.silApplied = '1';
            currentTd.dataset.silDays    = days === 0.5 ? '0.5' : '1';
            currentTd.dataset.silReason  = reason;
            currentTd.dataset.silRemaining = String(data.remaining);
            refreshSilSectionFromCell();
            silShowMessage((days === 0.5 ? 'Half-day SIL applied. ' : 'SIL applied. ') + data.remaining + ' remaining.', true);
            modalHasChanges = true;
        })
        .catch(() => silShowMessage('Network error.', false));
    }
    function removeSilForDate() {
        if (!currentTd || !confirm('Remove SIL for this date?')) return;
        const silReason = (document.getElementById('dSilReason')?.value || '').trim() || null;
        fetch('{{ url("/attendance-calendar/remove-sil") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ employee_id: currentTd.dataset.employeeId, date: currentTd.dataset.date, reason: silReason }),
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success && data.needs_reason) {
                // The removal has to wait for approval and the CEO needs to read why.
                silShowMessage('Type the reason in the SIL reason box above, then press Remove SIL again.', false);
                document.getElementById('dSilReason')?.focus();
                return;
            }
            if (!data.success) { silShowMessage(data.message || 'Error', false); return; }
            if (data.pending) { silShowMessage(data.message || 'Sent for approval.', true); modalHasChanges = true; showRequestSaved(data); return; }
            currentTd.dataset.silApplied = '0';
            delete currentTd.dataset.silDays;
            currentTd.dataset.silRemaining = String(data.remaining);
            refreshSilSectionFromCell();
            silShowMessage('SIL removed.', true);
            modalHasChanges = true;
        })
        .catch(() => silShowMessage('Network error.', false));
    }
    function toggleSilEligibility(eligible) {
        if (!currentTd) return;
        fetch('{{ url("/attendance-calendar/toggle-sil-eligibility") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ employee_id: currentTd.dataset.employeeId, eligible: eligible }),
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) { silShowMessage(data.message || 'Error', false); return; }
            currentTd.dataset.silEligible = data.eligible ? '1' : '0';
            refreshSilSectionFromCell();
            silShowMessage(data.message, true);
        })
        .catch(() => silShowMessage('Network error.', false));
    }
    function showSilBalanceEditor() {
        if (!currentTd) return;
        document.getElementById('dSilBalanceYear').textContent = currentTd.dataset.silYear || '';
        document.getElementById('dSilBalanceTotal').value = currentTd.dataset.silTotal || '5.00';
        document.getElementById('dSilBalanceEditor').style.display = '';
    }
    function saveSilBalance() {
        if (!currentTd) return;
        const empId = currentTd.dataset.employeeId;
        const year  = parseInt(currentTd.dataset.silYear || '0', 10);
        const total = parseFloat(document.getElementById('dSilBalanceTotal').value || '0');
        fetch('{{ url("/attendance-calendar/adjust-sil-balance") }}', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
            body: JSON.stringify({ employee_id: empId, year: year, total_days: total }),
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) { silShowMessage(data.message || 'Error', false); return; }
            currentTd.dataset.silTotal = String(data.total);
            currentTd.dataset.silRemaining = String(data.remaining);
            refreshSilSectionFromCell();
            silShowMessage(data.message, true);
        })
        .catch(() => silShowMessage('Network error.', false));
    }
    // ================= /SIL =================

    // Hide/show computed metric rows (Work / Late / UT / OT / Notes) and edit history.
    // These are only meaningful when an AttendanceDay exists for the cell.
    function toggleComputedRowsVisibility(hasAttendance) {
        document.querySelectorAll('.computed-row').forEach(el => {
            el.style.display = hasAttendance ? '' : 'none';
        });
        const hist = document.getElementById('dOverrideHistory');
        if (hist) hist.style.display = 'none'; // openDetail will show it again if there are overrides
    }

    // Ensure an AttendanceDay exists for the current cell before saving a time override.
    // Returns a Promise resolving to the attendance_day_id (existing or newly created), or null on failure.
    function ensureAttendanceDay() {
        if (!currentTd) return Promise.resolve(null);
        if (currentTd.dataset.attId) return Promise.resolve(currentTd.dataset.attId);
        const empId = currentTd.dataset.employeeId;
        const date  = currentTd.dataset.date;
        return fetch('{{ url("/attendance-calendar/create-day") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ employee_id: empId, work_date: date }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.attendance_day_id) {
                currentTd.dataset.attId = data.attendance_day_id;
                return data.attendance_day_id;
            }
            return null;
        })
        .catch(() => null);
    }

    // ================ Save-All flow ================
    // Fields marked for clearing (rendered visually — actually cleared only on Save All).
    const fieldsToClear = new Set();

    function markFieldForClear(field) {
        fieldsToClear.add(field);
        const input = document.getElementById('dInput_' + field);
        const flag  = document.getElementById('dClearFlag_' + field);
        if (input) { TimeBox.set(input, ''); input.disabled = true; }
        if (flag)  flag.style.display = '';
        markAllDirty();
    }
    function unmarkFieldForClear(field) {
        fieldsToClear.delete(field);
        const input = document.getElementById('dInput_' + field);
        const flag  = document.getElementById('dClearFlag_' + field);
        if (input) input.disabled = false;
        if (flag)  flag.style.display = 'none';
        // Restore original value from cell dataset
        if (currentTd) {
            const map = { time_in: 'timeIn', lunch_out: 'lunchOut', lunch_in: 'lunchIn', time_out: 'timeOut' };
            setTimeInputValue('dInput_' + field, currentTd.dataset[map[field]] || '');
        }
    }
    function markAllDirty() { /* placeholder — visual indicator could go here */ }

    // Compat: legacy no-ops so any lingering handlers don't blow up.
    function showTimeEditor(field) { /* editor is always visible now */ }
    function cancelTimeEditor(field) { /* nothing to collapse */ }

    // Collect every pending edit and send in one request. Server diffs against current DB values
    // and only writes overrides for real changes.
    function saveAllChanges() {
        if (!currentTd) return;
        const reason = (document.getElementById('dSaveAllReason').value || '').trim();
        const msg    = document.getElementById('dSaveAllMsg');
        const btn    = document.getElementById('dSaveAllBtn');

        msg.style.display = 'none';
        if (reason.length < 3) {
            flashMessage(msg, 'Reason is required (min 3 chars).', false);
            document.getElementById('dSaveAllReason').focus();
            return;
        }

        if (!TimeBox.ready(['dInput_time_in', 'dInput_lunch_out', 'dInput_lunch_in', 'dInput_time_out'])) {
            flashMessage(msg, TimeBox.UNCLEAR, false);
            return;
        }

        const payload = {
            employee_id: currentTd.dataset.employeeId,
            date:        currentTd.dataset.date,
            reason:      reason,
            time_in:     TimeBox.get('dInput_time_in')   || null,
            lunch_out:   TimeBox.get('dInput_lunch_out') || null,
            lunch_in:    TimeBox.get('dInput_lunch_in')  || null,
            time_out:    TimeBox.get('dInput_time_out')  || null,
            clear_fields: Array.from(fieldsToClear),
            // OT is saved separately via its own button/section — never bundled in Save All
        };
        // Include shift_id if the dropdown differs from the cell's original shift
        const sel = document.getElementById('dShiftSelect');
        if (sel && currentTd.dataset.shiftId && sel.value !== currentTd.dataset.shiftId) {
            payload.shift_id = parseInt(sel.value, 10);
        }

        btn.disabled = true;
        fetch('{{ url("/attendance-calendar/save-all") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify(payload),
        })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            if (!data.success) { flashMessage(msg, data.message || 'Error.', false); return; }
            if (data.pending) {
                // Stored as requests for the CEO: nothing official changed, so the values
                // on screen stay. The page reloads on close and marks the day pending.
                document.getElementById('dSaveAllReason').value = '';
                flashMessage(msg, data.message || 'Sent for approval.', true);
                modalHasChanges = true;
                showRequestSaved(data);
                return;
            }
            // Apply fresh values from server + reset clear-marks
            fieldsToClear.clear();
            ['time_in','lunch_out','lunch_in','time_out'].forEach(f => {
                const flag = document.getElementById('dClearFlag_' + f);
                if (flag) flag.style.display = 'none';
                const input = document.getElementById('dInput_' + f);
                if (input) input.disabled = false;
            });
            if (data.values) {
                ['time_in','lunch_out','lunch_in','time_out'].forEach(f => {
                    const v = data.values[f];
                    if (v) {
                        setTimeInputValue('dInput_' + f, v.raw);
                        if (currentTd) {
                            const camel = f.replace(/_([a-z])/g, (_, c) => c.toUpperCase());
                            currentTd.dataset[camel] = v.raw;
                            currentTd.dataset[camel + 'Display'] = v.display;
                        }
                    }
                });
            }
            if (data.metrics) {
                toggleComputedRowsVisibility(true);
                document.getElementById('dWork').textContent  = fmtMin(data.metrics.work_minutes);
                document.getElementById('dLate').textContent  = fmtMin(data.metrics.late_minutes);
                document.getElementById('dEarly').textContent = fmtMin(data.metrics.early_minutes);
                document.getElementById('dOT').textContent    = fmtMin(data.metrics.overtime_minutes);
                // Sync approved-OT dataset + input from server response
                if (currentTd) {
                    if (data.metrics.approved_ot_hours !== null && data.metrics.approved_ot_hours !== undefined) {
                        currentTd.dataset.approvedOt = String(Math.round(data.metrics.approved_ot_hours * 60));
                        const otInput = document.getElementById('dApprovedOtHours');
                        if (otInput) { otInput.value = data.metrics.approved_ot_hours; otInput.disabled = false; }
                    } else {
                        currentTd.dataset.approvedOt = '';
                        const otInput = document.getElementById('dApprovedOtHours');
                        if (otInput) { otInput.value = ''; otInput.disabled = false; }
                    }
                    currentTd.dataset.effectiveOt = String(data.metrics.overtime_minutes);
                    clearApprovedOt = false;
                    const otHint = document.getElementById('dApprovedOtHint');
                    if (otHint) otHint.style.display = 'none';
                }
            }
            // If shift was accepted, update the cell dataset + hide the "changed" note.
            if (data.shift_changed && sel && currentTd) {
                currentTd.dataset.shiftId = sel.value;
                const note = document.getElementById('dShiftChangedNote');
                if (note) note.style.display = 'none';
            }
            document.getElementById('dSaveAllReason').value = '';
            flashMessage(msg, data.message || 'Saved.', true);
            modalHasChanges = true;
        })
        .catch(() => {
            btn.disabled = false;
            flashMessage(msg, 'Network error.', false);
        });
    }
    // ================ /Save-All flow ================

    // Wire up the punch pickers and inline save buttons (once, on DOM ready).
    document.addEventListener('DOMContentLoaded', function () {
        // Selecting a raw punch fills the matching time input.
        document.querySelectorAll('.punch-picker').forEach(picker => {
            picker.addEventListener('change', function () {
                if (!this.value) return;
                const target = document.getElementById(this.dataset.target);
                if (target) TimeBox.set(target, this.value);
            });
        });

        // Delete button: clears the time field (sends empty new_value). Requires a reason
        // (same validation as save). Confirms once via a native dialog before firing.
        document.querySelectorAll('.time-delete-btn').forEach(btn => {
            btn.addEventListener('click', function () {
                if (!currentTd) return;
                const field  = this.dataset.field;
                const reason = document.getElementById('dReason_' + field);
                const msg    = document.getElementById('dMsg_'    + field);
                const reasonVal = (reason?.value || '').trim();

                msg.style.display = 'none';

                if (reasonVal.length < 3) {
                    msg.textContent = 'Reason is required (min 3 characters) — even for deletion.';
                    msg.className = 'small mt-1 text-danger';
                    msg.style.display = '';
                    reason?.focus();
                    return;
                }

                if (!confirm('Delete this time value? This will clear it and log the reason as an override.')) return;

                const delBtn = this;
                delBtn.disabled = true;

                // Delete only makes sense on cells that already have an AttendanceDay.
                const attId = currentTd.dataset.attId;
                if (!attId) {
                    delBtn.disabled = false;
                    msg.textContent = 'Nothing to delete — no attendance record yet for this date.';
                    msg.className = 'small mt-1 text-danger';
                    msg.style.display = '';
                    return;
                }

                fetch('{{ url("/attendance-calendar/override-time") }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        attendance_day_id: attId,
                        field: field,
                        new_value: '', // empty = clear
                        reason: reasonVal,
                    }),
                })
                .then(r => r.json())
                .then(data => {
                    delBtn.disabled = false;
                    if (data.success && (data.pending || !data.field)) {
                        flashMessage(msg, data.message || 'Sent for approval.', true);
                        if (data.pending) { modalHasChanges = true; showRequestSaved(data); }
                    } else if (data.success) {
                        applyTimeFieldUpdate(field, data.value_display || '-', '', data.metrics);
                        flashMessage(msg, 'Deleted.', true);
                    } else {
                        flashMessage(msg, data.message || 'Error.', false);
                    }
                })
                .catch(() => {
                    delBtn.disabled = false;
                    flashMessage(msg, 'Network error.', false);
                });
            });
        });

        // Inline save button: validates reason, ensures an AttendanceDay exists (auto-creates for
        // absent/day-off cells), POSTs the value for its field, reloads on success.
        document.querySelectorAll('.time-save-btn').forEach(btn => {
            btn.addEventListener('click', function () {
                if (!currentTd) return;
                const field  = this.dataset.field;
                const input  = document.getElementById('dInput_'  + field);
                const reason = document.getElementById('dReason_' + field);
                const msg    = document.getElementById('dMsg_'    + field);
                const newVal = input ? TimeBox.get(input) : '';
                const reasonVal = (reason?.value || '').trim();

                msg.style.display = 'none';

                if (input && !TimeBox.ready([input])) {
                    flashMessage(msg, TimeBox.UNCLEAR, false);
                    return;
                }
                if (reasonVal.length < 3) {
                    msg.textContent = 'Reason is required (min 3 characters).';
                    msg.className = 'small mt-1 text-danger';
                    msg.style.display = '';
                    reason?.focus();
                    return;
                }

                this.disabled = true;
                const saveBtn = this;

                Promise.resolve(currentTd.dataset.attId || null).then(attId => {
                    fetch('{{ url("/attendance-calendar/override-time") }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            attendance_day_id: attId,
                            employee_id: currentTd.dataset.employeeId,
                            date: currentTd.dataset.date,
                            field: field,
                            new_value: newVal,
                            reason: reasonVal,
                        }),
                    })
                    .then(r => r.json())
                    .then(data => {
                        saveBtn.disabled = false;
                        if (data.success && (data.pending || !data.field)) {
                            // Stored as a request, or nothing to change: the official value stays on screen.
                            flashMessage(msg, data.message || 'Sent for approval.', true);
                            if (data.pending) { modalHasChanges = true; showRequestSaved(data); }
                        } else if (data.success) {
                            if (data.attendance_day_id) currentTd.dataset.attId = data.attendance_day_id;
                            applyTimeFieldUpdate(field, data.value_display, data.value_raw, data.metrics);
                            flashMessage(msg, 'Saved.', true);
                        } else {
                            flashMessage(msg, data.message || 'Error.', false);
                        }
                    })
                    .catch(() => {
                        saveBtn.disabled = false;
                        flashMessage(msg, 'Network error.', false);
                    });
                });
            });
        });
    });

    function startEdit(span) {
        const field = span.dataset.field;
        const attId = currentTd ? currentTd.dataset.attId : null;

        if (!attId) return;

        document.getElementById('editAttDayId').value = attId;
        document.getElementById('editField').value = field;
        document.getElementById('editFieldLabel').textContent = fieldLabels[field] || field;
        TimeBox.set('editTimeValue', span.dataset.rawValue || '');
        document.getElementById('editReason').value = '';
        document.getElementById('editError').style.display = 'none';
        document.getElementById('editSuccess').style.display = 'none';

        detailModal.hide();
        setTimeout(() => editTimeModal.show(), 200);
    }

    function clearTimeValue() {
        TimeBox.set('editTimeValue', '');
        saveOverride();
    }

    function saveOverride() {
        const attDayId = document.getElementById('editAttDayId').value;
        const field = document.getElementById('editField').value;
        if (!TimeBox.ready(['editTimeValue'])) return;
        const newValue = TimeBox.get('editTimeValue') || null;
        const reason = document.getElementById('editReason').value.trim();

        if (!reason || reason.length < 3) {
            document.getElementById('editError').textContent = 'Please enter a reason (at least 3 characters).';
            document.getElementById('editError').style.display = '';
            return;
        }

        document.getElementById('editError').style.display = 'none';

        fetch('{{ url("/attendance/override") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({
                attendance_day_id: attDayId,
                field: field,
                new_value: newValue,
                reason: reason,
            }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                document.getElementById('editSuccess').textContent = 'Saved! Reloading...';
                document.getElementById('editSuccess').style.display = '';
                setTimeout(() => location.reload(), 800);
            } else {
                document.getElementById('editError').textContent = data.message || 'Error saving override.';
                document.getElementById('editError').style.display = '';
            }
        })
        .catch(err => {
            document.getElementById('editError').textContent = 'Network error. Please try again.';
            document.getElementById('editError').style.display = '';
        });
    }

    // Day off toggle — reads the required reason input, POSTs the action, marks the modal changed
    // so the calendar reloads once on close (rest-day changes affect cell color/status).
    function toggleDayOff(action) {
        const empId = currentTd ? currentTd.dataset.employeeId : null;
        const date  = currentTd ? currentTd.dataset.date : null;
        if (!empId || !date) return;

        const msgDiv    = document.getElementById('dayOffMsgPresent');
        const reasonEl  = document.getElementById('dDayOffReason');
        const reasonVal = (reasonEl?.value || '').trim();
        if (msgDiv) msgDiv.style.display = 'none';

        if (reasonVal.length < 3) {
            if (msgDiv) {
                msgDiv.textContent = 'Reason is required (min 3 chars) for any rest-day action.';
                msgDiv.className = 'small mt-2 text-danger text-center';
                msgDiv.style.display = '';
            }
            reasonEl?.focus();
            return;
        }

        fetch('{{ url("/attendance-calendar/toggle-day-off") }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({
                employee_id: empId,
                date: date,
                action: action,
                reason: reasonVal,
            }),
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                if (msgDiv) {
                    msgDiv.textContent = data.message + ' Reloading on close…';
                    msgDiv.className = 'small mt-2 text-success text-center';
                    msgDiv.style.display = '';
                }
                if (reasonEl) reasonEl.value = '';
                if (data.pending) showRequestSaved(data);
                // Rest-day change alters cell status/color — defer the reload to modal close
                // (consistent with time save/delete behavior).
                modalHasChanges = true;
            } else if (msgDiv) {
                msgDiv.textContent = data.message || 'Error.';
                msgDiv.className = 'small mt-2 text-danger text-center';
                msgDiv.style.display = '';
            }
        })
        .catch(() => {
            if (msgDiv) {
                msgDiv.textContent = 'Network error. Please try again.';
                msgDiv.className = 'small mt-2 text-danger text-center';
                msgDiv.style.display = '';
            }
        });
    }

    // When edit modal is closed, re-open detail modal
    document.getElementById('editTimeModal').addEventListener('hidden.bs.modal', function () {
        // Only re-open if not successfully saved (which triggers reload)
    });
</script>
@endpush
