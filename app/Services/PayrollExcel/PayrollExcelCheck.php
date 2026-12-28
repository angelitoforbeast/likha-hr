<?php

namespace App\Services\PayrollExcel;

use App\Models\Employee;
use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Compares the payroll Excel with the stored items of a run (spec 023), and gives the texts of
 * the answer page. It only reads.
 *
 * Every amount the site computed goes through pay(), which gives null to a user who may not
 * open the payroll itself, so the page never receives it. The amounts of the Excel are the
 * uploader's own and are always shown.
 */
final class PayrollExcelCheck
{
    /** Below this a difference is rounding; from this on it is a difference. */
    private const ROUNDING = 1.0;

    private FixLinks $links;
    private DifferenceReasons $reasons;
    private bool $seesPay;

    /** @var Collection<int, PayrollItem> by employee id */
    private Collection $items;

    /** @var Collection<int, Employee> everyone on the site, by id */
    private Collection $employees;

    /** @var array<int, float>|null employee id => net pay as a recompute would give it now; null when it can't be recomputed */
    private ?array $fresh = null;

    /** @var array<int, array{0: string, 1: ?array}> */
    private array $needs = [];

    public function __construct(private PayrollRun $run, private PayrollWorkbook $book, User $user)
    {
        $this->links = new FixLinks($user, $run);
        $this->seesPay = $this->links->seesPay();
    }

