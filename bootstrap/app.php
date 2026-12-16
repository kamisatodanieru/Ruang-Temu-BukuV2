<?php

use App\Http\Middleware\ConditionalThrottleRequests;
use App\Http\Middleware\EnforceSessionSecurity;
use App\Http\Middleware\EnsureMemberIsVerified;
use App\Http\Middleware\EnsurePrivilegedTwoFactor;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\ValidateCsrfToken as AppValidateCsrfToken;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as BaseValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->validateCsrfTokens(except: [
            'midtrans/notification',
        ]);

        $middleware->prepend(SecurityHeadersMiddleware::class);

        $middleware->web(
            replace: [
                BaseValidateCsrfToken::class => AppValidateCsrfToken::class,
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
            'member.verified' => EnsureMemberIsVerified::class,
            'two_factor.enrolled' => EnsurePrivilegedTwoFactor::class,
            'throttle' => ConditionalThrottleRequests::class,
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

        $exceptions->map(
            MethodNotAllowedHttpException::class,
            static fn (): NotFoundHttpException => new NotFoundHttpException,
        );
    })->create();
