<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RoleMiddleware
{
    /**
     * Periksa apakah pengguna yang login memiliki salah satu role yang diizinkan.
     * Prinsip: deny by default.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $user->loadMissing('role');

        if (! $user->hasRole(...$roles)) {
            try {
                $roleName = (string) ($user->role?->name ?? 'unknown');
                $required = implode('/', $roles);
                ActivityLogger::record(
                    action: ActivityLog::ACTION_ACCESS_DENIED,
                    description: "Percobaan akses tidak sah ke {$request->method()} /{$request->path()} oleh role {$roleName} (dibutuhkan: {$required}).",
                    subject: null,
                    actor: $user,
                    request: $request,
                );
            } catch (Throwable) {
                // Pastikan penolakan 403 tetap berlaku walau logger gagal
            }

            abort(403, 'Akses ditolak. Anda tidak memiliki kewenangan untuk mengakses halaman ini.');
        }

        return $next($request);
    }
}
