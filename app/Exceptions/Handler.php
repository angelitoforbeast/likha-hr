<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Spec 023: Laravel writes a failed statement with its values into the log. For the
        // payroll tables those are people's pay, so only the error and the place are written.
        $this->reportable(function (QueryException $e) {
            if (!str_contains($e->getSql(), 'payroll_')) {
                return true;
            }
            $place = collect($e->getTrace())->first(fn ($frame) => str_starts_with($frame['file'] ?? '', app_path()));
            Log::error('A payroll statement failed in the database. Its values are left out here.', [
                'sqlstate' => $e->errorInfo[0] ?? $e->getCode(), 'error' => $e->errorInfo[1] ?? null, 'sql' => $e->getSql(),
                'at' => $place ? $place['file'] . ':' . ($place['line'] ?? '?') : null,
            ]);

            return false;
        });

        // Spec 023: an Excel above what the server takes never reaches the page. The answer is
        // the same page with the reason; no session is running yet at this point.
        $this->renderable(function (PostTooLargeException $e, Request $request) {
            return $request->is('payroll/*/check-excel') ? redirect($request->url() . '?too_large=1') : null;
        });
    }
}
