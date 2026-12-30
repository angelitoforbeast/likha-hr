<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The payroll cost feed is read by a machine, not a signed-in user: the caller sends the shared
 * key in X-PAYROLL-COST-KEY, and only there (never the query or the body). No key configured
 * means the feed is off. A refusal is an empty 401 that says nothing about why, as for the staff
 * schedule feed, so a caller cannot tell a wrong key from a closed feed.
 */
class PayrollCostFeedKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.payroll_cost_feed.key');
        $given = $request->header('X-PAYROLL-COST-KEY');

        if ($expected === '' || !is_string($given) || !hash_equals($expected, $given)) {
            return response('', 401);
        }

        return $next($request);
    }
}
