<?php

namespace App\Services\PayrollExcel;

use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * What the payroll Excel says (spec 023): one entry per person from the payslip tabs, with the
 * SUMMARY amount and the days of ATTENDANCE, and the sums of the Excel that do not add up.
 * Values are found by their labels. It knows nothing of the site.
 *
 * It is never stored. seal() gives it to the page encrypted, so a second look at the same
 * Excel needs no upload; unseal() takes it back from the same user for some hours.
 */
final class PayrollWorkbook
{
    private const HOURS = 12;
    private const PURPOSE = 'payroll-excel-check';
    private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /** @var array{0: string, 1: string}|null the cutoff most payslips say, as Y-m-d */
    public ?array $cutoff = null;

    /**
     * key => name, tabs, rates, lines [kind => [quantity, amount]], net, summary, days [date => [kind, times, late]]
     *
     * @var array<string, array<string, mixed>>
     */
    public array $people = [];

    /** @var array<int, array{0: ?string, 1: string}> person key and what is wrong; ":who" stands for that person, ":p3:" for the person with the key p3 */
    public array $problems = [];

    /** @var string[] tabs that were not read */
    public array $skipped = [];

    private function __construct()
    {
    }

    /** @throws ExcelRefused */
    public static function fromFile(string $path): self
    {
        $book = new self();
        $reader = new XlsxReader($path);
        $book->read($reader->tabs(), $reader->from1904);

        return $book;
    }

    /* The way through the page */

    public function seal(int $userId): string
    {
        return Crypt::encryptString(gzcompress(json_encode([
            'purpose' => self::PURPOSE, 'user' => $userId, 'at' => now()->getTimestamp(),
            'data' => ['cutoff' => $this->cutoff, 'people' => $this->people, 'problems' => $this->problems, 'skipped' => $this->skipped],
        ], JSON_THROW_ON_ERROR)));
    }

    /** @throws ExcelRefused when it was changed, is another user's, or is too old */
    public static function unseal(string $sealed, int $userId): self
    {
        try {
            $read = json_decode((string) @gzuncompress(Crypt::decryptString($sealed), 8 * 1024 * 1024), true);
        } catch (DecryptException) {
            $read = null;
        }
        if (!is_array($read) || ($read['purpose'] ?? null) !== self::PURPOSE || ($read['user'] ?? null) !== $userId
            || ($read['at'] ?? 0) < now()->subHours(self::HOURS)->getTimestamp()) {
            throw new ExcelRefused(ExcelRefused::AGAIN);
        }
        $book = new self();
        foreach ($read['data'] as $name => $value) {
            $book->{$name} = $value;
        }

        return $book;
    }

    /* Reading */

    private function read(array $tabs, bool $from1904): void
    {
        $summary = $attendance = null;
        $slips = [];
        foreach ($tabs as $tab) {
            $title = PayrollLines::plain($tab['name']);
            if ($title === 'summary') {
                $summary = $tab;
            } elseif ($title === 'attendance') {
                $attendance = $tab;
            } elseif ($title !== 'payslip' && $this->isPayslip($tab['rows'])) {
                $slips[] = $tab;
            } else {
                $this->skipped[] = $tab['name'];
            }
        }
        if (!$slips) {
            throw new ExcelRefused(ExcelRefused::NO_PAYSLIPS);
        }

        $cutoffs = [];
        $unsaved = 0;
        foreach ($slips as $tab) {
            $slip = $this->readSlip($tab);
            $unsaved += $slip['unsaved'] ? 1 : 0;
            if ($slip['cutoff']) {
                $cutoffs[$tab['name']] = $slip['cutoff'];
            }
        }
        if ($unsaved === count($slips)) {
            throw new ExcelRefused(ExcelRefused::NOT_SAVED);
        }

        $dates = $attendance ? $this->readAttendance($attendance['rows'], $from1904) : [];
        $this->setCutoff($cutoffs, $dates);
        if ($summary) {
            $this->readSummary($summary['rows']);
        } else {
            $this->problems[] = [null, 'The Excel has no SUMMARY tab, so its totals were not checked.'];
        }
    }

