@extends('layouts.app')

@section('title', 'Additions and deductions')
@section('page-title', 'Additions and deductions')

@push('styles')
<style>
    /* One person: name, lines and button side by side on a computer, under each other on a phone. */
    .add-page { max-width: 1000px; overflow-wrap: anywhere; }
    .add-person { display: grid; grid-template-columns: 14rem 1fr auto; gap: .25rem 1.5rem; padding: .75rem 1rem; border-top: 1px solid #e9ecef; }
    .add-person:first-child { border-top: 0; }
    .add-saved-line { display: flex; justify-content: space-between; gap: 1rem; }
    .add-saved-line span:last-child { white-space: nowrap; }
    @media (max-width: 767.98px) {
        .add-person { grid-template-columns: 1fr; }
        .add-person .btn { width: 100%; }
    }
</style>
@endpush

@section('content')
<div class="add-page">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <span class="badge bg-secondary">{{ strtoupper($run->status) }}</span>
        Payroll run #{{ $run->id }}: <strong>{{ $run->cutoff_start->format('M j, Y') }} to {{ $run->cutoff_end->format('M j, Y') }}</strong>
    </div>
    <a href="{{ route('payroll.index') }}" class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-left"></i> Back</a>
</div>

@if(!$ready)
<div class="alert alert-warning"><i class="bi bi-tools"></i> {{ \App\Models\PayrollAdjustment::NO_AUTHORS }}</div>
@else
@if($saved = $people->firstWhere('id', session('linesSaved')))
<div class="alert alert-success d-flex flex-wrap justify-content-between align-items-center gap-2" role="status">
    <span><i class="bi bi-check-circle"></i> Saved for {{ $saved['name'] }}.</span>
    @if($checksExcel)
    <a href="{{ route('payroll.check-excel', $run) }}" class="btn btn-success btn-sm"><i class="bi bi-file-earmark-check"></i> Check with Excel</a>
    @endif
</div>
@endif

<p class="text-muted">
    Add double pay, rent, transportation and other amounts here. They go into this payroll when you save.
    @if($opensPayroll)
    HR does not see the lines you add here, only how many. All lines are on the <a href="{{ route('payroll.show', $run) }}">payroll run</a>.
    @else
    The pay itself is not shown here.
    @endif
</p>

<div class="card border-0 shadow-sm">
    @forelse($people as $person)
    <section class="add-person" id="person-{{ $person['id'] }}" data-person="{{ json_encode($person['state']) }}">
        <div>
            <div class="fw-semibold">{{ $person['name'] }}</div>
            <div class="small text-muted">{{ $person['department'] ?? 'No department' }}</div>
        </div>
        <div>
            @foreach($person['state']['lines'] as $line)
            <div class="add-saved-line">
                <span>{{ $line['name'] }}</span>
                <span class="{{ $line['kind'] === 'deduct' ? 'text-danger' : 'text-success' }}">{{ $line['kind'] === 'deduct' ? 'Deduct' : 'Add' }} &#8369;{{ number_format((float) $line['amount'], 2) }}</span>
            </div>
            @endforeach
            @if($person['state']['others'] > 0)
            <div class="small text-muted">The CEO added {{ $person['state']['others'] }} {{ \Illuminate\Support\Str::plural('line', $person['state']['others']) }}.{{ $opensPayroll ? '' : ' Ask the CEO before you add the same thing.' }}</div>
            @endif
            @if($person['state']['held'])
            <div class="small text-danger">{{ $person['state']['held'] }}</div>
            @endif
        </div>
        <div>
            <button type="button" class="btn btn-sm btn-outline-primary add-open" data-name="{{ $person['name'] }}">
                {{ $person['state']['lines'] ? 'Add or change' : 'Add' }}
            </button>
        </div>
    </section>
    @empty
    <div class="text-center text-muted py-4">No one is in this payroll run.</div>
    @endforelse
</div>

<div class="modal fade" id="addModal" tabindex="-1" aria-labelledby="addModalTitle">
    <div class="modal-dialog modal-lg modal-fullscreen-sm-down modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addModalTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="add-others" class="alert alert-warning py-2 d-none"></div>
                <div id="add-lines" class="d-flex flex-column gap-3"></div>
                <p id="add-empty" class="text-muted mb-0">No lines yet.</p>
                <button type="button" class="btn btn-sm btn-outline-primary mt-3" id="add-line"><i class="bi bi-plus-lg"></i> Add line</button>
                <div id="add-error" class="alert alert-danger d-none mt-3 mb-0" role="alert">
                    <div id="add-error-text"></div>
                    <div id="add-changed" class="d-none">
                        <ul id="add-now" class="mb-2 mt-2"></ul>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="add-load">Load the saved lines and keep my new ones</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="add-save">Save</button>
            </div>
        </div>
    </div>
    <datalist id="add-names">@foreach($names as $name)<option value="{{ $name }}">@endforeach</datalist>
    <template id="add-line-template">
        <div class="add-line row g-2 mx-0">
            <div class="col-12 col-md-5 ps-0">
                <input type="text" class="form-control add-name" maxlength="60" list="add-names" placeholder="Name, e.g. House rent" aria-label="Line name" autocomplete="off">
            </div>
            <div class="col-5 col-md-3 ps-0">
                <select class="form-select add-kind" aria-label="Add or deduct">
                    <option value="">Pick one</option>
                    <option value="add">Add</option>
                    <option value="deduct">Deduct</option>
                </select>
            </div>
            <div class="col ps-0">
                <div class="input-group">
                    <span class="input-group-text">&#8369;</span>
                    <input type="text" inputmode="decimal" class="form-control text-end add-amount" placeholder="1000.00" aria-label="Amount">
                </div>
            </div>
            <div class="col-auto px-0">
                <button type="button" class="btn btn-outline-danger add-remove" aria-label="Remove line" title="Remove line"><i class="bi bi-trash"></i></button>
            </div>
            <div class="col-12 ps-0 small text-danger add-line-error d-none"></div>
        </div>
    </template>
</div>
@endif
</div>
@endsection

@if($ready)
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    const byId = id => document.getElementById(id);
    const linesBox = byId('add-lines');
    const saveButton = byId('add-save');
    let employeeId = null;
    let version = null;
    let savedNow = null; // the lines as they are now, when someone changed them meanwhile

    const othersText = count => 'The CEO added ' + count + (count === 1 ? ' line' : ' lines') + ' for this person. '
        + @json($opensPayroll ? 'It is on the payroll run.' : 'Ask the CEO before you add the same thing.');

    function refresh() {
        byId('add-empty').classList.toggle('d-none', linesBox.children.length > 0);
    }

    // Built with DOM properties only: a line name is typed text and never becomes HTML.
    function addLine(line) {
        const row = byId('add-line-template').content.firstElementChild.cloneNode(true);
        if (line.id) row.dataset.id = line.id;
        row.querySelector('.add-name').value = line.name || '';
        row.querySelector('.add-kind').value = line.kind || '';
        row.querySelector('.add-amount').value = line.amount || '';
        row.querySelector('.add-remove').addEventListener('click', () => { row.remove(); refresh(); });
        linesBox.appendChild(row);
        refresh();
        return row;
    }

    const read = row => ({
        id: row.dataset.id ? parseInt(row.dataset.id, 10) : null,
        name: row.querySelector('.add-name').value.trim(),
        kind: row.querySelector('.add-kind').value,
        amount: row.querySelector('.add-amount').value.trim().replace(/,/g, ''),
    });

    function show(person, unsaved) {
        version = person.version;
        savedNow = null;
        byId('add-others').textContent = othersText(person.others);
        byId('add-others').classList.toggle('d-none', person.others === 0);
        linesBox.replaceChildren();
        person.lines.concat(unsaved).forEach(addLine);
        clearErrors();
        refresh();
    }

    function clearErrors() {
        byId('add-error').classList.add('d-none');
        byId('add-changed').classList.add('d-none');
        linesBox.querySelectorAll('.add-line-error').forEach(box => { box.textContent = ''; box.classList.add('d-none'); });
    }

    function showError(message) {
        byId('add-error-text').textContent = message;
        byId('add-error').classList.remove('d-none');
        byId('add-error').scrollIntoView({ block: 'nearest' });
    }

    /** What was typed stays; the lines as they are saved now are listed, to load when wanted. */
    function showChanged(message, person) {
        savedNow = person;
        const texts = person.lines.map(line => line.name + ': ' + (line.kind === 'deduct' ? 'Deduct' : 'Add') + ' ₱' + line.amount);
        if (person.others > 0) texts.push(othersText(person.others));
        if (texts.length === 0) texts.push('There are no lines now.');
        byId('add-now').replaceChildren(...texts.map(text => {
            const item = document.createElement('li');
            item.textContent = text;
            return item;
        }));
        byId('add-changed').classList.remove('d-none');
        showError(message + ' Saved now:');
    }

    document.querySelectorAll('.add-open').forEach(button => button.addEventListener('click', function() {
        const section = this.closest('.add-person');
        const person = JSON.parse(section.dataset.person);
        employeeId = parseInt(section.id.replace('person-', ''), 10);
        byId('addModalTitle').textContent = this.dataset.name;
        show(person, person.lines.length ? [] : [{}]);
        new bootstrap.Modal(byId('addModal')).show();
    }));

    byId('add-line').addEventListener('click', () => addLine({}).querySelector('.add-name').focus());

    byId('add-load').addEventListener('click', () => {
        const unsaved = [...linesBox.children].map(read).filter(line => !line.id && (line.name || line.amount));
        show(savedNow, unsaved);
    });

    saveButton.addEventListener('click', function() {
        clearErrors();
        saveButton.disabled = true;
        const rows = [...linesBox.children];
        fetch(@json(route('payroll.additions.save', $run)), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ employee_id: employeeId, version: version, lines: rows.map(read) }),
        })
        .then(response => {
            if (response.status === 401 || response.status === 419) throw new Error('This page was open too long. Nothing was saved. Note what you typed, then reload the page.');
            if (response.status === 404) throw new Error('This payroll run no longer exists. Nothing was saved.');
            if (response.status >= 500 && response.status !== 503) throw new Error('Something went wrong and nothing was saved. Please try again.');
            return response.json();
        })
        .then(data => {
            // The page as it is now, at the same place.
            if (data.success) return window.location.reload();
            saveButton.disabled = false;
            if (data.person) return showChanged(data.message, data.person);
            let shown = false;
            Object.entries(data.errors || {}).forEach(([key, messages]) => {
                const match = key.match(/^lines\.(\d+)\./);
                const box = match && rows[match[1]] ? rows[match[1]].querySelector('.add-line-error') : null;
                if (!box) return;
                box.textContent = (box.textContent + ' ' + messages[0]).trim();
                box.classList.remove('d-none');
                shown = true;
            });
            if (!shown) showError(data.message || 'Nothing was saved. Please try again.');
        })
        .catch(error => {
            saveButton.disabled = false;
            showError(error instanceof TypeError ? 'No connection. Nothing was saved. Please try again.' : error.message);
        });
    });
});
</script>
@endpush
@endif
