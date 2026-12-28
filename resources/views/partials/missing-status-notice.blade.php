<div class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2 d-print-none" id="missingStatusNotice">
    <span><i class="bi bi-person-exclamation"></i> {{ $missingStatus }} active {{ $missingStatus === 1 ? 'employee has' : 'employees have' }} no employment status.</span>
    <a href="{{ route('employees.missing-status') }}" class="btn btn-danger">Fix now</a>
</div>