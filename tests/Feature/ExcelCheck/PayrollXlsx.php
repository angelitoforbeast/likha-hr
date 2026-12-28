<?php

namespace Tests\Feature\ExcelCheck;

use ZipArchive;

/**
 * Builds a payroll Excel in the layout HR uses, with invented people: SUMMARY (two groups),
 * ATTENDANCE, the old template "Payslip" and one payslip tab per person. Each formula has the
 * value Excel would have saved. Cells can be moved, replaced or left without a saved value.
 */
class PayrollXlsx
{
    private const DEDUCTIONS = ['sss' => 'SSS Premium', 'philhealth' => 'Phil. Health Premium', 'pagibig' => 'Pag-ibig Premium',
        'sss_loan' => 'SSS Loan', 'pagibig_loan' => 'Pagibig Loan', 'other' => 'Other Deductions', 'tax' => 'Witholding Tax'];

    public string $cutoff = 'November 11, 2026 - November 25, 2026';
    public int $moveRows = 0;
    public int $moveColumns = 0;
    public bool $savedValues = true;
    /** What the SUMMARY's grand total says, or null for the right one. */
    public ?float $total = null;

    /** @var array<int, array<string, mixed>> */
    private array $people = [];
    /** @var array<string, array<string, mixed>> tab => cell => value, put over what was built */
    private array $replaced = [];
    /** @var array<string, array<string, array>> tab => cells */
    private array $extraTabs = [];

    /**
     * @param array<string, mixed> $values rate, days, absences, late, ot, special, special_ot, regular, regular_ot,
     *   allowance [label, days, per day], deductions [key => amount], tab, summary (amount), in_summary, attendance [date => [times, remark]]
     */
    public function person(string $name, array $values = []): self
    {
        $this->people[] = $values + ['name' => $name, 'tab' => explode(',', $name)[0], 'rate' => 440.0, 'days' => 13, 'in_summary' => true];

        return $this;
    }

    public function replace(string $tab, string $cell, mixed $value): self
    {
        $this->replaced[$tab][$cell] = $value;

        return $this;
    }

    public function tab(string $name, array $cells): self
    {
        $this->extraTabs[$name] = $cells;

        return $this;
    }

    public static function netOf(array $p): float
    {
        return self::amounts($p)['net'];
    }

    public function save(?string $path = null): string
    {
        $path ??= tempnam(sys_get_temp_dir(), 'xlsx');
        $sheets = [
            'Payslip' => ['B6' => 'Name:', 'B46' => 'Name:', 'B11' => 'EARNINGS', 'G11' => 'DEDUCTIONS', 'B27' => 'Net Pay', 'E27' => 999999.99],
            'SUMMARY' => $this->summary(),
            'ATTENDANCE' => $this->attendance(),
        ];
        foreach ($this->people as $person) {
            $sheets[$person['tab']] = $this->slip($person);
        }
        $sheets = array_merge($sheets, $this->extraTabs);
        foreach ($this->replaced as $tab => $cells) {
            $sheets[$tab] = array_merge($sheets[$tab], $cells);
        }

        self::write($path, $sheets);

        return $path;
    }

