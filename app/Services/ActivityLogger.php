<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ActivityLogger
{
    public static function record(
        string $action,
        ?string $description = null,
        ?Model $subject = null,
        ?User $actor = null,
        ?Request $request = null,
    ): ActivityLog {
        $request ??= request();
        $actorId = $actor?->id ?? Auth::id();

        $sanitizedAction = self::sanitizeText($action, 100) ?? Str::limit(trim($action), 100, '');
        $sanitizedDescription = self::sanitizeText($description);
        $userAgent = self::sanitizeText($request?->userAgent(), 495);

        $entry = ActivityLog::query()->create([
            'user_id' => $actorId,
            'action' => $sanitizedAction,
            'subject_type' => $subject !== null ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'description' => $sanitizedDescription,
            'ip_address' => $request?->ip(),
            'user_agent' => $userAgent,
            'created_at' => now(),
        ]);

        self::forwardToSiem($entry);

        return $entry;
    }

    private static function forwardToSiem(ActivityLog $entry): void
    {
        if (! (bool) config('library.audit.siem_enabled', false)) {
            return;
        }

        try {
            $channel = (string) config('library.audit.siem_channel', 'audit_siem');

            Log::channel($channel)->info('audit.event', [
                'id' => $entry->id,
                'timestamp' => $entry->created_at?->toIso8601String() ?? now()->toIso8601String(),
                'action' => $entry->action,
                'user_id' => $entry->user_id,
                'subject_type' => $entry->subject_type,
                'subject_id' => $entry->subject_id,
                'description' => $entry->description,
                'ip_address' => $entry->ip_address,
                'user_agent' => $entry->user_agent,
                'app_env' => config('app.env'),
            ]);
        } catch (Throwable) {
            // Jangan gagalkan alur bisnis utama jika channel SIEM sementara tidak tersedia
        }
    }

    private static function sanitizeText(?string $value, ?int $maxLength = null): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        $trimmed = trim($cleaned ?? '');

        if ($trimmed === '') {
            return null;
        }

        return $maxLength !== null ? Str::limit($trimmed, $maxLength, '...') : $trimmed;
    }
}
