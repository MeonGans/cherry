<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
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
        $this->renderable(fn (Throwable $e, $request) => \App\Services\Stars\Access\StarsErrors::render($e, $request));

        $this->reportable(function (Throwable $e) {
            if (request()->is('stars/*')) {
                // A query exception or an HTTP client trace may contain private data.
                logger()->error('Stars request failed', ['type' => $e::class, 'line' => $e->getLine(), 'file' => basename($e->getFile())]);

                return false;
            }
        });
    }
}
