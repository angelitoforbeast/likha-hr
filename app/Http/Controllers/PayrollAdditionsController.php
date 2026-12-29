<?php

namespace App\Http\Controllers;

use App\Models\FeaturePermission;
use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\PayrollAdjustmentRefused;
use App\Services\PayrollAdjustmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Additions and deductions of a draft run, entered by HR (spec 025). HR may not see the pay, so
 * neither the view nor an answer gets a payroll item or a line of the CEO: only names,
 * departments, the lines HR entered, and how many others there are.
 */
class PayrollAdditionsController extends Controller
{
    private const HELD = 'No employment status for this cutoff: the lines are kept, but not added to this payroll yet. They are added when the status is set and the CEO recomputes the payroll.';

    public function edit(Request $request, PayrollRun $run)
    {
        if ($run->isFinal()) {
            return redirect()->route('payroll.index')->with('error', "Payroll run #{$run->id} is final. Its additions and deductions cannot be changed.");
        }

        $role = $request->user()->role;
        $ready = self::ready();
        $hrAuthors = $ready ? PayrollAdjustment::hrAuthors() : [];

        // Never kept by the browser: Back must not show lines that were changed since.
        return response()->view('payroll.additions', [
            'run'          => $run,
            'ready'        => $ready,
            'people'       => $ready ? $this->people($run, $hrAuthors) : collect(),
            'names'        => $ready ? PayrollAdjustment::nameSuggestions(200, $hrAuthors) : collect(),
            'opensPayroll' => FeaturePermission::canAccessNav($role, 'nav_payroll'),
            'checksExcel'  => FeaturePermission::canCheckPayrollExcel($role),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Saves all the lines HR has for one person: {employee_id, version, lines: [{id?, name, kind, amount}]}. */
    public function save(Request $request, PayrollRun $run)
    {
        if ($run->isFinal()) {
            return response()->json(['success' => false, 'message' => 'This payroll is final. Nothing was saved.'], 403);
        }
        if (!self::ready()) {
            return response()->json(['success' => false, 'message' => PayrollAdjustment::NO_AUTHORS], 503);
        }

        $rules = PayrollAdjustmentService::rules();
        $request->validate([
            'employee_id'    => 'required|integer',
            'version'        => 'required|string',
            'lines.*.kind'   => 'required|in:add,deduct',
            'lines.*.amount' => array_merge(['bail', 'required', 'not_regex:/^\s*[+\-−]/u'], $rules['lines.*.amount']),
        ] + $rules, [
            'lines.max'                => PayrollAdjustmentService::TOO_MANY,
            'lines.*.kind.*'           => 'Pick Add or Deduct.',
            'lines.*.amount.required'  => 'Every line needs an amount.',
            'lines.*.amount.numeric'   => 'Type the amount as a number, for example 718.00.',
            'lines.*.amount.not_regex' => 'Type the amount without a plus or minus sign, and pick Add or Deduct.',
        ] + PayrollAdjustmentService::messages());

        $employeeId = (int) $request->input('employee_id');
        $wanted = collect($request->input('lines'))
            ->map(fn ($line) => PayrollAdjustmentService::line($line, ($line['kind'] === 'deduct' ? -1 : 1) * (float) $line['amount']));

        try {
            (new PayrollAdjustmentService())->save($run, ['employee_id' => $employeeId], $wanted, $request->input('version'), true);
        } catch (PayrollAdjustmentRefused $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]
                + ($e->status === 409 ? ['person' => $this->person($run, $employeeId)] : []), $e->status);
        }
        // The page opens again after a save, and says so.
        $request->session()->flash('linesSaved', $employeeId);

        return response()->json(['success' => true] + $this->person($run, $employeeId));
    }

    private static function ready(): bool
    {
        return PayrollAdjustment::ready() && PayrollAdjustment::hasAuthors();
    }

    /** The people of the run by department and name, as on the run page. */
    private function people(PayrollRun $run, array $hrAuthors): Collection
    {
        $rows = PayrollAdjustment::linesForCutoff($run->cutoff_start->format('Y-m-d'), $run->cutoff_end->format('Y-m-d'));

        return PayrollItem::with('employee.department')->where('payroll_run_id', $run->id)->get(['id', 'employee_id', 'daily_breakdown'])
            ->filter(fn (PayrollItem $item) => $item->employee !== null)
            ->sortBy(fn (PayrollItem $item) => mb_strtolower(($item->employee->department?->name ?: 'zzz_no_department') . '|' . $item->employee->display_name))
            ->map(fn (PayrollItem $item) => [
                'id'         => $item->employee_id,
                'name'       => $item->employee->display_name,
                'department' => $item->employee->department?->name,
                'state'      => self::state($item, $rows[$item->employee_id] ?? collect(), $hrAuthors),
            ])->values();
    }

    /** One person as a save answers it. */
    private function person(PayrollRun $run, int $employeeId): array
    {
        $item = PayrollItem::where('payroll_run_id', $run->id)->where('employee_id', $employeeId)->firstOrFail(['id', 'employee_id', 'daily_breakdown']);
        $rows = PayrollAdjustment::rowsFor($employeeId, $run->cutoff_start->format('Y-m-d'), $run->cutoff_end->format('Y-m-d'));

        return self::state($item, $rows, PayrollAdjustment::hrAuthors());
    }

    /**
     * What HR may know of one person's lines.
     *
     * @param Collection $rows every line of the person for the cutoff
     * @return array{lines: array<int, array{id: int, name: string, kind: string, amount: string}>, others: int, held: ?string, version: string}
     */
    private static function state(PayrollItem $item, Collection $rows, array $hrAuthors): array
    {
        $rows = $rows->filter->isLine();
        $own = PayrollAdjustment::ofHr($rows, $hrAuthors);
        $others = $rows->count() - $own->count();

        return [
            'lines'   => $own->map(fn ($row) => [
                'id'     => $row->id,
                'name'   => $row->lineName(),
                'kind'   => PayrollAdjustment::toCents($row->amount) < 0 ? 'deduct' : 'add',
                'amount' => number_format(abs(PayrollAdjustment::toCents($row->amount)) / 100, 2, '.', ''),
            ])->values()->all(),
            'others'  => $others,
            'held'    => $own->isNotEmpty() && PayrollItem::notPaidWithoutStatus($item->daily_breakdown) ? self::HELD : null,
            'version' => PayrollAdjustment::version($own, $others),
        ];
    }
}
