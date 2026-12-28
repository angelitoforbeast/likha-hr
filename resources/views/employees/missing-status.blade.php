@extends('layouts.app')

@section('title', 'Missing Employment Status')
@section('page-title', 'Missing Employment Status')

@section('content')
@if($saved = session('missing_status_saved'))
<div class="alert alert-success" id="missingStatusSaved">
    @if(count($saved) === 1)
        @foreach($saved as $id => $one)
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span>Saved. {{ $one['text'] }}</span>
            @include('employees._missing-status-undo')
        </div>
        @endforeach
    @else
        <div>Saved. {{ count($saved) }} employees are now inactive.</div>
        <details class="mt-2">
            <summary>See who, or undo</summary>
            @foreach($saved as $id => $one)
            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                <span>{{ $one['text'] }}</span>
                @include('employees._missing-status-undo')
            </div>
            @endforeach
        </details>
    @endif
</div>
@endif

@if($recent->isEmpty() && $longAway->isEmpty())
<div class="card border-0 shadow-sm">
    <div class="card-body text-center py-5">
        <i class="bi bi-check-circle text-success fs-1"></i>
        <p class="fs-5 mb-3">Every active employee has an employment status.</p>
        <a href="{{ route('employees.index') }}" class="btn btn-outline-primary">Go to Employees</a>
    </div>
</div>
@else
<p>
    These employees are marked active but have no employment status today.
    @if($maySetStatus && $maySetInactive)
    Choose a status and the first day it counts, or press "Does not work here" for someone who left, a second entry, or someone who was never an employee.
    @elseif($maySetStatus)
    Choose a status and the first day it counts.
    @else
    Press "Does not work here" for someone who left, a second entry, or someone who was never an employee. You cannot set an employment status.
    @endif
</p>

@foreach([
    ['recent', 'Came in during the last 30 days, or newly added', $recent],
    ['long-away', 'Did not come in for 30 days or more', $longAway],
] as [$group, $heading, $people])
@if($people->isNotEmpty())
<section class="card border-0 shadow-sm mb-4" id="{{ $group }}">
    <div class="card-header bg-white">
        <h5 class="mb-0">{{ $heading }} ({{ $people->count() }})</h5>
        @if($group === 'long-away')
        <div class="small text-muted">Probably not working here any more.</div>
        @if($maySetInactive && $people->count() > 1)
        <div class="form-check mt-2">
            <input type="checkbox" class="form-check-input ms-tick-all" id="tick-all">
            <label class="form-check-label" for="tick-all">Tick all {{ $people->count() }}</label>
        </div>
        @endif
        @endif
    </div>
    <ul class="list-unstyled mb-0">
        @foreach($people as $e)
            @include('employees._missing-status-row')
        @endforeach
    </ul>
</section>
@endif
@endforeach

@if($maySetInactive)
{{-- Filled in by the script with the ticked employees and the last day of each row. --}}
<form method="POST" action="{{ route('employees.missing-status.left') }}" id="tickedForm" class="ms-bar d-none">
    @csrf
    <span><strong id="tickedCount">0</strong> ticked. Check each last day first.</span>
    <button type="submit" class="btn btn-danger">Does not work here</button>
</form>
@endif
@endif
@endsection

