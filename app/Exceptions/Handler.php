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
            if (request()->is('stars/*', 'stars-test/*')) {
                // A query exception or an HTTP client trace may contain private data.
                $cause = $e->getPrevious() ?? $e;
                $failure = null;
                if ($cause instanceof \ErrorException && str_starts_with($cause->getMessage(), 'file_put_contents(')) {
                    $failure = match (true) {
                        str_ends_with($cause->getMessage(), 'Permission denied') => 'permission_denied',
                        str_ends_with($cause->getMessage(), 'No such file or directory') => 'missing_directory',
                        str_ends_with($cause->getMessage(), 'Read-only file system') => 'read_only',
                        str_contains($cause->getMessage(), 'No space left on device') => 'no_space',
                        str_contains($cause->getMessage(), 'Disk quota exceeded') => 'quota',
                        default => 'write_failed',
                    };
                }
                logger()->error('Stars request failed', [
                    'write_failure' => $failure,
                    'request_id' => \App\Services\Stars\Access\StarsErrors::requestId(request()),
                    'route' => request()->route()?->getName(),
                    'type' => $e::class, 'cause' => $cause::class,
                    'line' => $cause->getLine(), 'file' => basename($cause->getFile()),
                ]);

                return false;
            }
        });
    }
}
