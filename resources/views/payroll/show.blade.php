@extends('layouts.app')

@section('title', 'Payroll Run #' . $run->id)
@section('page-title', 'Payroll Run #' . $run->id)

@section('content')
@if(!$adjustmentsReady)
<div class="alert alert-warning py-2"><i class="bi bi-tools"></i> {{ \App\Models\PayrollAdjustment::NOT_READY }}</div>
@endif
@if(($pendingRequests ?? 0) > 0)
<div class="alert alert-warning py-2" id="pendingRequestsWarning">
    <i class="bi bi-hourglass-split"></i>
    <strong>{{ $pendingRequests }} pending attendance {{ \Illuminate\Support\Str::plural('request', $pendingRequests) }}</strong>
    in this period {{ $pendingRequests === 1 ? 'is' : 'are' }} not approved yet. They are not in this payroll, and once the run is finalized
    its dates are locked and they can no longer be approved.
</div>
@endif
@if(($question = session('recomputeQuestion')) && !$run->isFinal())
<div class="alert alert-danger" id="recomputeQuestion" role="alert">
    <strong>This payroll ended on {{ $run->cutoff_end->format('M j, Y') }}. A recompute lowers the pay of {{ count($question['people']) }} {{ count($question['people']) === 1 ? 'employee' : 'employees' }}, because some days have no employment status. Nothing is changed yet.</strong>
    <ul class="list-unstyled mb-2 mt-2">
        @foreach($question['people'] as $person)
        <li>{{ $person['name'] }} ({{ $person['dates'] }}): {{ number_format($person['from'], 2) }} to {{ number_format($person['to'], 2) }}</li>
        @endforeach
    </ul>
    <form method="POST" action="{{ route('payroll.recompute', $run) }}" class="d-flex flex-wrap gap-2">
        @csrf
        <input type="hidden" name="confirmed" value="{{ $question['key'] }}">
        <a href="{{ route('payroll.show', $run) }}" class="btn btn-secondary">Keep it as it is</a>
        <button type="submit" class="btn btn-outline-danger">Recompute anyway</button>
    </form>
</div>
@endif
@if($withoutStatus && $withoutStatus['missing']->isNotEmpty())
<div class="alert alert-danger py-2" id="missingStatusWarning">
    <strong><i class="bi bi-person-exclamation"></i> {{ $withoutStatus['notice'] }}</strong>
    <ul class="list-unstyled mb-1 mt-1">
        @foreach($withoutStatus['missing'] as $person)
        <li>{{ $person['name'] }} ({{ $person['dates'] }}) <a class="alert-link d-inline-block py-1" href="{{ $person['fix'] }}">Fix now</a></li>
        @endforeach
    </ul>
    <div class="small">After the status is set, recompute this payroll. Attendance, overtime and adjustments are kept.</div>
</div>
@endif
@if($withoutStatus && $withoutStatus['changed']->isNotEmpty())
<div class="alert alert-warning py-2" id="statusChangedWarning">
    <strong><i class="bi bi-arrow-clockwise"></i> {{ $withoutStatus['changedNotice'] }}</strong>
    <div class="small mt-1">{{ $withoutStatus['changed']->implode(', ') }}</div>
</div>
@endif
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <span class="badge {{ $run->status === 'final' ? 'bg-success' : 'bg-secondary' }} fs-6">
            {{ strtoupper($run->status) }}
        </span>
        <span class="ms-2 text-muted">
            {{ $run->cutoff_start->format('M d') }} — {{ $run->cutoff_end->format('M d, Y') }}
        </span>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @if(!$run->isFinal() && auth()->user() && auth()->user()->role === 'ceo')
        <form method="POST" action="{{ route('payroll.recompute', $run) }}"
              onsubmit="return confirm('Recompute this payroll run?\n\n• Master adjustments (payroll_adjustments) will be re-applied to each item snapshot.\n• Attendance changes will be re-applied.\n• Item notes attached to adjustments will be preserved.\n\nContinue?')">
            @csrf
            <button type="submit" class="btn btn-info btn-sm">
                <i class="bi bi-arrow-clockwise"></i> Recompute
            </button>
        </form>
        @endif
        @if(!$run->isFinal())
        <form method="POST" action="{{ route('payroll.finalize', $run) }}"
              onsubmit="return confirm('{{ ($pendingRequests ?? 0) > 0 ? ($pendingRequests . ' pending attendance ' . \Illuminate\Support\Str::plural('request', $pendingRequests) . ' in this period will not be in this payroll and cannot be approved after the dates are locked.\n\n') : '' }}{{ collect([$withoutStatus['notice'] ?? '', $withoutStatus['changedNotice'] ?? ''])->filter()->map(fn ($text) => $text . '\n\n')->implode('') }}Are you sure you want to finalize this payroll run? This action cannot be undone.')">
            @csrf
            <button type="submit" class="btn btn-warning btn-sm">
                <i class="bi bi-lock"></i> Finalize
            </button>
        </form>
        @endif
        <a href="{{ route('payroll.check-excel', $run) }}" class="btn btn-primary btn-sm">
            <i class="bi bi-file-earmark-check"></i> Check with Excel
        </a>
        <a href="{{ route('payroll.export-csv', $run) }}" class="btn btn-outline-success btn-sm">
            <i class="bi bi-filetype-csv"></i> CSV
        </a>
        <a href="{{ route('payroll.export-pdf', $run) }}" class="btn btn-outline-secondary btn-sm" target="_blank">
            <i class="bi bi-printer"></i> Print
        </a>
        <a href="{{ route('payroll.index') }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-arrow-left"></i> Back
        </a>
    </div>
