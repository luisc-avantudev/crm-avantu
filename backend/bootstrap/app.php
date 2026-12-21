<?php

use App\Domain\Tenancy\Http\Middleware\AllowCustomDomainOrigins;
use App\Domain\Tenancy\Http\Middleware\ResolveTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // auth -> tenant -> throttle (the tenant rate limit needs the tenant).
        $middleware->appendToPriorityList(AuthenticatesRequests::class, ResolveTenant::class);
        // Companies' own domains are CORS origins too, once verified (before HandleCors).
        $middleware->prepend(AllowCustomDomainOrigins::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
