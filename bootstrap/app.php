<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Render (and most hosts) put a TLS proxy in front of the app; trust it so
        // HTTPS detection and per-visitor rate limits see the real client.
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [\App\Http\Middleware\SecurityHeaders::class]);

        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
        ]);

        // Xendit cannot send a CSRF token; the webhook checks its callback token instead.
        $middleware->validateCsrfTokens(except: ['webhooks/xendit']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