    /** A payslip of one person: exactly one "Name:". The old template tab has many. */
    private function isPayslip(array $rows): bool
    {
        $count = ['name' => 0, 'earnings' => 0, 'deductions' => 0, 'netpay' => 0];
        foreach ($rows as $cells) {
            foreach ($cells as [$kind, $value]) {
                $plain = $kind === 's' ? PayrollLines::plain($value) : '';
                if (isset($count[$plain])) {
                    $count[$plain]++;
                }
            }
        }

        return $count['name'] === 1 && $count['earnings'] >= 1 && $count['deductions'] >= 1 && $count['netpay'] >= 1;
    }

    /** Adds one payslip tab to its person. @return array{cutoff: ?array, unsaved: bool} */
    private function readSlip(array $tab): array
    {
        $rows = $tab['rows'];
        $name = $cutoff = null;
        $left = $right = $top = null;
        foreach ($rows as $number => $cells) {
            foreach ($cells as $column => [$kind, $value]) {
                $plain = $kind === 's' ? PayrollLines::plain($value) : '';
                if ($plain === 'name') {
                    $name = $this->textAfter($cells, $column);
                } elseif (str_contains($plain, 'payrollcutoff')) {
                    $cutoff = self::range((string) $this->textAfter($cells, $column));
                } elseif ($plain === 'earnings') {
                    [$left, $top] = [$column, $number];
                } elseif ($plain === 'deductions') {
                    $right = $column;
                }
            }
        }
        if ($name === null) {
            $this->problems[] = [null, "The payslip tab \"{$tab['name']}\" has no name, so it was not checked."];

            return ['cutoff' => $cutoff, 'unsaved' => false];
        }

        $slip = ['lines' => [], 'basic' => null, 'gross' => null, 'deducted' => null, 'net' => null, 'rate' => 0.0, 'seen' => []];
        $unsaved = [];
        $said = [];
        foreach ($rows as $number => $cells) {
            if ($number <= $top) {
                continue;
            }
            $halves = [
                [array_filter($cells, fn ($c) => $c >= $left && $c < $right, ARRAY_FILTER_USE_KEY), $left],
                [array_filter($cells, fn ($c) => $c >= $right && $c < $right + 8, ARRAY_FILTER_USE_KEY), $right],
            ];
            foreach ($halves as [$half, $first]) {
                $label = ($half[$first][0] ?? null) === 's' ? $half[$first][1] : '';
                $field = $first === $left ? $this->earningOf($label, $slip) : $this->deductionOf($label, $slip);
                if ($field === null) {
                    continue;
                }
                $slip['seen'][$field] = true;
                [$quantity, $amount, $bad] = $this->numbers(array_diff_key($half, [$first => 1]), $first === $right);
                foreach ($bad as $column => [$kind, $value]) {
                    $cell = XlsxReader::cellName($number, $column);
                    $unsaved[$field] = $kind === 'm';
                    $said[] = $kind === 'm'
                        ? "The cell {$cell} in the tab \"{$tab['name']}\" ({$label}) has no saved number. Open the Excel, press Save, and upload it again."
                        : "The cell {$cell} in the tab \"{$tab['name']}\" ({$label}) shows the error {$value}. Fix it in the Excel.";
                }
                if (in_array($field, ['basic', 'gross', 'deducted', 'net', 'rate'], true)) {
                    $slip[$field] = $amount ?? $slip[$field];
                } elseif (abs($amount ?? 0) > 0.0001 || abs($quantity ?? 0) > 0.0001) {
                    $slip['lines'][$field]['quantity'] = ($slip['lines'][$field]['quantity'] ?? 0) + ($quantity ?? 0);
                    $slip['lines'][$field]['amount'] = ($slip['lines'][$field]['amount'] ?? 0) + ($amount ?? 0);
                    $slip['labels'][$field] = rtrim($label === '' ? 'the line without a name' : $label, ': ');
                }
            }
        }

        $this->addSlip($name, $tab, $slip, $said);

        return ['cutoff' => $cutoff, 'unsaved' => ($unsaved['net'] ?? false) && ($unsaved['gross'] ?? false)];
    }

