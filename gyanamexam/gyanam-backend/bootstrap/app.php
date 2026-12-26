<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Ensure CORS headers are applied to all API routes
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        $middleware->alias([
            'portal'  => \App\Http\Middleware\EnsurePortalUser::class,
            'student' => \App\Http\Middleware\EnsureStudent::class,
        ]);

        // Prevent auth:sanctum from throwing Route [login] not defined on API requests without Accept: application/json
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : (\Illuminate\Support\Facades\Route::has('login') ? route('login') : null));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always return JSON (e.g. 401 Unauthenticated) for API routes even without Accept: application/json
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, \Throwable $e) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
