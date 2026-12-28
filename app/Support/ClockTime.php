<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * How a stored clock time reads on a page: "19:00" as "7:00 PM". Display only; what is
 * stored, computed or sent to another program stays 24-hour.
 */
class ClockTime
{
    /**
     * A stored time, or a date with a time, as AM/PM. Seconds are shown only when they are
     * not zero. Any other text is returned as it is.
     */
    public static function label(?string $stored): ?string
    {
        if ($stored === null || !preg_match('/^(?:(\d{4}-\d{2}-\d{2})[ T])?([01]?\d|2[0-3]):[0-5]\d(?::([0-5]\d)(?:\.\d+)?)?(Z)?$/', $stored, $m)) {
            return $stored;
        }

        // An audit value written through a date cast is in UTC ("...Z").
        $at = Carbon::parse($stored);
        if (!empty($m[4])) {
            $at = $at->setTimezone(config('app.timezone'));
        }

        return ($m[1] !== '' ? $at->format('Y-m-d') . ' ' : '') . $at->format((int) ($m[3] ?? 0) === 0 ? 'g:i A' : 'g:i:s A');
    }
}