    /** The kind of line, or the total, a label of the EARNINGS half stands for; null for the rest. */
    private function earningOf(string $label, array $slip): ?string
    {
        $plain = PayrollLines::plain($label);
        $isOt = str_ends_with($plain, 'ot') || str_contains($plain, 'overtime');
        $known = match (true) {
            str_contains($plain, 'mandays') => 'days',
            str_starts_with($plain, 'absen') => 'absences',
            str_starts_with($plain, 'tardi'), str_starts_with($plain, 'late'), str_starts_with($plain, 'undertime') => 'late',
            $plain === 'basicpay' => 'basic',
            str_starts_with($plain, 'specialholiday') => $isOt ? 'special_ot' : 'special',
            str_starts_with($plain, 'regularholiday') => $isOt ? 'regular_ot' : 'regular',
            $isOt => 'ot',
            str_starts_with($plain, 'gross') => 'gross',
            $plain === 'netpay' => 'net',
            default => null,
        };
        if ($known !== null) {
            return $known;
        }

        // Between the basic pay and the gross, any other line is an allowance, also without a name.
        $between = isset($slip['seen']['basic']) && !isset($slip['seen']['gross']);

        return $between && !str_starts_with($plain, 'remarks') && $plain !== 'total' ? PayrollLines::ofAllowance($label) : null;
    }

    private function deductionOf(string $label, array $slip): ?string
    {
        $plain = PayrollLines::plain($label);
        if (str_starts_with($plain, 'dailyrate')) {
            return 'rate';
        }
        if (str_starts_with($plain, 'totaldeduction')) {
            return 'deducted';
        }

        return isset($slip['seen']['deducted']) || isset($slip['seen']['gross']) || str_starts_with($plain, 'remarks') ? null : PayrollLines::ofDeduction($label);
    }

    /**
     * The quantity and the amount of one half of a row: the numbers before and after its unit
     * ("day(s)", "minute(s)", "hour(s)", "PHP"). Without a unit, an earning with two numbers has its
     * quantity first; the numbers of a deduction are added, as the Excel's own total does.
     *
     * @return array{0: ?float, 1: ?float, 2: array<int, array>} quantity, amount, and the cells without a usable number
     */
    private function numbers(array $cells, bool $isDeduction): array
    {
        $before = $after = $bad = [];
        $unit = false;
        foreach ($cells as $column => [$kind, $value]) {
            if ($kind === 's') {
                $unit = $unit || (bool) preg_match('/day|minute|hour|php/i', $value);
            } elseif ($kind === 'n') {
                $unit ? $after[] = $value : $before[] = $value;
            } else {
                $bad[$column] = [$kind, $value];
            }
        }
        if ($unit) {
            return [$before ? array_sum($before) : null, $after ? end($after) : null, $bad];
        }

        if (!$isDeduction && count($before) > 1) {
            return [$before[0], end($before), $bad];
        }

        return [null, $before ? array_sum($before) : null, $bad];
    }

