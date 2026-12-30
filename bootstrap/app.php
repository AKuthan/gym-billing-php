<?php

declare(strict_types=1);

use App\Exceptions\DomainException;
use App\Support\ApiExceptionRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->throttleApi();

        // There is no login page to send guests to; an unauthenticated request is always a 401.
        $middleware->redirectGuestsTo(fn (): ?string => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Business rule violations are expected answers (409/401), not errors to log.
        $exceptions->dontReport(DomainException::class);

        // This is an API-only application: every error is rendered as JSON in one format.
        $exceptions->render(
            fn (Throwable $exception) => (new ApiExceptionRenderer)->render($exception, (bool) config('app.debug')),
        );
    })
    ->create();
