<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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
    }

    /**
     * Render an exception into an HTTP response.
     */
    public function render($request, Throwable $e)
    {
        // 1. Check if the request is for our API endpoints
        if ($request->is('api/*')) {

            // 1a. Exceptions that already carry the right HTTP status render themselves.
            // Without this, EVERY api/* failure came back as 500: a FormRequest could not
            // report 422, an unauthenticated call could not report 401, and a missing
            // model could not report 404.
            if ($e instanceof ValidationException
                || $e instanceof AuthenticationException
                || $e instanceof AuthorizationException
                || $e instanceof ModelNotFoundException
                || $e instanceof HttpExceptionInterface) {
                return parent::render($request, $e);
            }

            // 2. Base CDC response format
            $response = [
                'status' => false,
                'message' => config('app.debug')
                    ? $e->getMessage()
                    : 'An unexpected server error occurred.',
            ];

            // 3. Enterprise Security: Append exact file and line only in local development
            if (config('app.debug')) {
                $response['file'] = $e->getFile();
                $response['line'] = $e->getLine();
                // If you want the full stack trace, you could also add:
                // $response['trace'] = $e->getTrace();
            }

            // 4. Return the standard CDC format with a 500 Internal Server Error
            return response()->json($response, 500);
        }

        // Let Laravel handle standard web routing errors normally if it's not an API request
        return parent::render($request, $e);
    }
}