    private function addSlip(string $name, array $tab, array $slip, array $said): void
    {
        $title = $tab['name'];
        $lines = $slip['lines'];
        $amount = fn (string $kind) => (float) ($lines[$kind]['amount'] ?? 0);
        $earned = fn (array $kinds) => array_sum(array_map(fn ($kind) => PayrollLines::sign($kind) * $amount($kind), $kinds));

        $basic = $earned(PayrollLines::WORK);
        $gross = $slip['basic'] ?? $basic;
        $gross += $earned([...PayrollLines::HOLIDAYS, 'ot', ...PayrollLines::ALLOWANCES]);
        $deducted = -$earned(PayrollLines::DEDUCTIONS);
        $says = function (string $label, ?float $value, float $expected) use ($title, &$said) {
            if ($value !== null && abs($value - $expected) > 0.02) {
                $said[] = "In the tab \"{$title}\", {$label} is " . PayrollLines::peso($value) . ' but its lines add up to ' . PayrollLines::peso($expected) . '.';
            }
        };
        $says('Basic Pay', $slip['basic'], $basic);
        $says('Gross Income', $slip['gross'], $gross);
        $says('Total Deduction', $slip['deducted'], $deducted);
        $says('Net Pay', $slip['net'], ($slip['gross'] ?? $gross) - ($slip['deducted'] ?? $deducted));

        $rate = $slip['rate'];
        foreach (['days' => 1, 'absences' => 1, 'late' => 1 / 480, 'ot' => 1.25 / 8] as $kind => $share) {
            $expected = ($lines[$kind]['quantity'] ?? 0) * $rate * $share;
            if (isset($lines[$kind]) && abs($expected - $amount($kind)) > 0.02 && $amount($kind) != 0) {
                $said[] = "In the tab \"{$title}\", {$slip['labels'][$kind]} is " . PayrollLines::peso($amount($kind)) . ' but '
                    . PayrollLines::quantity($kind, $lines[$kind]['quantity']) . ' at the daily rate is ' . PayrollLines::peso($expected) . '.';
            }
        }
        foreach ($lines as $kind => $line) {
            if ($line['quantity'] > 0 && abs($line['amount']) < 0.005) {
                $said[] = "In the tab \"{$title}\", {$slip['labels'][$kind]} has " . PayrollLines::quantity($kind, $line['quantity']) . ' but pays ₱0.00.';
            }
        }
        if ($tab['hidden']) {
            $said[] = "The payslip tab \"{$title}\" is hidden in the Excel. It is counted here.";
        }

        // A second payslip of the same person (a rate that changed) is added to the first.
        $key = null;
        foreach ($this->people as $k => $person) {
            if (PayrollLines::plain($person['name']) === PayrollLines::plain($name)) {
                $key = $k;
            }
        }
        $key ??= 'p' . (count($this->people) + 1);
        $this->people[$key] ??= ['name' => $name, 'tabs' => [], 'nets' => [], 'rates' => [], 'lines' => [], 'net' => 0.0, 'summary' => null, 'days' => []];
        $person = &$this->people[$key];
        $net = $slip['net'] ?? ($slip['gross'] ?? $gross) - ($slip['deducted'] ?? $deducted);
        $person['tabs'][] = $title;
        $person['nets'][] = round($net, 2);
        $person['net'] = round($person['net'] + $net, 6);
        if ($rate > 0 && !in_array($rate, $person['rates'])) {
            $person['rates'][] = $rate;
        }
        foreach ($lines as $kind => $line) {
            $person['lines'][$kind] = [
                'quantity' => ($person['lines'][$kind]['quantity'] ?? 0) + $line['quantity'],
                'amount'   => ($person['lines'][$kind]['amount'] ?? 0) + $line['amount'],
            ];
        }
        foreach ($said as $text) {
            $this->problems[] = [$key, $text];
        }
    }

    /** The cutoff most payslips say, else the first and last date of ATTENDANCE. */
    private function setCutoff(array $cutoffs, array $dates): void
    {
        if (!$cutoffs) {
            $this->cutoff = $dates ? [min($dates), max($dates)] : null;

            return;
        }
        $count = array_count_values(array_map(fn ($c) => implode(' ', $c), $cutoffs));
        arsort($count);
        $this->cutoff = explode(' ', array_key_first($count));
        foreach ($cutoffs as $tab => $cutoff) {
            if ($cutoff !== $this->cutoff) {
                $this->problems[] = [null, "The payslip tab \"{$tab}\" says another cutoff: " . self::rangeText($cutoff) . '.'];
            }
        }
    }

    /** Puts the days of ATTENDANCE with their person. @return string[] every date found */
    private function readAttendance(array $rows, bool $from1904): array
    {
        $columns = null;
        $dates = [];
        foreach ($rows as $cells) {
            $header = $this->headerOf($cells, ['lastname', 'firstname', 'date']);
            if ($header) {
                $columns = $header;
                continue;
            }
            [$kind, $value] = $columns ? $cells[$columns['date']] ?? [null, null] : [null, null];
            if ($kind !== 'n' || $value < 20000 || $value > 80000) {
                continue;
            }
            $date = Carbon::create(1899, 12, 30, 0, 0, 0, 'UTC')->addDays((int) $value + ($from1904 ? 1462 : 0))->format('Y-m-d');
            $dates[] = $date;
            $key = $this->personNamed($cells[$columns['lastname']][1] ?? '', $cells[$columns['firstname']][1] ?? '');
            if ($key === null) {
                continue;
            }
            $times = $remark = [];
            foreach ($cells as $column => [$cellKind, $cellValue]) {
                if ($column > $columns['date'] && $cellKind === 'n' && $cellValue > 0 && $cellValue < 2) {
                    $times[] = (int) round(fmod($cellValue, 1) * 1440) % 1440;
                } elseif ($column > $columns['date'] && $cellKind === 's') {
                    $remark[] = $cellValue;
                }
            }
            $this->people[$key]['days'][$date] = self::day($times, implode(' ', $remark));
        }

        return $dates;
    }

