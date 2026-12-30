<?php

namespace App\Http\Controllers;

use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * Read-only feed of the payroll cost of each department per cutoff, for the owner's profit page
 * (spec 028). Department totals only: the database adds the items up, so no person's pay, name,
 * id or count is ever read here or leaves through it.
 */
class PayrollCostFeedController extends Controller
{
    public const MAX_DAYS = 100;

    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to'   => ['required', 'date_format:Y-m-d'],
        ]);
        $validator->after(function ($v) use ($request) {
            // Compared only once both are dates: an after_or_equal rule would fail on from[]=...
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $days = (int) Carbon::parse($request->query('from'))->diffInDays(Carbon::parse($request->query('to')), false) + 1;
            if ($days < 1) {
                $v->errors()->add('to', 'The end is before the start.');
            } elseif ($days > self::MAX_DAYS) {
                $v->errors()->add('to', 'The range is at most ' . self::MAX_DAYS . ' days.');
            }
        });
        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid dates.', 'errors' => $validator->errors()], 422);
        }

        $from = $request->query('from');
        $to   = $request->query('to');

        // Every cutoff, not only those in the range: one in the range may overlap one outside it.
        $cutoffs = PayrollRun::query()->get(['id', 'cutoff_start', 'cutoff_end', 'status'])
            ->groupBy(fn (PayrollRun $run) => $run->cutoff_start->format('Y-m-d') . '|' . $run->cutoff_end->format('Y-m-d'))
            ->map(fn (Collection $runs) => $this->cutoff($runs))
            ->sortBy([['cutoff_end', 'asc'], ['cutoff_start', 'asc']])
            ->values();

        $asked = $cutoffs->filter(fn (array $c) => $c['cutoff_end'] >= $from && $c['cutoff_end'] <= $to);
        $departments = $this->departments($asked->pluck('run_id')->all());

        return response()->json([
            'cutoffs' => $asked->map(function (array $cutoff) use ($cutoffs, $departments) {
                if ($cutoffs->contains(fn (array $other) => $this->overlaps($cutoff, $other))) {
                    $cutoff['overlaps'] = true;
                }
                $rows = $departments->get($cutoff['run_id'], collect());

                return $cutoff + [
                    'departments' => $rows->map(fn (array $row) => [
                        'name'   => $row['name'],
                        'amount' => $this->money($row['cents']),
                    ])->all(),
                    'total' => $this->money($rows->sum('cents')),
                ];
            })->values()->all(),
        ]);
    }

    /**
     * The one run that counts for a cutoff, of all runs with the same dates: the newest final
     * one, else the newest draft. Several final ones are marked, as only one of them is counted.
     */
    protected function cutoff(Collection $runs): array
    {
        $finals = $runs->filter(fn (PayrollRun $run) => $run->isFinal());
        $run = ($finals->isNotEmpty() ? $finals : $runs)->sortByDesc('id')->first();

        $cutoff = [
            'cutoff_start' => $run->cutoff_start->format('Y-m-d'),
            'cutoff_end'   => $run->cutoff_end->format('Y-m-d'),
            'status'       => $run->isFinal() ? 'final' : 'draft',
            'run_id'       => $run->id,
        ];

        return $finals->count() > 1 ? $cutoff + ['duplicates' => true] : $cutoff;
    }

    /** Whether two cutoffs with different dates share at least one day. */
    protected function overlaps(array $a, array $b): bool
    {
        return $a['run_id'] !== $b['run_id']
            && $a['cutoff_start'] <= $b['cutoff_end'] && $b['cutoff_start'] <= $a['cutoff_end'];
    }

    /**
     * The sum of final_pay per run and present department, by department name, those without a
     * department last. An item is never dropped: what has no department is summed under null.
     *
     * @param  int[]  $runIds
     * @return Collection<int, Collection<int, array{name: ?string, cents: int}>>
     */
    protected function departments(array $runIds): Collection
    {
        return PayrollItem::query()->toBase()
            ->leftJoin('employees', 'employees.id', '=', 'payroll_items.employee_id')
            ->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
            ->whereIn('payroll_items.payroll_run_id', $runIds)
            ->groupBy('payroll_items.payroll_run_id', 'departments.id', 'departments.name')
            ->selectRaw('payroll_items.payroll_run_id as run_id, departments.name as name, SUM(payroll_items.final_pay) as amount')
            ->get()
            ->sortBy(fn ($row) => [$row->name === null ? 1 : 0, mb_strtolower((string) $row->name)])
            ->groupBy('run_id')
            ->map(fn (Collection $rows) => $rows->map(fn ($row) => [
                'name'  => $row->name,
                'cents' => PayrollAdjustment::toCents($row->amount),
            ])->values());
    }

    protected function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
