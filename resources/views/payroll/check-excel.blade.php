@extends('layouts.app')

@section('title', 'Check with Excel')
@section('page-title', 'Check with Excel')

@push('styles')
<style>
    /* One line of a person: side by side on a computer, under each other on a phone. */
    .check-line { display: grid; grid-template-columns: 1.3fr 1fr 1fr 1fr; gap: .25rem 1rem; padding: .6rem 0; border-top: 1px solid #e9ecef; }
    .check-line.two { grid-template-columns: 1.3fr 1fr 1fr; }
    .check-line small { color: #6c757d; display: block; }
    .check-why { grid-column: 1 / -1; }
    .check-total { min-width: 11rem; }
    .check-page, .check-page td { overflow-wrap: anywhere; }
    @media (max-width: 767.98px) {
        .check-line, .check-line.two { grid-template-columns: 1fr 1fr; }
        .check-line > .check-name { grid-column: 1 / -1; }
        .check-total { min-width: 100%; }
    }
</style>
@endpush

@section('content')
<div class="check-page" style="max-width:1000px">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <span class="badge {{ $run->isFinal() ? 'bg-success' : 'bg-secondary' }}">{{ strtoupper($run->status) }}</span>
        Payroll run #{{ $run->id }}: <strong>{{ $run->cutoff_start->format('M j, Y') }} to {{ $run->cutoff_end->format('M j, Y') }}</strong>,
        {{ $people }} {{ \Illuminate\Support\Str::plural('person', $people) }}
    </div>
    <a href="{{ $opensPayroll ? route('payroll.show', $run) : route('payroll.index') }}" class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-left"></i> Back</a>
</div>

@if($refused)
<div class="alert alert-danger">{{ $refused }}</div>
@endif

{{-- Another cutoff: nothing is compared yet --}}
@if($mismatch)
<div class="alert alert-warning" id="other-cutoff">
    <h5 class="alert-heading">This Excel is for another cutoff</h5>
    <p>{{ $mismatch }}</p>
    @if($rightRun)
    <form method="POST" action="{{ route('payroll.check-excel.run', $rightRun) }}" class="d-inline-block me-2 mb-2">
        @csrf
        <input type="hidden" name="read" value="{{ $read }}">
        <button type="submit" class="btn btn-primary">Check it with run #{{ $rightRun->id }}</button>
    </form>
    @elseif($cutoff)
    <p>There is no payroll run for {{ \App\Services\PayrollExcel\PayrollWorkbook::rangeText($cutoff) }} yet.
        @if($canCreate)<a href="{{ route('payroll.create') }}">Create Payroll Run</a>@endif
    </p>
    @endif
    <form method="POST" action="{{ route('payroll.check-excel.run', $run) }}" class="d-inline-block mb-2">
        @csrf
        <input type="hidden" name="read" value="{{ $read }}">
        <input type="hidden" name="any_cutoff" value="1">
        <button type="submit" class="btn btn-outline-secondary">Check with this run anyway</button>
    </form>
</div>
@endif

@if($answer)
{{-- The answer --}}
<div class="card border-0 shadow-sm mb-3" id="answer">
    <div class="card-body">
        <h4 class="mb-1 {{ $answer['isSame'] ? 'text-success' : 'text-danger' }}">
            <i class="bi {{ $answer['isSame'] ? 'bi-check-circle' : 'bi-exclamation-circle' }}"></i> {{ $answer['headline'] }}
        </h4>
        @if($answer['made'])<div class="text-muted">{{ $answer['made'] }}</div>@endif
        <div class="d-flex flex-wrap gap-3 mt-3">
            <div class="check-total"><span class="text-muted">In the Excel</span> <span class="fs-5 d-block">{{ $answer['excelTotal'] }}</span></div>
            @if($answer['seesPay'])
            <div class="check-total"><span class="text-muted">On the site</span> <span class="fs-5 d-block">{{ $answer['siteTotal'] }}</span></div>
            <div class="check-total"><span class="text-muted">Difference</span> <span class="fs-5 d-block">{{ $answer['difference'] }}</span> <span class="small">{{ $answer['higher'] }}</span></div>
            @endif
        </div>
        @if(!$answer['seesPay'])
        <div class="form-text">The amounts here are from your Excel. Only the CEO sees the amounts of the site.</div>
        @endif
        @if($answer['otherCutoff'])
        <div class="alert alert-warning py-2 mt-3 mb-0">{{ $answer['otherCutoff'] }}</div>
        @endif
        @if($answer['changed'])
        <div class="alert alert-warning py-2 mt-3 mb-0">
            <strong>The site changed after this run was computed.</strong> A recompute changes the pay of {{ $answer['changed'] }} {{ \Illuminate\Support\Str::plural('person', $answer['changed']) }}.
            @if($answer['runLink'])
            If this payroll is not paid yet, press Recompute on the <a href="{{ $answer['runLink'][0] }}" target="_blank" rel="noopener">payroll run</a>, then Check again.
            @else
            If this payroll is not paid yet, ask the CEO to recompute this run, then press Check again.
            @endif
        </div>
        @endif
        <form method="POST" action="{{ route('payroll.check-excel.run', $run) }}" id="again" class="mt-3">
            @csrf
            <input type="hidden" name="read" value="{{ $read }}">
            @if($anyCutoff)<input type="hidden" name="any_cutoff" value="1">@endif
            <button type="submit" class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-clockwise"></i> Check again</button>
            <span class="form-text">After you fix something on the site. No need to upload again.</span>
        </form>
    </div>
</div>

{{-- Names to pick --}}
@php $open = collect($answer['asked'])->contains(fn ($ask) => $ask['picked'] === null); @endphp
@if($answer['asked'])
<section class="card border-0 shadow-sm mb-3" id="{{ $open ? 'who-is-this' : 'picked' }}">
    <div class="card-body">
        <h5>{{ $open ? 'Who is this?' : 'You picked' }}</h5>
        @if($open)<p class="text-muted small">Pick the person on the site. It is used only for this check.</p>@endif
        @foreach($answer['asked'] as $key => $ask)
        <div class="row g-2 align-items-center mb-2">
            <div class="col-md-5"><strong>{{ $ask['name'] }}</strong> <span class="text-muted">in the Excel, {{ $ask['excel'] }}</span><div class="small text-muted">{{ $ask['why'] }}</div></div>
            <div class="col-md-7">
                <select name="who[{{ $key }}]" form="again" class="form-select form-select-sm" aria-label="Who is {{ $ask['name'] }}">
                    <option value="">Pick a person</option>
                    <option value="0" @selected($ask['picked'] === 0)>Not on the site</option>
                    @foreach($ask['choices'] as $group => $people)
                    <optgroup label="{{ $group }}">
                        @foreach($people as $id => $label)
                        <option value="{{ $id }}" @selected($ask['picked'] === $id)>{{ $label }}</option>
                        @endforeach
                    </optgroup>
                    @endforeach
                </select>
            </div>
        </div>
        @endforeach
        <button type="submit" form="again" class="btn btn-primary btn-sm mt-2">{{ $open ? 'Use these names' : 'Change' }}</button>
    </div>
</section>
@endif

{{-- Who is not the same --}}
@if($answer['different'])
<h5 class="mt-4">Not the same</h5>
@endif
@foreach($answer['different'] as $person)
<section class="card border-0 shadow-sm mb-3" id="person-{{ $person['id'] }}">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
            <h5 class="mb-0">{{ $person['name'] }}</h5>
            @if($person['payslip'])<a href="{{ $person['payslip'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">Payslip on the site</a>@endif
        </div>
        <div class="d-flex flex-wrap gap-3 mb-2">
            <div>Net pay: Excel <strong>{{ $person['excel'] }}</strong></div>
            @if($person['site'] !== null)
            <div>Site <strong>{{ $person['site'] }}</strong></div>
            <div class="text-danger">Difference <strong>{{ $person['difference'] }}</strong> {{ $person['higher'] }}</div>
            @endif
        </div>
        @if($person['after'])<div class="alert alert-warning py-2 mb-2">{{ $person['after'] }}</div>@endif
        @foreach($person['lines'] as $line)
        <div class="check-line {{ $answer['seesPay'] ? '' : 'two' }}">
            <strong class="check-name">{{ $line['label'] }}</strong>
            <div><small>Excel</small> {{ $line['excel'][0] }} <span class="d-block">{{ $line['excel'][1] }}</span></div>
            <div><small>Site</small> {{ $line['site'][0] }} <span class="d-block">{{ $line['site'][1] ?? ($line['site'][0] === '' ? 'Not the same' : '') }}</span></div>
            @if($answer['seesPay'])
            <div>@if($line['difference'])<small>Difference</small> {{ $line['difference'] }} <span class="d-block small text-muted">{{ $line['higher'] }}</span>@endif</div>
            @endif
            <div class="check-why">
                @if($line['adjustments'])<div class="small text-muted">On the site, added by hand: {{ implode('; ', $line['adjustments']) }}</div>@endif
                @foreach($line['reasons'] as [$text, $link])
                <div class="small mt-1"><i class="bi bi-arrow-right-short"></i>{{ $text }}
                    @if($link)<a href="{{ $link[0] }}" target="_blank" rel="noopener">{{ $link[1] }}</a>@endif
                </div>
                @endforeach
            </div>
        </div>
        @endforeach
    </div>
</section>
@endforeach

@if($answer['needs'])
<section class="card border-0 shadow-sm mb-3" id="needs-checking">
    <div class="card-body">
        <h5>Needs checking</h5>
        <ul class="mb-0 ps-3">
            @foreach($answer['needs'] as [$text, $link])
            <li class="mb-1">{{ $text }} @if($link)<a href="{{ $link[0] }}" target="_blank" rel="noopener">{{ $link[1] }}</a>@endif</li>
            @endforeach
        </ul>
    </div>
</section>
@endif

@if($answer['rounding'])
<section class="card border-0 shadow-sm mb-3" id="rounding">
    <div class="card-body">
        <h5>Rounding</h5>
        <p class="text-muted small mb-2">These people differ by less than ₱1.00. It is only rounding.</p>
        <ul class="mb-0 ps-3">
            @foreach($answer['rounding'] as $person)
            <li>{{ $person['name'] }}@if($person['difference'] !== null): {{ $person['difference'] }}@endif</li>
            @endforeach
        </ul>
    </div>
</section>
@endif

@if($answer['same'])
<details class="card border-0 shadow-sm mb-3" id="same">
    <summary class="card-body text-success">{{ count($answer['same']) }} {{ count($answer['same']) === 1 ? 'person is' : 'people are' }} the same</summary>
    <ul class="px-5">
        @foreach($answer['same'] as $name)<li>{{ $name }}</li>@endforeach
    </ul>
</details>
@endif

@if($answer['skipped'])
<p class="text-muted small">Tabs not read: {{ implode(', ', $answer['skipped']) }}. They are not a payslip of one person.</p>
@endif
@endif

{{-- The upload --}}
<div class="card border-0 shadow-sm mb-3" id="upload">
    <div class="card-body">
        <h5>{{ $answer || $mismatch ? 'Check another Excel' : 'Upload the payroll Excel' }}</h5>
        <form method="POST" action="{{ route('payroll.check-excel.run', $run) }}" enctype="multipart/form-data" id="uploadForm">
            @csrf
            <label for="excel" class="form-label">Payroll Excel of this cutoff (.xlsx, up to 2 MB)</label>
            <input type="file" class="form-control" id="excel" name="excel" required
                   accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
            <div class="text-danger small mt-1" id="excelTooBig" hidden>{{ \App\Services\PayrollExcel\ExcelRefused::TOO_BIG }}</div>
            <button type="submit" class="btn btn-primary mt-3" id="uploadButton"><i class="bi bi-file-earmark-check"></i> Check</button>
            <div class="form-text">This only compares. It does not change the payroll, and the file is not kept.</div>
        </form>
    </div>
</div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('excel');
    const button = document.getElementById('uploadButton');
    const tooBig = document.getElementById('excelTooBig');
    input.addEventListener('change', function () {
        const big = input.files.length > 0 && input.files[0].size > {{ \App\Services\PayrollExcel\XlsxReader::MAX_FILE }};
        tooBig.hidden = !big;
        button.disabled = big;
    });
    document.getElementById('uploadForm').addEventListener('submit', function () {
        button.disabled = true;
        button.textContent = 'Checking...';
    });
    // Coming back with the browser's Back button: the form works again.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) { window.location.reload(); }
    });
});
</script>
@endpush
