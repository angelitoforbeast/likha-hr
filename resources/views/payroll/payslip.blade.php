@extends('layouts.app')

@section('title', 'Payslip — ' . ($item->employee->display_name ?? 'Employee'))
@section('page-title', 'Payslip')

@section('content')
{{-- The deducted minutes under their own names (spec 017); an old item may keep its present lines. --}}
@php $minutes = \App\Services\PayrollMinutes::of($item); @endphp
<style>
    @media print {
        .no-print { display: none !important; }
        .payslip-card { box-shadow: none !important; border: 1px solid #ddd !important; }
    }
    .payslip-card { max-width: 700px; margin: 0 auto; }
    .payslip-header { background: linear-gradient(135deg, #1a3c5e 0%, #2c5f2d 100%); color: #fff; }
    .payslip-section-title { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 1px; color: #6c757d; border-bottom: 2px solid #e9ecef; padding-bottom: 4px; margin-bottom: 8px; }
    .payslip-row { display: flex; justify-content: space-between; padding: 3px 0; font-size: 0.85rem; }
    .payslip-row.indent { padding-left: 16px; color: #6c757d; font-size: 0.82rem; }
    .payslip-row.sub-deduction { padding-left: 16px; color: #dc3545; font-size: 0.82rem; }
    .payslip-row.total { font-weight: 700; border-top: 2px solid #333; padding-top: 6px; margin-top: 4px; font-size: 0.95rem; }
    .payslip-row.net-pay { font-weight: 700; border-top: 3px double #333; padding-top: 8px; margin-top: 8px; font-size: 1.15rem; color: #1a3c5e; }
    .payslip-divider { border-top: 1px dashed #ccc; margin: 12px 0; }
</style>

<div class="no-print mb-3 d-flex justify-content-between align-items-center">
    <a href="{{ route('payroll.show', $run) }}" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-arrow-left"></i> Back to Payroll Run
    </a>
    <button onclick="window.print()" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-printer"></i> Print Payslip
    </button>
</div>

<div class="card border-0 shadow-sm payslip-card">
    {{-- Header --}}
    <div class="payslip-header p-4">
        <div class="d-flex justify-content-between align-items-start">
            <div>
                <h4 class="mb-1 fw-bold">PAYSLIP</h4>
                <div class="small opacity-75">
                    Cutoff: {{ $run->cutoff_start->format('M d') }} — {{ $run->cutoff_end->format('M d, Y') }}
                </div>
            </div>
            <div class="text-end">
                <span class="badge {{ $run->status === 'final' ? 'bg-success' : 'bg-warning text-dark' }}">
                    {{ strtoupper($run->status) }}
                </span>
            </div>
        </div>
    </div>

    {{-- Employee Info --}}
    <div class="p-4 pb-0">
        <div class="row mb-3">
            <div class="col-6">
                <div class="small text-muted">Employee</div>
                <div class="fw-bold fs-6">{{ $item->employee->display_name ?? '—' }}</div>
            </div>
            <div class="col-3">
                <div class="small text-muted">Department</div>
                <div class="fw-semibold">{{ $item->employee->department->name ?? '—' }}</div>
            </div>
            <div class="col-3 text-end">
                <div class="small text-muted">Daily Rate</div>
                <div class="fw-semibold">&#8369;{{ number_format($item->daily_rate, 2) }}</div>
            </div>
        </div>

        @foreach($minutes->warnings as $warning)
        <div class="alert alert-warning py-2 small mb-2"><i class="bi bi-exclamation-triangle-fill"></i> {{ $warning }}</div>
        @endforeach
        @if($minutes->startsAfterCutoff)
        <div class="alert alert-secondary py-2 small mb-2"><i class="bi bi-info-circle"></i> {{ $minutes::STARTS_AFTER_CUTOFF }}</div>
        @endif

        {{-- Attendance Summary --}}
        @php
            // Derive SIL day count from the stored daily_breakdown so we can display it
            // separately from actual "Days Worked" (which excludes paid leave).
            // A half-day SIL row carries sil_days 0.5 (spec 015); older rows count as a whole day.
            $silDayCount = (float) collect($item->daily_breakdown ?? [])->where('type', 'sil')->sum(fn ($bd) => $bd['sil_days'] ?? 1);
        @endphp
        <div class="row mb-3">
            <div class="col text-center">
                <div class="small text-muted">Required Days</div>
                <div class="fw-bold fs-5">{{ $item->required_mandays }}</div>
            </div>
            <div class="col text-center">
                <div class="small text-muted">Days Worked</div>
                <div class="fw-bold fs-5 text-success">{{ $item->days_worked }}</div>
            </div>
            @if($silDayCount > 0)
            <div class="col text-center">
                <div class="small text-muted">SIL Days</div>
                <div class="fw-bold fs-5 text-info">{{ $silDayCount }}</div>
            </div>
            @endif
            <div class="col text-center">
                <div class="small text-muted">Absent</div>
                <div class="fw-bold fs-5 {{ $item->absent_days > 0 ? 'text-danger' : '' }}">{{ $item->absent_days }}</div>
            </div>
            <div class="col text-center">
                <div class="small text-muted">Late + UT (min)</div>
                <div class="fw-bold fs-5 {{ ($minutes->late + $minutes->undertime) > 0 ? 'text-warning' : '' }}">
                    {{ $minutes->late + $minutes->undertime }}
                </div>
            </div>
            @if($minutes->missing > 0)
            <div class="col text-center">
                <div class="small text-muted">Missing punch (min)</div>
                <div class="fw-bold fs-5 text-warning">{{ $minutes->missing }}</div>
            </div>
            @endif
        </div>

        <div class="payslip-divider"></div>

        {{-- BASIC PAY Section --}}
        <div class="payslip-section-title"><i class="bi bi-wallet2"></i> Basic Pay</div>

        @php
            $storedGross = $item->base_pay + ($item->absence_deduction ?? 0) + ($item->late_deduction ?? 0) + ($item->early_deduction ?? 0);
        @endphp
        <div class="payslip-row">
            <span>Gross Basic ({{ $item->days_worked }} days worked{{ $silDayCount > 0 ? ' + ' . $silDayCount . ' SIL' : '' }})</span>
            <span>&#8369;{{ number_format($storedGross, 2) }}</span>
        </div>

        @if($item->absent_days > 0)
        <div class="payslip-row sub-deduction">
            <span>Less: Absences ({{ $item->absent_days }} day{{ $item->absent_days > 1 ? 's' : '' }})</span>
            <span>(&#8369;{{ number_format($item->absence_deduction, 2) }})</span>
        </div>
        @endif

        @foreach($minutes->lines() as $line)
        <div class="payslip-row sub-deduction">
            <span>{{ $line['label'] }}</span>
            <span>(&#8369;{{ number_format($line['amount'], 2) }})</span>
        </div>
        @endforeach

        <div class="payslip-row total">
            <span>BASIC PAY</span>
            <span>&#8369;{{ number_format($item->base_pay, 2) }}</span>
        </div>

        {{-- ADDITIONS Section (OT pay + earnings + positive adjustment lines — everything ADDED on top of Basic Pay) --}}
        @php
            $earnings = $item->earnings_breakdown ?? [];
            $otPay = (float) ($item->ot_pay ?? 0);
            $otMinutes = (int) ($item->total_overtime_minutes ?? 0);

            // Adjustment lines are shown where they act: a positive line is an addition, a negative one a deduction.
            $adjLines = $item->adjustmentLines();
            $adjAdditions = array_values(array_filter($adjLines, fn ($l) => (float) $l['amount'] > 0));
            $adjDeductions = array_values(array_filter($adjLines, fn ($l) => (float) $l['amount'] < 0));
            $adjAdditionsTotal = array_sum(array_map(fn ($l) => \App\Models\PayrollAdjustment::toCents($l['amount']), $adjAdditions)) / 100;
            $adjDeductionsTotal = -array_sum(array_map(fn ($l) => \App\Models\PayrollAdjustment::toCents($l['amount']), $adjDeductions)) / 100;

            $hasAdditions = $otPay > 0 || count($earnings) > 0 || count($adjAdditions) > 0;

            // Pull per-day OT breakdown from daily_breakdown so we can show each day at its own
            // rate and multiplier (a rate change mid-cutoff; holiday OT, spec 018).
            $otDays = $item->overtimeDays();
            $otMultipliers = array_map([\App\Models\PayrollItem::class, 'multiplierText'], $item->overtimeMultipliers());
            $otLastMultiplier = array_pop($otMultipliers);
            $otMultiplierText = $otMultipliers ? implode(', ', $otMultipliers) . ' and ' . $otLastMultiplier . ' by day' : $otLastMultiplier;
        @endphp
        @if($hasAdditions)
        <div class="payslip-divider"></div>
        <div class="payslip-section-title"><i class="bi bi-plus-circle"></i> Additions</div>

        @if($otPay > 0)
        <div class="payslip-row">
            <span>
                Overtime Pay
                <span class="text-muted small">({{ number_format($otMinutes / 60, 2) }}h approved{{ $otMultipliers ? ',' : '' }} &times; {{ $otMultiplierText }})</span>
            </span>
            <span class="text-success">+&#8369;{{ number_format($otPay, 2) }}</span>
        </div>
        @if(count($otDays) > 0)
            @foreach($otDays as $d)
            <div class="payslip-row" style="padding-left:20px; font-size:0.85em;">
                <span class="text-muted">
                    &#8618; {{ \Carbon\Carbon::parse($d['date'])->format('M d') }}:
                    {{ number_format((int) $d['ot'] / 60, 2) }}h &times;
                    &#8369;{{ number_format((float) ($d['ot_rate'] ?? $d['rate'] ?? 0), 2) }} &times; {{ \App\Models\PayrollItem::multiplierText($d['ot_multiplier']) }}
                </span>
                <span class="text-muted">+&#8369;{{ number_format((float) $d['ot_amount'], 2) }}</span>
            </div>
            @endforeach
        @endif
        @endif

        @foreach($earnings as $earning)
        <div class="payslip-row">
            <span>
                {{ $earning['name'] }}
                @if(($earning['type'] ?? '') === 'per_day' && isset($earning['days']))
                    <span class="text-muted small">({{ $earning['days'] }} days &times; &#8369;{{ number_format($earning['rate'] ?? 0, 2) }})</span>
                @elseif(in_array($earning['type'] ?? '', ['holiday', 'holiday_guaranteed']) && isset($earning['days']))
                    <span class="text-muted small">({{ $earning['days'] }} day{{ $earning['days'] > 1 ? 's' : '' }} &times; &#8369;{{ number_format($earning['rate'] ?? 0, 2) }})</span>
                @endif
            </span>
            <span class="text-success">+&#8369;{{ number_format($earning['amount'], 2) }}</span>
        </div>
        @endforeach

        @foreach($adjAdditions as $line)
        <div class="payslip-row">
            <span>{{ $line['name'] }}</span>
            <span class="text-success">+&#8369;{{ number_format((float) $line['amount'], 2) }}</span>
        </div>
        @if(!empty($line['note']))
        <div class="small text-muted ps-2 mb-1"><em>{{ $line['note'] }}</em></div>
        @endif
        @endforeach

        <div class="payslip-row" style="font-weight:600; border-top:1px solid #e9ecef; padding-top:4px; margin-top:4px;">
            <span>Total Additions</span>
            <span class="text-success">+&#8369;{{ number_format($otPay + (float) ($item->total_earnings ?? 0) + $adjAdditionsTotal, 2) }}</span>
        </div>
        @endif

        {{-- DEDUCTIONS Section (benefit deductions + negative adjustment lines, if any) --}}
        @php $deductions = $item->deductions_breakdown ?? []; @endphp
        @if(count($deductions) > 0 || count($adjDeductions) > 0)
        <div class="payslip-divider"></div>
        <div class="payslip-section-title"><i class="bi bi-dash-circle"></i> Deductions</div>

        @foreach($deductions as $deduction)
        <div class="payslip-row">
            <span>{{ $deduction['name'] }}</span>
            <span class="text-danger">(&#8369;{{ number_format($deduction['amount'], 2) }})</span>
        </div>
        @endforeach

        @foreach($adjDeductions as $line)
        <div class="payslip-row">
            <span>{{ $line['name'] }}</span>
            <span class="text-danger">(&#8369;{{ number_format(abs((float) $line['amount']), 2) }})</span>
        </div>
        @if(!empty($line['note']))
        <div class="small text-muted ps-2 mb-1"><em>{{ $line['note'] }}</em></div>
        @endif
        @endforeach

        <div class="payslip-row" style="font-weight:600; border-top:1px solid #e9ecef; padding-top:4px; margin-top:4px;">
            <span>Total Deductions</span>
            <span class="text-danger">(&#8369;{{ number_format((float) $item->total_deductions + $adjDeductionsTotal, 2) }})</span>
        </div>
        @endif

        {{-- DAILY BREAKDOWN Section --}}
        @php $breakdown = is_array($item->daily_breakdown) ? array_filter($item->daily_breakdown, 'is_array') : []; @endphp
        @if(count($breakdown) > 0)
        <div class="payslip-divider"></div>
        <div class="payslip-section-title"><i class="bi bi-calendar3"></i> Daily Breakdown</div>

        <div style="overflow-x:auto;">
        <table class="table table-sm table-bordered mb-2" style="font-size:0.78rem;">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th class="text-center">In</th>
                    <th class="text-center">L-Out</th>
                    <th class="text-center">L-In</th>
                    <th class="text-center">Out</th>
                    <th class="text-end">Hours</th>
                    <th class="text-end">Late</th>
                    <th class="text-end">UT</th>
                    <th class="text-end">OT</th>
                    <th class="text-end">Rate</th>
                    <th class="text-end">Amount</th>
                </tr>
            </thead>
            <tbody>
            @php
                $totalBdHours = 0;
                $totalBdLate = 0;
                $totalBdUT = 0;
                $totalBdOT = 0;
                $totalBdAmount = 0;
            @endphp
            @foreach($breakdown as $bd)
                @php
                    $isNotCounted = ($bd['not_counted'] ?? false);
                    // A day that is not counted at all: before the start date, or without an employment status.
                    $isBeforeStart = in_array($bd['type'] ?? '', ['before_start', 'no_status'], true);
                    $bdMinutes = $minutes->row($bd);
                    $rowClass = '';
                    $rowStyle = '';
                    if ($isBeforeStart) {
                        $rowClass = 'table-secondary text-muted';
                    } elseif (($bd['type'] ?? '') === 'rest_day') {
                        $rowClass = 'table-secondary';
                    } elseif (($bd['type'] ?? '') === 'rest_day_worked') {
                        // ALARMING: worked on rest day but NOT counted
                        $rowStyle = 'background: #ff4444 !important; color: #fff !important; font-weight: 700;';
                    } elseif (($bd['type'] ?? '') === 'holiday') {
                        $rowClass = 'table-warning';
                    } elseif (($bd['type'] ?? '') === 'holiday_not_worked') {
                        $rowClass = 'table-warning';
                    } elseif (($bd['type'] ?? '') === 'absent') {
                        $rowClass = 'table-danger';
                    } elseif (($bd['type'] ?? '') === 'sil') {
                        $rowClass = 'table-info';
                    }
                    $typeLabel = match($bd['type'] ?? 'regular') {
                        'rest_day' => 'Rest Day',
                        'rest_day_worked' => "\u{26A0} RD-P (NOT COUNTED)",
                        'holiday' => '<i class="bi bi-star-fill text-warning"></i> Holiday',
                        'holiday_not_worked' => '<i class="bi bi-star text-warning"></i> Holiday (not worked)',
                        'absent' => $bdMinutes['missing'] > 0 ? 'Missing punch' : 'Absent',
                        'before_start' => 'Before start',
                        'no_status' => 'No status',
                        'sil' => '<i class="bi bi-cup-hot text-info"></i> ' . ((float) ($bd['sil_days'] ?? 1) < 1 ? 'SIL ½' : 'SIL'),
                        default => 'Regular',
                    };

                    // Accumulate totals (include holiday rows in totals now)
                    $isHolidayRow = (($bd['type'] ?? '') === 'holiday');
                    if (!$isNotCounted) {
                        $totalBdHours += ($bd['hours'] ?? 0);
                        if (!$isHolidayRow) {
                            $totalBdLate += $bdMinutes['late'];
                            $totalBdUT += $bdMinutes['undertime'];
                        }
                        $totalBdOT += ($bd['ot'] ?? 0);
                        $totalBdAmount += ($bd['amount'] ?? 0);
                    }
                @endphp
                <tr class="{{ $rowClass }}" style="{{ $rowStyle }}">
                    <td style="white-space:nowrap;">{{ \Carbon\Carbon::parse($bd['date'])->format('M d') }}</td>
                    <td>
                        {!! $typeLabel !!}
                        @foreach($minutes::rowWarnings($bd) as $warning)
                        <div class="text-dark fw-semibold"><i class="bi bi-exclamation-triangle-fill"></i> {{ $warning }}</div>
                        @endforeach
                    </td>
                    <td class="text-center" style="white-space:nowrap;">{{ \App\Support\ClockTime::label($bd['time_in'] ?? null) ?? '—' }}</td>
                    <td class="text-center" style="white-space:nowrap;">{{ \App\Support\ClockTime::label($bd['lunch_out'] ?? null) ?? '—' }}</td>
                    <td class="text-center" style="white-space:nowrap;">{{ \App\Support\ClockTime::label($bd['lunch_in'] ?? null) ?? '—' }}</td>
                    <td class="text-center" style="white-space:nowrap;">{{ \App\Support\ClockTime::label($bd['time_out'] ?? null) ?? '—' }}</td>
                    <td class="text-end">{{ $isBeforeStart ? '—' : ($bd['hours'] ?? 0) . 'h' }}</td>
                    @if($bdMinutes['missing'] > 0)
                    <td class="text-end text-danger" colspan="2">Missing punch {{ $bdMinutes['missing'] }}m</td>
                    @else
                    <td class="text-end {{ $bdMinutes['late'] > 0 ? ($isNotCounted ? '' : 'text-danger') : '' }}">{{ $bdMinutes['late'] > 0 ? $bdMinutes['late'] . 'm' : '—' }}</td>
                    <td class="text-end {{ $bdMinutes['undertime'] > 0 ? ($isNotCounted ? '' : 'text-danger') : '' }}">{{ $bdMinutes['undertime'] > 0 ? $bdMinutes['undertime'] . 'm' : '—' }}</td>
                    @endif
                    <td class="text-end {{ ($bd['ot'] ?? 0) > 0 ? ($isNotCounted ? '' : 'text-success') : '' }}">{{ ($bd['ot'] ?? 0) > 0 ? $bd['ot'] . 'm' : '—' }}</td>
                    @if($isBeforeStart)
                    <td class="text-end">—</td>
                    <td class="text-end">—</td>
                    @else
                    <td class="text-end">&#8369;{{ number_format($bd['rate'] ?? $item->daily_rate, 2) }}</td>
                    <td class="text-end">@if($isNotCounted)<s style="opacity:0.6">&#8369;0.00</s>@else&#8369;{{ number_format($bd['amount'] ?? 0, 2) }}@endif</td>
                    @endif
                </tr>
            @endforeach
            </tbody>
            <tfoot class="table-dark fw-bold" style="font-size:0.78rem;">
                <tr>
                    <td colspan="6" class="text-end">TOTALS</td>
                    <td class="text-end">{{ round($totalBdHours, 1) }}h</td>
                    <td class="text-end">{{ $totalBdLate > 0 ? $totalBdLate . 'm' : '—' }}</td>
                    <td class="text-end">{{ $totalBdUT > 0 ? $totalBdUT . 'm' : '—' }}</td>
                    <td class="text-end">{{ $totalBdOT > 0 ? $totalBdOT . 'm' : '—' }}</td>
                    <td></td>
                    <td class="text-end">&#8369;{{ number_format($totalBdAmount, 2) }}</td>
                </tr>
                @if($minutes->missing > 0)
                <tr>
                    <td colspan="7" class="text-end">MISSING PUNCH ({{ $minutes->missingDays }} {{ $minutes->missingDays === 1 ? 'day' : 'days' }})</td>
                    <td colspan="2" class="text-end">{{ $minutes->missing }}m</td>
                    <td colspan="3"></td>
                </tr>
                @endif
            </tfoot>
        </table>
        </div>
        @endif

        {{-- HOLIDAY EARNINGS DETAIL (separate table) --}}
        @php $holidayDetail = $item->holiday_earnings_detail ?? []; @endphp
        @if(count($holidayDetail) > 0)
        <div class="payslip-divider"></div>
        <div class="payslip-section-title"><i class="bi bi-star-fill text-warning"></i> Holiday Earnings Detail</div>

        <div style="overflow-x:auto;">
        <table class="table table-sm table-bordered mb-2" style="font-size:0.78rem;">
            <thead style="background: #fff3cd;">
                <tr>
                    <th>Date</th>
                    <th>Holiday</th>
                    <th>Type</th>
                    <th class="text-end">Hours Worked</th>
                    <th class="text-end">Holiday Pay</th>
                </tr>
            </thead>
            <tbody>
            @php $totalHolidayPremium = 0; @endphp
            @foreach($holidayDetail as $hd)
                @php $totalHolidayPremium += ($hd['guaranteed'] ?? 0); @endphp
                <tr class="table-warning">
                    <td>{{ \Carbon\Carbon::parse($hd['date'])->format('M d') }}</td>
                    <td>{{ $hd['holiday_name'] }}</td>
                    <td>{{ ucfirst($hd['holiday_type'] ?? 'regular') }}</td>
                    <td class="text-end">{{ $hd['hours_worked'] ?? 0 }}h / {{ $hd['hours_required'] ?? 8 }}h</td>
                    <td class="text-end text-success fw-bold">+&#8369;{{ number_format($hd['guaranteed'] ?? 0, 2) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot style="background: #fff3cd; font-weight: 700; font-size: 0.78rem;">
                <tr>
                    <td colspan="4" class="text-end">Total Holiday Pay</td>
                    <td class="text-end text-success">+&#8369;{{ number_format($totalHolidayPremium, 2) }}</td>
                </tr>
            </tfoot>
        </table>
        </div>
        <div class="small text-muted mb-2">
            <em>Regular holiday pay is a whole day's rate, however long the work was. The special holiday premium follows the hours worked. The pay for the work itself is in the daily breakdown above.</em>
        </div>
        @endif

        {{-- NET PAY --}}
        <div class="payslip-divider"></div>
        <div class="payslip-row net-pay">
            <span>NET PAY</span>
            <span>&#8369;{{ number_format($item->final_pay, 2) }}</span>
        </div>

        <div class="mt-3 mb-3 small text-muted text-center">
            Generated on {{ now()->format('M d, Y g:i A') }} &bull; Payroll Run #{{ $run->id }}
        </div>
    </div>
</div>
@endsection
