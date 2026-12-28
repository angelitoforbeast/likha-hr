<?php

namespace App\Services\PayrollExcel;

use Illuminate\Support\Str;

/**
 * The kinds of line of a payslip, the same for the Excel and for the site (spec 023), and how
 * a label, a benefit or an adjustment typed by hand is given its kind.
 */
final class PayrollLines
{
    /** kind => [label, sign in the net pay, unit of its quantity] */
    public const KINDS = [
        'days'          => ['Days', 1, 'day'],
        'absences'      => ['Absences', -1, 'day'],
        'late'          => ['Late or undertime', -1, 'minute'],
        'by_hand'       => ['Half day, SIL or absence added by hand', 1, null],
        'ot'            => ['Overtime', 1, 'hour'],
        'special'       => ['Special holiday', 1, 'day'],
        'special_ot'    => ['Special holiday overtime', 1, 'hour'],
        'regular'       => ['Regular holiday', 1, 'day'],
        'regular_ot'    => ['Regular holiday overtime', 1, 'hour'],
        'rice'          => ['Rice allowance', 1, 'day'],
        'transpo'       => ['Transportation allowance', 1, 'day'],
        'allowance'     => ['Other allowance', 1, 'day'],
        'sss'           => ['SSS Premium', -1, null],
        'philhealth'    => ['PhilHealth Premium', -1, null],
        'pagibig'       => ['Pag-ibig Premium', -1, null],
        'sss_loan'      => ['SSS Loan', -1, null],
        'pagibig_loan'  => ['Pag-ibig Loan', -1, null],
        'tax'           => ['Withholding Tax', -1, null],
        'other'         => ['Other deductions', -1, null],
        'adjustment'    => ['Adjustment added by hand', 1, null],
    ];

    /** Counted in different ways by the Excel and the site, with the same pesos in the end. */
    public const WORK = ['days', 'absences', 'late', 'by_hand'];
    public const HOLIDAYS = ['special', 'special_ot', 'regular', 'regular_ot'];
    public const ALLOWANCES = ['rice', 'transpo', 'allowance'];
    public const DEDUCTIONS = ['sss', 'philhealth', 'pagibig', 'sss_loan', 'pagibig_loan', 'tax', 'other'];

    public static function label(string $kind): string
    {
        return self::KINDS[$kind][0];
    }

    public static function sign(string $kind): int
    {
        return self::KINDS[$kind][1];
    }

    /** "1 day", "12.5 days", or "" for a kind without a quantity. */
    public static function quantity(string $kind, ?float $quantity): string
    {
        $unit = self::KINDS[$kind][2];
        if ($unit === null || $quantity === null) {
            return '';
        }

        return self::number($quantity) . ' ' . $unit . (abs($quantity - 1) < 0.001 ? '' : 's');
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    public static function peso(float $amount): string
    {
        $amount = round($amount, 2);

        return ($amount < 0 ? '-₱' : '₱') . number_format(abs($amount), 2);
    }

    /** Only letters and digits, in small letters: "No. of  Mandays:" is "noofmandays". */
    public static function plain(string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower(Str::ascii($text)));
    }

    public static function ofAllowance(string $label): string
    {
        $plain = self::plain($label);

        return match (true) {
            str_contains($plain, 'rice') => 'rice',
            str_contains($plain, 'transpo') => 'transpo',
            default => 'allowance',
        };
    }

    public static function ofDeduction(string $label): string
    {
        $plain = self::plain($label);
        $loan = str_contains($plain, 'loan');

        return match (true) {
            str_contains($plain, 'sss') => $loan ? 'sss_loan' : 'sss',
            str_contains($plain, 'pagibig'), str_contains($plain, 'hdmf') => $loan ? 'pagibig_loan' : 'pagibig',
            str_contains($plain, 'philhealth') => 'philhealth',
            str_contains($plain, 'tax') => 'tax',
            default => 'other',
        };
    }

    /**
     * The line an adjustment typed by hand belongs to, from the words of its name. One that
     * speaks of several lines is its own line; one that speaks of none is another deduction
     * or allowance, by its sign.
     */
    public static function ofAdjustment(string $name, float $amount): string
    {
        $text = mb_strtolower(Str::ascii($name));
        $found = [];
        foreach (['transpo' => 'transpo', 'rice' => 'rice'] as $word => $kind) {
            if (str_contains($text, $word)) {
                $found[] = $kind;
            }
        }
        if (($deduction = self::ofDeduction($name)) !== 'other') {
            $found[] = $deduction;
        }
        if (preg_match('/\b(ot|overtime)\b/', $text)) {
            $found[] = 'ot';
        }
        if (preg_match('/\bsil\b|half ?-?day|absen|\blate\b|undertime/', $text)) {
            $found[] = 'by_hand';
        }

        return match (count($found)) {
            0 => $amount < 0 ? 'other' : 'allowance',
            1 => $found[0],
            default => 'adjustment',
        };
    }
}