    /**
     * @param array<string, string> $who person key => employee id, or "0" for "not on the site"
     * @return array<string, mixed> for payroll/check-excel.blade.php
     */
    public function answer(array $who = []): array
    {
        $this->reasons = new DifferenceReasons($this->run, $this->links);
        $this->items = PayrollItem::where('payroll_run_id', $this->run->id)->orderBy('id')->get()->keyBy('employee_id');
        $this->employees = Employee::with('department')->get()->keyBy('id');
        if (!$this->run->isFinal() && PayrollAdjustment::ready()) {
            $values = (new PayrollService())->calculateRun($this->run);
            $this->fresh = array_map(fn ($values) => round((float) $values['final_pay'], 2), $values);
            foreach ($this->items as $id => $item) {
                $this->recomputeTakesAway($item, SitePayslip::withoutStatus($values[$id]['daily_breakdown'] ?? null));
            }
        }

        [$matched, $asked] = $this->match($who);
        $different = $rounding = $same = [];
        $otherLines = [];
        $toPick = count(array_filter($asked, fn ($ask) => $ask['picked'] === null));
        $oneSide = 0;

        foreach ($this->items as $id => $item) {
            if (!in_array($id, $matched, true)) {
                $oneSide++;
                $this->needs[] = ["{$this->nameOf($id)} is on the site but not in the Excel." . ($this->seesPay ? ' Site ' . $this->pay((float) $item->final_pay) . '.' : ''), $this->links->adjustment($item)];
            }
        }
        foreach ($matched as $key => $id) {
            $person = $this->book->people[$key];
            $item = $id === null ? null : $this->items->get($id);
            if (!$item) {
                $oneSide++;
                $this->onlyInExcel($person, $id);
                continue;
            }
            $site = new SitePayslip($item);
            $net = self::round($person['net']) - self::round((float) $item->final_pay);
            $lines = $this->differentLines($person, $site);
            if (abs($net) >= self::ROUNDING - 0.004) {
                $different[] = $this->card($person, $site, $this->employees[$id], self::round($net), $lines);
            } elseif ($lines) {
                $otherLines[] = [$id, array_map(fn ($kind) => PayrollLines::label($kind), array_keys($lines))];
                $same[] = $this->nameOf($id);
            } elseif (abs($net) > 0.004) {
                $rounding[] = ['name' => $this->nameOf($id), 'difference' => $this->pay(abs($net))];
            } else {
                $same[] = $this->nameOf($id);
            }
            if ($this->employees[$id]->status !== 'active') {
                $this->needs[] = ["{$this->nameOf($id)} is inactive on the site but is paid in this payroll.", $this->links->employee($this->employees[$id], '', 'Open the employee')];
            }
        }
        foreach ($this->book->problems as [$key, $text]) {
            $name = fn (string $key) => isset($matched[$key]) ? $this->nameOf($matched[$key]) : $this->book->people[$key]['name'] ?? '';
            $text = $key === null ? $text : str_replace(':who', $name($key), $text);
            $this->needs[] = [preg_replace_callback('/:(p\d+):/', fn ($m) => $name($m[1]), $text), null];
        }
        foreach ($otherLines as [$id, $labels]) {
            $this->needs[] = ["{$this->nameOf($id)} has the same net pay, but these lines are not the same: " . implode(', ', $labels) . '.', $this->links->employee($this->employees[$id], '', 'Open the employee')];
        }
        $this->waiting();

        $changed = $this->changedSince();
        $otherCutoff = $this->otherCutoff();
        $excelTotal = array_sum(array_map(fn ($person) => self::round($person['net']), $this->book->people));
        $siteTotal = self::round((float) $this->items->sum(fn ($item) => (float) $item->final_pay));
        usort($different, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        sort($same, SORT_NATURAL | SORT_FLAG_CASE);

        $notSame = $toPick + $oneSide + count($different);

        return [
            'headline'    => $this->headline($notSame, count($rounding), $this->needs || $changed || $otherCutoff),
            'isSame'      => $notSame === 0,
            'made'        => $this->madeOf(count($different), $oneSide, $toPick),
            'excelTotal'  => PayrollLines::peso($excelTotal),
            'siteTotal'   => $this->pay($siteTotal),
            'difference'  => $this->pay(abs($excelTotal - $siteTotal)),
            'higher'      => $this->higher($excelTotal - $siteTotal),
            'otherCutoff' => $otherCutoff,
            'changed'     => $changed,
            'runLink'     => $this->links->run(),
            'seesPay'     => $this->seesPay,
            'asked'       => $asked,
            'different'   => $different,
            'rounding'    => $rounding,
            'needs'       => $this->needs,
            'same'        => $same,
            'skipped'     => $this->book->skipped,
        ];
    }

    /** "This Excel is for ... This payroll run is for ...", or null when it is the same cutoff. */
    public function otherCutoff(): ?string
    {
        $run = [$this->run->cutoff_start->format('Y-m-d'), $this->run->cutoff_end->format('Y-m-d')];
        if ($this->book->cutoff === $run) {
            return null;
        }
        $file = $this->book->cutoff ? 'This Excel is for ' . PayrollWorkbook::rangeText($this->book->cutoff) . '.' : 'The Excel does not say its cutoff.';

        return $file . ' This payroll run is for ' . PayrollWorkbook::rangeText($run) . '.';
    }

    /* Who is who */

    /**
     * @return array{0: array<string, ?int>, 1: array<string, array<string, mixed>>}
     *   person key => employee id (null: not on the site) for who is certain or was picked, and who is or was asked
     */
    private function match(array $who): array
    {
        $matched = $why = [];
        foreach ($this->book->people as $key => $person) {
            $fits = $this->employees->filter(fn ($employee) => NameMatcher::fits($person['name'], $employee->display_name))->keys();
            $inRun = $fits->filter(fn ($id) => $this->items->has($id));
            $fits = $inRun->isNotEmpty() ? $inRun : $fits;
            if ($fits->count() === 1) {
                $matched[$key] = $fits->first();
            } else {
                $why[$key] = $fits->isEmpty() ? 'No one on the site has this name.' : 'This name fits more than one person.';
            }
        }
        foreach (array_filter(array_count_values($matched), fn ($count) => $count > 1) as $id => $count) {
            foreach (array_keys($matched, $id, true) as $key) {
                unset($matched[$key]);
                $why[$key] = 'Two names in the Excel fit the same person.';
            }
        }

        $asked = [];
        foreach ($why as $key => $text) {
            $picked = isset($who[$key]) && ctype_digit((string) $who[$key]) ? (int) $who[$key] : null;
            if ($picked !== null && $picked !== 0 && (!$this->employees->has($picked) || in_array($picked, $matched, true))) {
                $picked = null;
            }
            if ($picked !== null) {
                $matched[$key] = $picked ?: null;
            }
            $asked[$key] = ['name' => $this->book->people[$key]['name'], 'excel' => PayrollLines::peso($this->book->people[$key]['net']), 'why' => $text, 'picked' => $picked];
        }
        foreach ($asked as $key => $ask) {
            $taken = array_diff($matched, [$matched[$key] ?? null]);
            $asked[$key]['choices'] = $this->choices($ask['name'], $taken);
        }

        return [$matched, $asked];
    }

    /** Who it could be, the nearest names first: the people of this run, then the others. */
    private function choices(string $name, array $taken): array
    {
        $groups = ['In this payroll run' => [], 'Not in this payroll run' => []];
        $free = $this->employees->reject(fn ($employee) => in_array($employee->id, $taken, true))
            ->sortByDesc(fn ($employee) => NameMatcher::nearness($name, $employee->display_name));
        foreach ($free as $employee) {
            $details = array_filter(["ID {$employee->zkteco_id}", $employee->department?->name, $employee->status === 'active' ? null : 'inactive']);
            $groups[$this->items->has($employee->id) ? 'In this payroll run' : 'Not in this payroll run'][$employee->id] = "{$employee->display_name} (" . implode(', ', $details) . ')';
        }

        return array_filter($groups);
    }

    private function onlyInExcel(array $person, ?int $id): void
    {
        $excel = 'Excel ' . PayrollLines::peso($person['net']) . '.';
        if ($id === null) {
            $this->needs[] = ["{$person['name']} is in the Excel but not on the site. {$excel}", null];

            return;
        }
        $employee = $this->employees[$id];
        $why = match (true) {
            $employee->status !== 'active' => 'The employee is inactive, and payroll leaves out inactive people.',
            isset($this->fresh[$id]) => 'The site has pay for this employee after a recompute.',
            !$employee->employeeRates()->exists() => 'The employee has no daily rate, so the site cannot compute the pay.',
            default => 'Check the daily rate and the active status of the employee.',
        };
        $this->needs[] = ["{$this->nameOf($id)} is in the Excel but not in this payroll run. {$excel} {$why}", $this->links->employee($employee, '', 'Open the employee')];
    }

    /* The lines of a person */

    /**
     * The kinds of line that differ by 1 peso or more, each with its effect on the net pay.
     * Days, absences and minutes that differ but cancel out are the same pesos counted in
     * another way, not a difference.
     *
     * @return array<string, float>
     */
    private function differentLines(array $person, SitePayslip $site): array
    {
        $effects = [];
        foreach (array_keys(PayrollLines::KINDS) as $kind) {
            $effect = self::round(PayrollLines::sign($kind) * (($person['lines'][$kind]['amount'] ?? 0) - $site->amount($kind)));
            if (abs($effect) >= self::ROUNDING) {
                $effects[$kind] = $effect;
            }
        }
        $work = array_intersect_key($effects, array_flip(PayrollLines::WORK));
        if (abs(array_sum($work)) < self::ROUNDING) {
            return array_diff_key($effects, $work);
        }
        foreach ($work as $a => $one) {
            foreach ($work as $b => $two) {
                if ($a !== $b && isset($effects[$a], $effects[$b]) && abs($one + $two) < self::ROUNDING) {
                    unset($effects[$a], $effects[$b]);
                }
            }
        }

        return $effects;
    }

    private function card(array $person, SitePayslip $site, Employee $employee, float $net, array $effects): array
    {
        $lines = [];
        $rest = $net;
        $rates = array_map(fn ($rate) => round($rate, 2), $person['rates']);
        sort($rates);
        $siteRates = $site->rates;
        sort($siteRates);
        if ($rates && $rates != $siteRates && !$site->isNotPaid()) {
            // As many paid days on both sides: the whole difference of the basic pay is the rate,
            // whatever way each side counts a half day.
            $byRate = 0.0;
            if (!isset($effects['by_hand']) && abs($this->paidDays(fn ($kind) => $person['lines'][$kind]['quantity'] ?? 0) - $this->paidDays(fn ($kind) => $site->quantity($kind))) < 0.01) {
                $byRate = array_sum(array_intersect_key($effects, array_flip(PayrollLines::WORK)));
                $effects = array_diff_key($effects, array_flip(PayrollLines::WORK));
            }
            $lines[] = [
                'label' => 'Daily rate', 'adjustments' => [],
                'difference' => $byRate ? $this->pay(abs($byRate)) : null, 'higher' => $this->paysMore($byRate),
                'excel' => ['', implode(' and ', array_map([PayrollLines::class, 'peso'], $rates))],
                'site'  => ['', $this->seesPay ? implode(' and ', array_map([PayrollLines::class, 'peso'], $siteRates)) : null],
                'reasons' => array_merge($byRate ? [['The days are the same. Only the daily rate makes it different.', null]] : [], $this->reasons->rate($person, $site, $employee)),
            ];
            $rest -= $byRate;
        }
        foreach ($effects as $kind => $effect) {
            $excel = $person['lines'][$kind] ?? ['quantity' => 0.0, 'amount' => 0.0];
            $lines[] = [
                'label'       => PayrollLines::label($kind),
                'excel'       => [PayrollLines::quantity($kind, $excel['quantity']), PayrollLines::peso($excel['amount'])],
                'site'        => [PayrollLines::quantity($kind, $site->quantity($kind)), $this->pay($site->amount($kind))],
                'difference'  => $this->pay(abs($effect)),
                'higher'      => $this->paysMore($effect),
                'adjustments' => $this->seesPay ? array_map(fn ($line) => "{$line['name']}: " . PayrollLines::peso($line['amount']), $site->adjustments[$kind] ?? []) : [],
                'reasons'     => $this->reasons->of($kind, $person, $site, $employee, array_keys($effects)),
            ];
        }
        $rest -= array_sum($effects);
        if (abs($rest) >= self::ROUNDING) {
            $lines[] = [
                'label' => 'Not explained by the lines', 'excel' => ['', ''], 'site' => ['', ''], 'adjustments' => [],
                'difference' => $this->pay(abs($rest)), 'higher' => $this->paysMore($rest),
                'reasons' => [['Compare the payslip tab with the payslip on the site. The sums in the Excel may not add up, or the deductions are more than the pay (the site never pays below zero).', null]],
            ];
        }

        return [
            'id' => $employee->id, 'name' => $employee->display_name, 'tabs' => $person['tabs'],
            'excel' => PayrollLines::peso($person['net']), 'site' => $this->pay((float) $site->item->final_pay),
            'difference' => $this->pay(abs($net)), 'higher' => $this->higher($net),
            'payslip' => $this->seesPay ? route('payroll.payslip', [$this->run, $site->item]) : null,
            'after' => $this->afterRecompute($employee->id, $person, $site->item),
            'lines' => $lines,
        ];
    }

    /** Days less absences and late minutes. @param callable(string): ?float $quantity of a kind of line */
    private function paidDays(callable $quantity): float
    {
        return $quantity('days') - $quantity('absences') - $quantity('late') / 480;
    }

    /** What a recompute of the draft would give this person, when it is something else than now. */
    private function afterRecompute(int $id, array $person, PayrollItem $item): ?string
    {
        if ($this->fresh === null || !isset($this->fresh[$id]) || abs($this->fresh[$id] - (float) $item->final_pay) < 0.005) {
            return null;
        }
        $isSame = abs($this->fresh[$id] - self::round($person['net'])) < self::ROUNDING;
        if ($this->seesPay) {
            return 'After a recompute the net pay is ' . $this->pay($this->fresh[$id]) . ($isSame ? ', the same as the Excel.' : '.');
        }

        return $isSame ? 'After a recompute it is the same as the Excel.' : 'The site has newer data for this person than this run.';
    }

    /** How many people a recompute would change; 0 for a final run. */
    private function changedSince(): int
    {
        if ($this->fresh === null) {
            return 0;
        }
        $changed = 0;
        foreach ($this->items->keys()->merge(array_keys($this->fresh))->unique() as $id) {
            $changed += abs(($this->fresh[$id] ?? -1) - (float) ($this->items->get($id)->final_pay ?? -1)) >= 0.005 ? 1 : 0;
        }

        return $changed;
    }

    /** Days the run still pays, but a recompute would not: no employment status covers them (spec 024). */
    private function recomputeTakesAway(PayrollItem $item, array $dates): void
    {
        $dates = array_values(array_diff($dates, SitePayslip::withoutStatus($item->daily_breakdown)));
        if ($dates) {
            $this->needs[] = [
                $this->nameOf($item->employee_id) . ': no employment status for ' . (count($dates) === 1 ? 'this day' : 'these days') . ': ' . DifferenceReasons::dates($dates)
                    . '. A recompute will not pay ' . (count($dates) === 1 ? 'it' : 'them') . '. Set the status first.',
                $this->links->employee($this->employees[$item->employee_id], 'employment-status', 'Open Employment Status'),
            ];
        }
    }

    /** What waits for approval inside the cutoff, for anyone. */
    private function waiting(): void
    {
        foreach ($this->reasons->waiting as $id => $requests) {
            if (!$this->employees->has($id)) {
                continue;
            }
            $days = $requests->groupBy(fn ($request) => $request->dateString());
            $list = $days->map(fn ($rows, $date) => Carbon::parse($date)->format('M j') . ' (' . $rows->map->fieldLabel()->unique()->implode(', ') . ')')->implode(', ');
            $this->needs[] = [
                "{$this->nameOf($id)}: {$days->count()} " . ($days->count() === 1 ? 'day is' : 'days are') . " waiting for approval: {$list}.",
                $this->links->approval($this->employees[$id], $days->keys()->first(), $days->keys()->last()),
            ];
        }
        foreach ($this->reasons->waitingRates as $id => $rates) {
            if ($this->employees->has($id)) {
                $this->needs[] = ["{$this->nameOf($id)}: a new daily rate from {$rates->first()->effective_date->format('M j, Y')} is waiting for approval.", $this->links->rateApproval($this->employees[$id])];
            }
        }
    }

    /* Texts */

    private function headline(int $notSame, int $rounding, bool $more): string
    {
        return match (true) {
            $notSame > 0 => $notSame === 1 ? '1 person is not the same' : "{$notSame} people are not the same",
            $more => 'Everyone has the same net pay' . ($rounding ? ', except rounding under ₱1.00' : '') . '. Read the notes below.',
            $rounding > 0 => 'Everything is the same, except rounding under ₱1.00',
            default => 'Everything is the same',
        };
    }

    /** What the number in the headline is made of, when it is more than one kind. */
    private function madeOf(int $different, int $oneSide, int $toPick): string
    {
        $parts = array_filter([
            $different ? "{$different} with another net pay" : '',
            $oneSide ? "{$oneSide} only in the Excel or only on the site" : '',
            $toPick ? "{$toPick} " . ($toPick === 1 ? 'name' : 'names') . ' to pick' : '',
        ]);

        return count($parts) > 1 || $toPick ? implode(', ', $parts) . '.' : '';
    }

    private function nameOf(int $id): string
    {
        return $this->employees->get($id)?->display_name ?? "Employee {$id}";
    }

    /** An amount the site computed, or a difference that would give it away. */
    private function pay(float $amount): ?string
    {
        return $this->seesPay ? PayrollLines::peso($amount) : null;
    }

    private function higher(float $difference): string
    {
        return !$this->seesPay || abs($difference) < 0.005 ? '' : ($difference > 0 ? 'The Excel is higher' : 'The site is higher');
    }

    /** Of one line: a smaller deduction pays more, so "higher" would mislead there. */
    private function paysMore(float $effect): string
    {
        return !$this->seesPay || abs($effect) < 0.005 ? '' : ($effect > 0 ? 'The Excel pays more' : 'The site pays more');
    }

    private static function round(float $amount): float
    {
        return round($amount, 2);
    }
}