    /** @return array{kind: string, times: string, late: ?float} */
    private static function day(array $times, string $remark): array
    {
        $text = mb_strtolower($remark);
        $half = (bool) preg_match('/half\s*-?\s*day/', $text);
        $late = null;
        if (preg_match('/late|under\s*time|early/', $text) && preg_match_all('/(\d+)\s*min/', $text, $m)) {
            $late = (float) array_sum($m[1]);
        }
        $kind = match (true) {
            $times !== [] => $half ? 'half' : 'worked',
            (bool) preg_match('/\bsil\b/', $text) => 'sil',
            str_contains($text, 'absent') => 'absent',
            (bool) preg_match('/\b(day\s*-?\s*off|rest\s*-?\s*day|rd)\b/', $text) => 'off',
            str_contains($text, 'holiday') => 'holiday',
            default => 'none',
        };
        $clock = fn (int $minutes) => date('g:i A', strtotime('2000-01-01') + $minutes * 60);

        return ['kind' => $kind, 'times' => $times ? $clock($times[0]) . (count($times) > 1 ? ' to ' . $clock(end($times)) : '') : '', 'late' => $late];
    }

    /** The SUMMARY amount of each person, and its totals. */
    private function readSummary(array $rows): void
    {
        $columns = null;
        $group = [];
        $totals = [];
        $amounts = [];
        foreach ($rows as $number => $cells) {
            $header = $this->headerOf($cells, ['lastname', 'firstname', 'salary']);
            if ($header) {
                $columns = $header;
                continue;
            }
            if (!$columns) {
                continue;
            }
            [$kind, $value] = $cells[$columns['salary']] ?? [null, null];
            $isTotal = (bool) array_filter($cells, fn ($cell) => $cell[0] === 's' && in_array(PayrollLines::plain($cell[1]), ['total', 'grandtotal', 'subtotal'], true));
            $last = (string) ($cells[$columns['lastname']][1] ?? '');
            $first = (string) ($cells[$columns['firstname']][1] ?? '');
            if (in_array($kind, ['m', 'e'], true)) {
                $this->problems[] = [null, 'The cell ' . XlsxReader::cellName($number, $columns['salary']) . ' in SUMMARY has no usable number. Open the Excel, check it, press Save, and upload it again.'];
            } elseif ($isTotal && $kind === 'n') {
                $this->checkTotal($group ?: $totals, $value);
                if ($group) {
                    $totals[] = [null, $value];
                }
                $group = [];
            } elseif ($last !== '' && $first !== '' && $kind === 'n') {
                $key = $this->personNamed($last, $first);
                $group[] = [$key ?? "{$last}, {$first}", $value];
                if ($key === null) {
                    $this->problems[] = [null, "{$last}, {$first} is in SUMMARY (" . PayrollLines::peso($value) . ') but has no payslip tab.'];
                } else {
                    $amounts[$key][] = $value;
                }
            }
        }
        foreach ($amounts as $key => $rowsOfPerson) {
            $this->addSummary($key, $rowsOfPerson);
        }
        foreach ($this->people as $key => $person) {
            if ($person['summary'] === null && $columns) {
                $this->problems[] = [$key, ':who has a payslip tab but is not in SUMMARY.'];
            }
        }
    }

    /**
     * One person's SUMMARY rows added together, against the payslip tabs added together: a person
     * with two tabs has a row for each (spec 026). A row of 0.00 counts as nothing.
     *
     * @param float[] $amounts
     */
    private function addSummary(string $key, array $amounts): void
    {
        $amount = array_sum($amounts);
        $count = count(array_filter($amounts, fn ($value) => abs($value) >= 0.005));
        $says = 'SUMMARY says ' . PayrollLines::peso($amount) . ($count > 1 ? " ({$count} rows)" : '');
        $person = &$this->people[$key];
        $person['summary'] = round($amount, 2);
        $tabs = $person['tabs'];
        if (abs($amount - $person['net']) <= 0.02 && count($tabs) === 1) {
            return;
        }
        if (count($tabs) > 1) {
            $names = '"' . implode('", "', array_slice($tabs, 0, -1)) . '" and "' . end($tabs) . '"';
            $one = $count === 1 && abs($amount - $person['net']) > 0.02 && array_filter($person['nets'], fn ($net) => abs($net - $amount) <= 0.02);
            $this->problems[] = [$key, ':who has ' . count($tabs) . " payslip tabs ({$names}), added together here." . match (true) {
                (bool) $one => ' The SUMMARY tab has only one of them.',
                abs($amount - $person['net']) <= 0.02 => '',
                default => " {$says}, the tabs together say " . PayrollLines::peso($person['net']) . '.',
            }];
        } else {
            $this->problems[] = [$key, "{$says} for :who, but the payslip tab says " . PayrollLines::peso($person['net']) . '.'];
        }
    }

