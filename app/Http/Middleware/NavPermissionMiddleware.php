<?php

namespace App\Http\Middleware;

use App\Models\FeaturePermission;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class NavPermissionMiddleware
{
    /** Lets the user in when the role has any of the features, e.g. feature:nav_payroll,payroll_create. */
    public function handle(Request $request, Closure $next, string ...$featureKeys): Response
    {
        $user = Auth::user();
        if (!$user) {
            return redirect()->route('login');
        }

        // CEO always allowed (override)
        if ($user->role === 'ceo') {
            return $next($request);
        }

        if (!FeaturePermission::canAccessAny($user->role, ...$featureKeys)) {
            abort(403, 'You do not have access to this page.');
        }

        return $next($request);
    }
}
