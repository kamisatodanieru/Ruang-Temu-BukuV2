<?php

use App\Http\Middleware\EnforceSessionSecurity;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO |
                Request::HEADER_X_FORWARDED_PREFIX
        );

        $middleware->validateCsrfTokens(except: [
            'midtrans/notification',
        ]);

        $middleware->web(
            prepend: [
                SecurityHeadersMiddleware::class,
            ],
            append: [
                AuthenticateSession::class,
                EnsureUserIsActive::class,
                EnforceSessionSecurity::class,
            ],
        );

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'active' => EnsureUserIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->renderable(function (AccessDeniedHttpException $e, Request $request) {
            try {
                $actor = $request->user();
                $roleName = (string) ($actor?->role?->name ?? 'guest');
                ActivityLogger::record(
                    action: ActivityLog::ACTION_ACCESS_DENIED,
                    description: "Penolakan otorisasi (403) pada {$request->method()} /{$request->path()} oleh role {$roleName}: {$e->getMessage()}",
                    subject: null,
                    actor: $actor,
                    request: $request,
                );
            } catch (Throwable) {
                // Jangan ganggu rendering 403 standar Laravel
            }

            return null;
        });
    })->create();
