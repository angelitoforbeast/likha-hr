{{-- One employee of the Missing Status screen: who it is, and both fixes. --}}
@php
    // What was typed before a refused save, else the usual value.
    $typed = function (string $field, ?string $default) use ($e) {
        $old = old($field);
        if (!is_array($old) || !array_key_exists($e->id, $old)) {
            return $default;
        }

        return is_scalar($old[$e->id]) ? (string) $old[$e->id] : '';
    };
    $lastDay = $typed('last_day', $e->last_seen !== null && $e->last_seen <= $yesterday ? $e->last_seen : '');
    $ticked = in_array((string) $e->id, array_map(fn ($id) => is_scalar($id) ? (string) $id : '', (array) old('ticked', [])), true);
    $error = $errors->first("row.{$e->id}");
    $shown = fn ($day) => \App\Services\MissingStatusService::shown($day);
@endphp
<li class="ms-row{{ $error ? ' ms-refused' : '' }}" id="employee-{{ $e->id }}" data-employee="{{ $e->id }}" data-open-days="{{ json_encode($e->open_days) }}">
    <div class="ms-who">
        @if($maySetInactive)
        <input type="checkbox" class="form-check-input ms-tick" id="tick-{{ $e->id }}" value="{{ $e->id }}" {{ $ticked ? 'checked' : '' }}>
        @endif
        <div class="ms-facts">
            <label class="fw-semibold d-block" for="tick-{{ $e->id }}">{{ $e->display_name }}</label>
            <div class="small text-muted">ID {{ $e->zkteco_id }} · {{ $e->actual_name ? 'Biometric name: ' . $e->full_name : 'No actual name' }}</div>
            <div class="small text-muted">{{ $e->department->name ?? 'No department' }}</div>
            <div class="small">Last attendance: <strong>{{ $e->last_seen ? $shown($e->last_seen) : 'Never' }}</strong></div>
            <div class="small">{{ $e->was_in_payroll ? 'Has been in payroll' : 'Never in payroll' }}</div>
            @foreach($e->other_statuses as $line)
            <div class="small">{{ $line }}</div>
            @endforeach
            <a class="small" href="{{ route('employees.edit', $e) }}">Open employee</a>
        </div>
    </div>

    <div class="ms-fixes">
        @if($error)
        <div class="ms-note text-danger fw-semibold" role="alert">{{ \Illuminate\Support\Str::after($error, $e->display_name . ': ') }}</div>
        @endif
        @if($maySetStatus)
        <form method="POST" action="{{ route('employees.missing-status.give', $e) }}" class="ms-fix ms-give" novalidate>
            @csrf
            <div>
                <label class="form-label small mb-1" for="status-{{ $e->id }}">Employment status</label>
                <select class="form-select" id="status-{{ $e->id }}" name="status[{{ $e->id }}]">
                    <option value="">Choose...</option>
                    @foreach($statuses as $status)
                    <option value="{{ $status->id }}" {{ $typed('status', '') === (string) $status->id ? 'selected' : '' }}>{{ $status->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label small mb-1" for="since-{{ $e->id }}">Since</label>
                <input type="date" class="form-control ms-date" id="since-{{ $e->id }}" name="since[{{ $e->id }}]" value="{{ $typed('since', '') }}" data-label="Since, {{ $e->display_name }}" data-max="{{ now()->toDateString() }}">
            </div>
            <button type="submit" class="btn {{ $e->long_away ? 'btn-outline-primary' : 'btn-primary' }}">Save</button>
        </form>
        @endif
        @if($maySetStatus && $maySetInactive)
        <div class="ms-or text-muted small">or</div>
        @endif
        @if($maySetInactive)
        <form method="POST" action="{{ route('employees.missing-status.left') }}" class="ms-fix ms-left" novalidate>
            @csrf
            <input type="hidden" name="employees[]" value="{{ $e->id }}">
            <div>
                <label class="form-label small mb-1" for="last-day-{{ $e->id }}">Last day{{ $e->last_seen ? '' : ' (optional)' }}</label>
                <input type="date" class="form-control ms-date" id="last-day-{{ $e->id }}" name="last_day[{{ $e->id }}]" value="{{ $lastDay }}" data-label="Last day, {{ $e->display_name }}" data-max="{{ $yesterday }}">
            </div>
            <button type="submit" class="btn {{ $e->long_away ? 'btn-danger' : 'btn-outline-danger' }}">Does not work here</button>
        </form>
        @endif
        @if($maySetStatus)
        <div class="ms-note ms-lost text-danger fw-semibold d-none" role="status"></div>
        @endif
        @if($maySetInactive && $e->pay_open)
        <div class="ms-note small">The last days may not be paid yet. Payroll leaves out inactive people, so finish their pay first.</div>
        @endif
    </div>
</li>