</div>

<div class="alert alert-warning py-2 d-none" id="adjustmentsHeld" role="status"></div>

{{-- Filters --}}
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-2">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small mb-0">Search Name</label>
                <input type="text" name="search_name" class="form-control form-control-sm"
                       placeholder="Type employee name..."
                       value="{{ request('search_name') }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-0">Department</label>
                <select name="department_id" class="form-select form-select-sm">
                    <option value="">All Departments</option>
                    @foreach($departments as $dept)
                        <option value="{{ $dept->id }}" {{ request('department_id') == $dept->id ? 'selected' : '' }}>
                            {{ $dept->name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Filter</button>
            </div>
            @if(request('search_name') || request('department_id'))
            <div class="col-auto">
                <a href="{{ route('payroll.show', $run) }}" class="btn btn-sm btn-outline-secondary">Clear</a>
            </div>
            @endif
        </form>
    </div>
</div>

{{-- Payroll Summary Table --}}
<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0" style="font-size: 0.78rem;">
                <thead class="table-dark">
                    <tr>
                        <th>Employee</th>
                        <th>Dept</th>
                        <th class="text-end" style="font-size:0.7rem;">Daily<br>Rate</th>
                        <th class="text-center" style="font-size:0.7rem;">Req.<br>Days</th>
                        <th class="text-center" style="font-size:0.7rem;">Days<br>Worked</th>
                        <th class="text-center" style="font-size:0.7rem;">Absent</th>
                        <th class="text-center" style="font-size:0.7rem;">Late<br>Min</th>
                        <th class="text-center" style="font-size:0.7rem;">UT<br>Min</th>
                        <th class="text-center" style="font-size:0.7rem;">Missing<br>Punch Min</th>
                        <th class="text-end" style="background:#2c5f2d;color:#fff;">Basic Pay</th>
                        <th class="text-end text-success" style="font-size:0.7rem;">Earnings</th>
                        <th class="text-end text-danger" style="font-size:0.7rem;">Deductions</th>
                        <th class="text-end">Adj.</th>
                        <th class="text-end fw-bold" style="background:#1a3c5e;color:#fff;">NET PAY</th>
                        <th class="text-center" style="width:80px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $item)
                    @php $itemMinutes = $minutes[$item->id]; @endphp
                    <tr id="item-row-{{ $item->id }}">
                        <td class="fw-semibold">
                            {{ $item->employee->display_name ?? '—' }}
                            @foreach($itemMinutes->warnings as $warning)
                            <div class="text-danger" style="font-size:0.7rem;"><i class="bi bi-exclamation-triangle-fill"></i> Needs check: {{ $warning }}</div>
                            @endforeach
                            @if($itemMinutes->startsAfterCutoff)
                            <div class="text-muted fw-normal" style="font-size:0.7rem;">{{ $itemMinutes::STARTS_AFTER_CUTOFF }}</div>
                            @endif
                            {{-- Each adjustment line and who added it (spec 025) --}}
                            <div id="adj-lines-{{ $item->id }}" class="text-muted fw-normal" style="font-size:0.7rem;">
                                @foreach($shownLines[$item->id] as $line)
                                <div>{{ $line['name'] }} {{ number_format((float) $line['amount'], 2) }}{{ isset($line['by']) ? ', added by ' . $line['by'] : '' }}{{ isset($line['held']) ? ' (held, not in the pay)' : '' }}</div>
                                @endforeach
                            </div>
                        </td>
                        <td>
                            @if($item->employee->department ?? null)
                                <span class="badge bg-info text-dark" style="font-size:0.7rem;">{{ $item->employee->department->name }}</span>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end">{{ number_format($item->daily_rate, 2) }}</td>
                        <td class="text-center">{{ $item->required_mandays }}</td>
                        <td class="text-center">{{ $item->days_worked }}</td>
                        <td class="text-center {{ $item->absent_days > 0 ? 'text-danger fw-bold' : '' }}">
                            {{ $item->absent_days }}
                        </td>
                        <td class="text-center {{ $itemMinutes->late > 0 ? 'text-danger' : '' }}">
                            {{ $itemMinutes->late }}
                        </td>
                        <td class="text-center {{ $itemMinutes->undertime > 0 ? 'text-danger' : '' }}">
                            {{ $itemMinutes->undertime }}
                        </td>
                        <td class="text-center {{ $itemMinutes->missing > 0 ? 'text-danger' : '' }}">
                            {{ $itemMinutes->missing }}
                        </td>
                        <td class="text-end fw-semibold">{{ number_format($item->base_pay, 2) }}</td>
                        <td class="text-end {{ ($item->total_earnings ?? 0) > 0 ? 'text-success' : '' }}">
                            {{ number_format($item->total_earnings ?? 0, 2) }}
                        </td>
                        <td class="text-end {{ ($item->total_deductions ?? 0) > 0 ? 'text-danger' : '' }}">
                            {{ number_format($item->total_deductions ?? 0, 2) }}
                        </td>
                        <td class="text-end adj-cell" id="adj-{{ $item->id }}"
                            title="{{ collect($item->adjustmentLines())->map(fn ($l) => $l['name'] . ': ' . number_format((float) $l['amount'], 2))->implode(' | ') }}">
                            {{ number_format($item->adjustments, 2) }}
                        </td>
                        <td class="text-end fw-bold final-cell" id="final-{{ $item->id }}">
                            {{ number_format($item->final_pay, 2) }}
                        </td>
                        <td class="text-center">
                            <a href="{{ route('payroll.payslip', [$run, $item]) }}" class="btn btn-sm btn-outline-info" title="View Payslip">
                                <i class="bi bi-receipt"></i>
                            </a>
                            @if($canEdit)
                            <button class="btn btn-sm btn-outline-primary edit-adj-btn"
                                    data-item-id="{{ $item->id }}"
                                    data-employee="{{ $item->employee->display_name ?? '' }}"
                                    data-lines="{{ json_encode($adjustmentLines[$item->employee_id] ?? []) }}"
                                    data-version="{{ $adjustmentVersions[$item->employee_id] ?? \App\Models\PayrollAdjustment::version(collect()) }}"
                                    title="Edit Adjustments">
                                <i class="bi bi-pencil"></i>
                            </button>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="15" class="text-center text-muted py-4">
                            No payroll items found.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
                @if($items->isNotEmpty())
                <tfoot class="table-dark fw-bold">
                    <tr>
                        <td colspan="2">TOTALS ({{ $items->count() }} employees)</td>
                        <td></td>
                        <td class="text-center">{{ $totals['required_mandays'] }}</td>
                        <td class="text-center">{{ $totals['days_worked'] }}</td>
                        <td class="text-center">{{ $totals['absent_days'] }}</td>
                        <td class="text-center">{{ $totals['total_late_minutes'] }}</td>
                        <td class="text-center">{{ $totals['total_early_minutes'] ?? 0 }}</td>
                        <td class="text-center">{{ $totals['missing_punch_minutes'] }}</td>
                        <td class="text-end">{{ number_format($totals['base_pay'], 2) }}</td>
                        <td class="text-end text-success">{{ number_format($totals['total_earnings'] ?? 0, 2) }}</td>
                        <td class="text-end text-danger">{{ number_format($totals['total_deductions'] ?? 0, 2) }}</td>
                        <td class="text-end">{{ number_format($totals['adjustments'], 2) }}</td>
                        <td class="text-end">{{ number_format($totals['final_pay'], 2) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>

{{-- Formula Reference --}}
<div class="card border-0 shadow-sm mt-3">
    <div class="card-body small text-muted">
        <strong>Computation Reference:</strong><br>
        <strong>Basic Pay</strong> = (Daily Rate &times; Required Mandays) &minus; Absence Ded. &minus; Late Ded. &minus; Undertime Ded. &minus; Missing Punch Ded.<br>
        <strong>Absence Ded.</strong> = Daily Rate &times; Absent Days &nbsp;|&nbsp;
        <strong>Late Ded.</strong> = (Late Min &divide; 60 &divide; 8) &times; Daily Rate &nbsp;|&nbsp;
        <strong>Undertime Ded.</strong> = (UT Min &divide; 60 &divide; 8) &times; Daily Rate &nbsp;|&nbsp;
        <strong>Missing Punch Ded.</strong> = (Missing Punch Min &divide; 60 &divide; 8) &times; Daily Rate<br>
        <strong>NET PAY</strong> = Basic Pay + Earnings (Rice Allowance, etc.) &minus; Deductions (SSS, PhilHealth, Pag-ibig) + Adjustments
    </div>
</div>

{{-- Adjustment Modal: named, signed lines per employee (e.g. "House rent" -1000, "Bonus" +500) --}}
@if($canEdit)
<div class="modal fade" id="adjModal" tabindex="-1" aria-labelledby="adjModalTitle">
    <div class="modal-dialog modal-lg modal-fullscreen-sm-down modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="adjModalTitle">Edit Adjustments</h5>
                    <div class="small text-muted" id="adj-employee"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="adj-item-id">
                <p class="small text-muted mb-2">
                    One line per item: a name and an amount in &#8369;. A positive amount is added to pay,
                    a negative one is deducted (e.g. House rent -1000, Bonus 500).
                </p>
                <div id="adj-lines" class="d-flex flex-column gap-2"></div>
                <p id="adj-empty" class="text-muted small mb-0">No adjustment lines.</p>
                <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="adj-add-line">
                    <i class="bi bi-plus-lg"></i> Add line
                </button>
                <div class="d-flex justify-content-between border-top mt-3 pt-2 fw-semibold">
                    <span>Total adjustment</span>
                    <span>&#8369;<span id="adj-sum">0.00</span></span>
                </div>
                <div id="adj-error" class="alert alert-danger d-none mt-2 mb-0"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="adj-save">Save</button>
            </div>
        </div>
    </div>
    <datalist id="adj-name-suggestions">@foreach($adjustmentNames as $suggestion)<option value="{{ $suggestion }}">@endforeach</datalist>
    <template id="adj-line-template">
        <div class="adj-line d-flex flex-wrap row g-2 align-items-start mx-0">
            <div class="col-12 col-sm-7 ps-0">
                <input type="text" class="form-control adj-name" maxlength="60" list="adj-name-suggestions"
                       placeholder="Name, e.g. House rent" aria-label="Line name" autocomplete="off">
            </div>
            <div class="col col-sm-4 ps-0">
                <div class="input-group">
                    <span class="input-group-text">&#8369;</span>
                    <input type="text" inputmode="decimal" class="form-control text-end adj-amount"
                           placeholder="-1000.00" aria-label="Amount">
                </div>
            </div>
            <div class="col-auto px-0">
                <button type="button" class="btn btn-outline-danger adj-remove" aria-label="Remove line" title="Remove line">
                    <i class="bi bi-trash"></i>
                </button>
            </div>
            <div class="col-12 ps-0 small text-muted adj-by d-none"></div>
            <div class="col-12 ps-0 small text-danger adj-line-error d-none"></div>
        </div>
    </template>
</div>
@endif
@endsection

@if($canEdit)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    const runId = {{ $run->id }};
    const MAX_CENTS = 100000000; // ₱1,000,000.00 per line, the same bound the server enforces
    const linesBox = document.getElementById('adj-lines');
    const template = document.getElementById('adj-line-template');
    const errorBox = document.getElementById('adj-error');
    let currentButton = null;

    const money = cents => (cents / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    // Amounts are read as centavos so the shown total matches the server's sum exactly.
    function toCents(text) {
        const value = String(text).trim().replace(/,/g, '').replace(/^−/, '-'); // − typed or pasted
        if (!/^[+-]?\d{1,7}(\.\d{1,2})?$/.test(value)) return null;
        return Math.round(parseFloat(value) * 100);
    }

    function refresh() {
        let sum = 0;
        const rows = linesBox.querySelectorAll('.adj-line');
        rows.forEach(row => {
            const cents = toCents(row.querySelector('.adj-amount').value);
            if (cents !== null) sum += cents;
        });
        document.getElementById('adj-sum').textContent = money(sum);
        document.getElementById('adj-empty').classList.toggle('d-none', rows.length > 0);
    }

    // Built with DOM properties only: a line name is staff-typed text and never becomes HTML.
    function addLine(line) {
        const row = template.content.firstElementChild.cloneNode(true);
        if (line.id) row.dataset.id = line.id;
        row.querySelector('.adj-name').value = line.name || '';
        row.querySelector('.adj-amount').value = line.amount || '';
        if (line.by) {
            row.querySelector('.adj-by').textContent = 'Added by ' + line.by;
            row.querySelector('.adj-by').classList.remove('d-none');
        }
        row.querySelector('.adj-amount').addEventListener('input', refresh);
        row.querySelector('.adj-remove').addEventListener('click', () => { row.remove(); refresh(); });
        linesBox.appendChild(row);
        refresh();
        return row;
    }

    function showError(message) {
        errorBox.textContent = message;
        errorBox.classList.remove('d-none');
    }

    function lineError(index, message) {
        const row = linesBox.querySelectorAll('.adj-line')[index];
        if (!row) return showError(message);
        const box = row.querySelector('.adj-line-error');
        box.textContent = message;
        box.classList.remove('d-none');
    }

    function clearErrors() {
        errorBox.classList.add('d-none');
        linesBox.querySelectorAll('.adj-line-error').forEach(box => { box.textContent = ''; box.classList.add('d-none'); });
    }

    document.querySelectorAll('.edit-adj-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            currentButton = this;
            document.getElementById('adj-item-id').value = this.dataset.itemId;
            document.getElementById('adj-employee').textContent = this.dataset.employee;
            linesBox.replaceChildren();
            JSON.parse(this.dataset.lines || '[]').forEach(addLine);
            clearErrors();
            refresh();
            new bootstrap.Modal(document.getElementById('adjModal')).show();
        });
    });

    document.getElementById('adj-add-line').addEventListener('click', () => addLine({}).querySelector('.adj-name').focus());

    document.getElementById('adj-save').addEventListener('click', function() {
        clearErrors();
        const itemId = document.getElementById('adj-item-id').value;
        const lines = [];
        let ok = true;
        linesBox.querySelectorAll('.adj-line').forEach((row, index) => {
            const name = row.querySelector('.adj-name').value.trim();
            const cents = toCents(row.querySelector('.adj-amount').value);
            if (name === '') { ok = false; lineError(index, 'Every line needs a name.'); return; }
            if (cents === null) { ok = false; lineError(index, 'Enter an amount with at most 2 decimals, e.g. -1000 or 500.50.'); return; }
            if (cents === 0) { ok = false; lineError(index, 'An adjustment line cannot be zero.'); return; }
            if (Math.abs(cents) > MAX_CENTS) { ok = false; lineError(index, 'An adjustment line cannot be more than ₱1,000,000.00 either way.'); return; }
            lines.push({ id: row.dataset.id ? parseInt(row.dataset.id, 10) : null, name: name, amount: (cents / 100).toFixed(2) });
        });
        if (!ok) return;

        fetch(`/payroll/${runId}/adjustment`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ payroll_item_id: itemId, version: currentButton.dataset.version, lines: lines })
        })
        .then(r => {
            if (r.status === 403) throw new Error('Payroll run is finalized.');
            return r.json();
        })
        .then(data => {
            if (data.success) {
                bootstrap.Modal.getInstance(document.getElementById('adjModal')).hide();
                const cell = document.getElementById('adj-' + itemId);
                cell.textContent = money(Math.round(parseFloat(data.adjustments) * 100));
                cell.title = data.lines.map(l => l.name + ': ' + money(Math.round(parseFloat(l.amount) * 100))).join(' | ');
                document.getElementById('final-' + itemId).textContent = data.final_pay;
                currentButton.dataset.lines = JSON.stringify(data.lines);
                currentButton.dataset.version = data.version;
                document.getElementById('adj-lines-' + itemId).replaceChildren(...data.lines.map(l => {
                    const line = document.createElement('div');
                    line.textContent = l.name + ' ' + money(Math.round(parseFloat(l.amount) * 100)) + (l.by ? ', added by ' + l.by : '') + (data.held ? ' (held, not in the pay)' : '');
                    return line;
                }));
                const held = document.getElementById('adjustmentsHeld');
                held.textContent = data.held || '';
                held.classList.toggle('d-none', !data.held);
                if (data.held) held.scrollIntoView({ block: 'center' });
                return;
            }
            let shown = false;
            Object.entries(data.errors || {}).forEach(([key, messages]) => {
                const match = key.match(/^lines\.(\d+)\./);
                if (match) { lineError(parseInt(match[1], 10), messages[0]); shown = true; }
            });
            if (!shown) showError(data.message || 'Error saving.');
        })
        .catch(err => showError(err.message || 'Network error.'));
    });
});
</script>
@endpush
@endif
