<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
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

        // Spec 023: an Excel above what the server takes never reaches the page. The answer is
        // the same page with the reason; no session is running yet at this point.
        $this->renderable(function (PostTooLargeException $e, Request $request) {
            return $request->is('payroll/*/check-excel') ? redirect($request->url() . '?too_large=1') : null;
        });
    }
}