    /** @param array<string, array<string, mixed>> $sheets a value is text, a number, null (no cell) or ['f' => formula, 'v' => ?value] */
    public static function write(string $path, array $sheets): void
    {
        $strings = [];
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $list = $rels = '';
        $i = 0;
        foreach ($sheets as $name => $cells) {
            $i++;
            $list .= '<sheet name="' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES) . "\" sheetId=\"{$i}\" r:id=\"rId{$i}\"/>";
            $rels .= "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$i}.xml\"/>";
            $zip->addFromString("xl/worksheets/sheet{$i}.xml", self::sheetXml($cells, $strings));
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $zip->addFromString('[Content_Types].xml', $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('xl/workbook.xml', $head . "<workbook xmlns=\"{$main}\" xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets>{$list}</sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', $head . "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">{$rels}</Relationships>");
        $items = implode('', array_map(fn ($s) => '<si><t xml:space="preserve">' . htmlspecialchars((string) $s, ENT_XML1) . '</t></si>', array_keys($strings)));
        $zip->addFromString('xl/sharedStrings.xml', $head . "<sst xmlns=\"{$main}\">{$items}</sst>");
        $zip->close();
    }

    private static function sheetXml(array $cells, array &$strings): string
    {
        $rows = [];
        foreach ($cells as $ref => $value) {
            if ($value === null) {
                continue;
            }
            preg_match('/^([A-Z]+)(\d+)$/', $ref, $m);
            $rows[(int) $m[2]][self::columnNumber($m[1])] = [$ref, $value];
        }
        ksort($rows);
        $xml = '';
        foreach ($rows as $number => $row) {
            ksort($row);
            $xml .= "<row r=\"{$number}\">";
            foreach ($row as [$ref, $value]) {
                $formula = is_array($value) ? '<f>' . htmlspecialchars($value['f'], ENT_XML1) . '</f>' : '';
                $value = is_array($value) ? $value['v'] : $value;
                if (is_string($value)) {
                    $strings[$value] ??= count($strings);
                    $xml .= "<c r=\"{$ref}\" t=\"s\">{$formula}<v>{$strings[$value]}</v></c>";
                } else {
                    $xml .= "<c r=\"{$ref}\">{$formula}" . ($value === null ? '' : '<v>' . $value . '</v>') . '</c>';
                }
            }
            $xml .= '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $xml . '</sheetData></worksheet>';
    }

    /** @return array<string, float> */
    private static function amounts(array $p): array
    {
        $rate = $p['rate'];
        $a = [
            'days' => $p['days'] * $rate, 'absences' => ($p['absences'] ?? 0) * $rate, 'late' => ($p['late'] ?? 0) * $rate / 480,
            'ot' => ($p['ot'] ?? 0) / 8 * $rate * 1.25, 'special' => ($p['special'] ?? 0) * $rate * 0.3, 'regular' => ($p['regular'] ?? 0) * $rate,
            // As in the real file: the holiday overtime formulas read an empty cell.
            'special_ot' => 0.0, 'regular_ot' => 0.0,
            'allowance' => isset($p['allowance']) ? $p['allowance'][1] * $p['allowance'][2] : 0.0,
        ];
        $a['basic'] = $a['days'] - $a['absences'] - $a['late'];
        $a['gross'] = $a['basic'] + $a['ot'] + $a['special'] + $a['regular'] + $a['allowance'];
        $a['deducted'] = array_sum($p['deductions'] ?? []);
        $a['net'] = $a['gross'] - $a['deducted'];

        return $a;
    }

    private function slip(array $p): array
    {
        $a = self::amounts($p);
        $f = fn (string $formula, float $value) => ['f' => $formula, 'v' => $this->savedValues ? $value : null];
        $cells = [
            'B2' => 'EXAMPLE TRADING', 'B6' => 'Name:', 'C6' => $p['name'], 'H6' => 'Position:', 'I6' => 'Staff',
            'B8' => 'Payroll Cutoff:', 'C8' => $p['cutoff'] ?? $this->cutoff,
            'B11' => 'EARNINGS', 'G11' => 'DEDUCTIONS',
            'B12' => 'No. of  Mandays:', 'D12' => $p['days'], 'E12' => 'day(s)', 'F12' => $f('D12*I$28', $a['days']),
            'B13' => 'Absences', 'D13' => $p['absences'] ?? null, 'E13' => 'day(s)', 'F13' => $f('D13*I$28', $a['absences']),
            'B14' => 'Tardiness/ Early Out', 'D14' => $p['late'] ?? null, 'E14' => 'minute(s)', 'F14' => $f('D14*I$28/8/60', $a['late']),
            'B15' => 'TOTAL', 'F15' => $f('F12-F13-F14', $a['basic']),
            'B17' => 'Basic Pay', 'E17' => 'PHP', 'F17' => $f('F15', $a['basic']),
            'B18' => 'Regular O.T', 'D18' => $p['ot'] ?? null, 'E18' => 'hour(s)', 'F18' => $f('D18/8*I28*1.25', $a['ot']),
            'B19' => 'Special Holiday', 'D19' => $p['special'] ?? null, 'E19' => 'day(s)', 'F19' => $f('D19*I28*30%', $a['special']),
            'B20' => 'Special Holiday O.T.', 'D20' => $p['special_ot'] ?? null, 'E20' => 'hour(s)', 'F20' => $f('130%*I32/8*1.25*D20', 0),
            'B21' => 'Regular Holiday', 'D21' => $p['regular'] ?? null, 'E21' => 'day(s)', 'F21' => $f('I28*D21', $a['regular']),
            'B22' => 'Regular Holiday O.T.', 'D22' => $p['regular_ot'] ?? null, 'E22' => 'hour(s)', 'F22' => $f('200%*(I32/8*1.3)*D22', 0),
            'B25' => 'Remarks:', 'G25' => 'Remarks:',
            'B26' => 'Gross Income', 'E26' => $f('SUM(F17:F23)', $a['gross']),
            'G26' => 'Total Deduction', 'I26' => $f('SUM(I12:J18)', $a['deducted']),
            'B27' => 'Net Pay', 'E27' => $f('E26-I26', $a['net']),
            'B28' => 'Monthly Rate :', 'E28' => 1, 'G28' => 'Daily Rate', 'I28' => $p['rate'],
            'B29' => 'Vacation Leave Balance', 'E29' => 0, 'G29' => 'Sick Leave Balance', 'I29' => 0,
        ];
        if (isset($p['allowance'])) {
            $cells += ['B23' => $p['allowance'][0], 'D23' => $p['allowance'][1], 'E23' => 'day(s)', 'F23' => $f($p['allowance'][2] . '*D23', $a['allowance'])];
        }
        $row = 12;
        foreach (self::DEDUCTIONS as $key => $label) {
            $cells["G{$row}"] = $label;
            $cells["I{$row}"] = $p['deductions'][$key] ?? null;
            $row++;
        }

        return $this->moved($cells);
    }

    private function moved(array $cells): array
    {
        $moved = [];
        foreach ($cells as $ref => $value) {
            preg_match('/^([A-Z])(\d+)$/', $ref, $m);
            $moved[chr(ord($m[1]) + $this->moveColumns) . ($m[2] + $this->moveRows)] = $value;
        }

        return $moved;
    }

    private function summary(): array
    {
        $cells = [];
        $row = 1;
        $total = 0.0;
        $people = array_values(array_filter($this->people, fn ($p) => $p['in_summary']));
        foreach (array_chunk($people, max(1, (int) ceil(count($people) / 2))) as $group) {
            $cells += ["A{$row}" => 'Last Name', "B{$row}" => 'First Name', "C{$row}" => 'Position', "D{$row}" => 'Salary', "E{$row}" => 'Bank'];
            $subtotal = 0.0;
            foreach ($group as $p) {
                $row++;
                [$last, $first] = array_pad(array_map('trim', explode(',', $p['name'], 2)), 2, '');
                $amount = $p['summary'] ?? self::netOf($p);
                $cells += ["A{$row}" => $last, "B{$row}" => $first, "C{$row}" => 'Staff', "D{$row}" => ['f' => "'{$p['tab']}'!E27", 'v' => $amount]];
                $subtotal += ($p['left_out'] ?? false) ? 0 : $amount;
            }
            $row++;
            $cells += ["A{$row}" => 'TOTAL', "D{$row}" => ['f' => 'SUM(D2:D3)', 'v' => $subtotal]];
            $total += $subtotal;
            $row += 2;
        }
        $row += 2;

        return $cells + ["C{$row}" => 'TOTAL', "D{$row}" => ['f' => 'SUM(D4,D8)', 'v' => $this->total ?? $total]];
    }

    private function attendance(): array
    {
        $cells = [];
        $row = 0;
        foreach ($this->people as $p) {
            $row++;
            foreach (['A' => 'LAST NAME', 'B' => 'FIRST NAME', 'C' => 'DATE', 'D' => 'TIME IN - AM', 'E' => 'TIME OUT - AM', 'F' => 'TIME IN - PM', 'G' => 'TIME OUT - PM', 'H' => 'REMARKS'] as $column => $text) {
                $cells[$column . $row] = $text;
            }
            [$last, $first] = array_pad(array_map('trim', explode(',', $p['name'], 2)), 2, '');
            foreach ($p['attendance'] ?? [] as $date => [$times, $remark]) {
                $row++;
                $cells += ["A{$row}" => $last, "B{$row}" => $first, "C{$row}" => self::serial($date), "H{$row}" => $remark];
                foreach (array_values($times) as $i => $time) {
                    [$hour, $minute] = explode(':', $time);
                    $cells[chr(ord('D') + $i) . $row] = ($hour * 60 + $minute) / 1440;
                }
            }
        }

        return $cells;
    }

    private static function serial(string $date): int
    {
        return (int) round(strtotime($date . ' UTC') / 86400) + 25569;
    }

    private static function columnNumber(string $letters): int
    {
        return array_reduce(str_split($letters), fn ($n, $c) => $n * 26 + ord($c) - 64, 0);
    }
}