@push('styles')
<style>
    .ms-row { display: grid; grid-template-columns: minmax(230px, 1fr) 735px; gap: .75rem 1.5rem; padding: 1rem; border-top: 1px solid #dee2e6; scroll-margin-top: 1rem; }
    .ms-row:first-child { border-top: 0; }
    .ms-refused { background: #fdf3f4; }
    .ms-who { display: flex; gap: .75rem; min-width: 0; }
    .ms-who .ms-tick { flex: none; width: 1.25rem; height: 1.25rem; }
    .ms-facts { min-width: 0; overflow-wrap: anywhere; }
    .ms-fixes { display: flex; flex-wrap: wrap; align-items: flex-end; align-content: flex-start; gap: .5rem 1rem; }
    .ms-fix { display: flex; align-items: flex-end; gap: .5rem; }
    .ms-fix select { width: 165px; }
    .ms-fix input:not([type=hidden]) { width: 135px; }
    .ms-fix .form-control { background-color: #fff; }
    .ms-or { padding-bottom: .5rem; }
    .ms-note { flex-basis: 100%; }
    .ms-bar { position: sticky; bottom: 0; z-index: 10; background: #fff; border: 1px solid #dee2e6; border-radius: .375rem; box-shadow: 0 -.25rem .75rem rgba(0, 0, 0, .12); padding: .75rem 1rem; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem 1rem; }
    @media (max-width: 1319.98px) {
        .ms-row { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 767.98px) {
        .ms-fixes, .ms-fix { flex-direction: column; flex-wrap: nowrap; align-items: stretch; }
        .ms-fix select, .ms-fix input:not([type=hidden]) { width: 100%; }
        .ms-or { padding: 0; text-align: center; }
        /* The note about "Since" stays under its own button. */
        .ms-lost ~ .ms-note, .ms-or, .ms-left { order: 1; }
        .ms-fix .btn, .ms-bar .btn { min-height: 44px; }
        .ms-bar .btn { width: 100%; }
    }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Dates are shown as "Dec 29, 2026", also on a phone.
    if (window.flatpickr) {
        document.querySelectorAll('.ms-date').forEach(function (input) {
            const box = flatpickr(input, { altInput: true, altFormat: 'M j, Y', dateFormat: 'Y-m-d', maxDate: input.dataset.max, disableMobile: true }).altInput;
            box.setAttribute('aria-label', input.dataset.label);
            box.placeholder = 'Choose a date';
        });
    }

    // A status pays from its first day on: says when that leaves days the person came in unpaid.
    const shown = day => new Date(day + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    document.querySelectorAll('.ms-row [name^="since["]').forEach(function (input) {
        const row = input.closest('.ms-row');
        const note = row.querySelector('.ms-lost');
        const open = JSON.parse(row.dataset.openDays || '[]');
        function tell() {
            const lost = input.value ? open.filter(day => day < input.value) : [];
            note.textContent = lost.length === 0 ? '' : lost.length === 1
                ? 'Came in on 1 day before this date, ' + shown(lost[0]) + '. That day will not be paid.'
                : 'Came in on ' + lost.length + ' days before this date, from ' + shown(lost[0]) + '. Those days will not be paid.';
            note.classList.toggle('d-none', lost.length === 0);
        }
        input.addEventListener('change', tell);
        tell();
    });

    const bar = document.getElementById('tickedForm');
    const ticks = Array.from(document.querySelectorAll('.ms-tick'));
    const all = document.getElementById('tick-all');
    const groupTicks = all ? Array.from(document.querySelectorAll('#long-away .ms-tick')) : [];
    const ticked = () => ticks.filter(tick => tick.checked);

    function showTicked() {
        const count = ticked().length;
        if (bar) {
            bar.classList.toggle('d-none', count === 0);
            document.getElementById('tickedCount').textContent = count;
        }
        if (all) {
            all.checked = groupTicks.every(tick => tick.checked);
            all.indeterminate = !all.checked && groupTicks.some(tick => tick.checked);
        }
    }
    ticks.forEach(tick => tick.addEventListener('change', showTicked));
    if (all) all.addEventListener('change', function () {
        groupTicks.forEach(tick => tick.checked = all.checked);
        showTicked();
    });
    showTicked();

    function add(form, name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        input.className = 'ms-carried';
        form.appendChild(input);
    }

    // What was typed and ticked in the other rows goes along, so that it is still there after the save.
    function carry(form) {
        form.querySelectorAll('.ms-carried').forEach(input => input.remove());
        document.querySelectorAll('.ms-row [name^="last_day["], .ms-row [name^="status["], .ms-row [name^="since["]').forEach(function (field) {
            if (field.form !== form) add(form, field.name, field.value);
        });
        ticked().forEach(tick => add(form, 'ticked[]', tick.value));
    }

    document.querySelectorAll('.ms-fix').forEach(form => form.addEventListener('submit', () => carry(form)));
    if (bar) bar.addEventListener('submit', function (event) {
        const count = ticked().length;
        if (!confirm(count === 1 ? 'Set 1 employee to inactive, with the last day in the row?' : 'Set ' + count + ' employees to inactive, each with the last day in its row?')) {
            event.preventDefault();
            return;
        }
        carry(bar);
        ticked().forEach(tick => add(bar, 'employees[]', tick.value));
    });
});
</script>
@endpush