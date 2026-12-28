<?php

namespace App\Services\PayrollExcel;

use Illuminate\Support\Str;

/**
 * Whether a name in the Excel ("Dela Cruz, Juan Miguel B.") is a name on the site ("Juan Dela
 * Cruz"), which has no middle name (spec 023). Money hangs on it, so only a certain match
 * counts: the rest is asked.
 */
final class NameMatcher
{
    private const SUFFIXES = ['jr', 'sr', 'ii', 'iii', 'iv'];

    /**
     * The same words; or every word of the one is in the other, with the whole last name and
     * a first name among them.
     */
    public static function fits(string $excel, string $site): bool
    {
        [$last, $first] = self::split($excel);
        $a = array_merge($last, $first);
        [$siteLast, $siteFirst] = self::split($site);
        $b = array_merge($siteLast, $siteFirst);
        if (!$a || !$b) {
            return false;
        }
        if (self::sameSet($a, $b)) {
            return true;
        }
        $oneInTheOther = !array_diff($b, $a) || !array_diff($a, $b);

        return $oneInTheOther && $last && !array_diff($last, $b) && array_intersect($first, $b);
    }

    /** The same last name and a first name in common: enough only between the tabs of one Excel. */
    public static function nearlyFits(string $one, string $other): bool
    {
        [$last, $first] = self::split($one);
        [$otherLast, $otherFirst] = self::split($other);

        return $last && self::sameSet($last, $otherLast) && array_intersect($first, $otherFirst);
    }

    /** How near two names are, 0 to 100, to list the likely people first. */
    public static function nearness(string $excel, string $site): float
    {
        [$last, $first] = self::split($excel);
        $words = array_merge($last, $first);
        [$siteLast, $siteFirst] = self::split($site);
        $other = array_merge($siteLast, $siteFirst);
        sort($words);
        sort($other);
        similar_text(implode(' ', $words), implode(' ', $other), $percent);

        return $percent + 40 * count(array_intersect($last, $other)) + 40 * count(array_intersect($first, $other));
    }

    /** @return array{0: string[], 1: string[]} the words before the comma (the last name) and the other words */
    private static function split(string $name): array
    {
        [$last, $first] = str_contains($name, ',') ? explode(',', $name, 2) : ['', $name];

        return [self::words($last), self::words($first)];
    }

    /** @return string[] without initials, suffixes and accents */
    private static function words(string $text): array
    {
        $words = preg_split('/[^a-z]+/', mb_strtolower(Str::ascii(str_replace(["'", '’'], '', $text))), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter($words, fn ($word) => strlen($word) > 1 && !in_array($word, self::SUFFIXES, true)));
    }

    private static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
