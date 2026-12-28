{{-- Undo of one save: the employee page's own "remove" of the row that was added. --}}
<form method="POST" action="{{ $one['undo'] }}" class="d-inline">
    @csrf @method('DELETE')
    <input type="hidden" name="back_to" value="missing-status">
    <button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="Undo, {{ $one['name'] }}">Undo</button>
</form>
<a href="{{ route('employees.edit', $id) }}" class="small">Open employee</a>