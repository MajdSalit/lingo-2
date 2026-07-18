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
            
            // 2. Enterprise Security: Only show real internal errors in local development.
            // In production, give a generic safe message to prevent information leakage.
            $message = config('app.debug') 
                ? $e->getMessage() 
                : 'An unexpected server error occurred.';

            // 3. Return the standard CDC format with a 500 Internal Server Error status code
            return response()->json([
                'status' => false,
                'message' => $message,
            ], 500);
        }

        // Let Laravel handle standard web routing errors normally if it's not an API request
        return parent::render($request, $e);
    }
}