    /** @param array<int, array{0: ?string, 1: float}> $parts person key or name, and amount */
    private function checkTotal(array $parts, float $total): void
    {
        $sum = array_sum(array_column($parts, 1));
        if (!$parts || abs($sum - $total) <= 0.02) {
            return;
        }
        $fits = array_values(array_filter($parts, fn ($part) => $part[0] !== null && abs($sum - $total - $part[1]) <= 0.02));
        if ($fits) {
            // Two people with the same pay: nothing says which of them is left out.
            $names = array_map(fn ($part) => isset($this->people[$part[0]]) ? ":{$part[0]}:" : $part[0], $fits);
            $this->problems[] = [null, 'A TOTAL in SUMMARY leaves out ' . (count($names) === 1 ? $names[0]
                : 'one person paid ' . PayrollLines::peso($fits[0][1]) . ': ' . implode(', ', array_slice($names, 0, -1)) . ' or ' . end($names)) . '.'];

            return;
        }
        $this->problems[] = [null, 'A TOTAL in SUMMARY says ' . PayrollLines::peso($total) . ' but its rows add up to ' . PayrollLines::peso($sum) . '.'];
    }

    /* Small helpers */

    /** @return array<string, int>|null the column of each header, when the row has all of them */
    private function headerOf(array $cells, array $names): ?array
    {
        $found = [];
        foreach ($cells as $column => [$kind, $value]) {
            $plain = $kind === 's' ? PayrollLines::plain($value) : '';
            if (in_array($plain, $names, true)) {
                $found[$plain] ??= $column;
            }
        }

        return count($found) === count($names) ? $found : null;
    }

    /** The person of the payslip tabs with this last and first name; null when none or several fit. */
    private function personNamed(mixed $last, mixed $first): ?string
    {
        $name = "{$last}, {$first}";
        $fits = array_keys(array_filter($this->people, fn ($person) => NameMatcher::fits($name, $person['name'])))
            ?: array_keys(array_filter($this->people, fn ($person) => NameMatcher::nearlyFits($name, $person['name'])));

        return count($fits) === 1 ? $fits[0] : null;
    }

    private function textAfter(array $cells, int $column): ?string
    {
        foreach ($cells as $c => [$kind, $value]) {
            if ($c > $column) {
                return $kind === 's' ? $value : null;
            }
        }

        return null;
    }

    /** "September 11, 2026 - September 25, 2026" or "Sept 11 - 25, 2026" as two dates. */
    private static function range(string $text): ?array
    {
        if (!preg_match('/([a-z]{3,9})\.?\s*(\d{1,2})(?:\s*,\s*(\d{4}))?\s*(?:-|–|—|to)\s*(?:([a-z]{3,9})\.?\s*)?(\d{1,2})\s*,?\s*(\d{4})/iu', $text, $m)) {
            return null;
        }
        $from = array_search(mb_strtolower(substr($m[1], 0, 3)), self::MONTHS, true);
        $to = $m[4] === '' ? $from : array_search(mb_strtolower(substr($m[4], 0, 3)), self::MONTHS, true);
        if ($from === false || $to === false) {
            return null;
        }
        $toYear = (int) $m[6];
        $fromYear = $m[3] !== '' ? (int) $m[3] : ($from > $to ? $toYear - 1 : $toYear);
        if (!checkdate($from + 1, (int) $m[2], $fromYear) || !checkdate($to + 1, (int) $m[5], $toYear)) {
            return null;
        }

        return [sprintf('%04d-%02d-%02d', $fromYear, $from + 1, $m[2]), sprintf('%04d-%02d-%02d', $toYear, $to + 1, $m[5])];
    }

    /** "Nov 11, 2026 to Nov 25, 2026" */
    public static function rangeText(array $range): string
    {
        return Carbon::parse($range[0])->format('M j, Y') . ' to ' . Carbon::parse($range[1])->format('M j, Y');
    }
}
