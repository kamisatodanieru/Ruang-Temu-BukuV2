<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class BackupAlertService
{
    /**
     * Kirim peringatan kegagalan operasi backup/verifikasi/restore/arsip secara terpusat.
     * Menggunakan Log::critical agar tidak bertabrakan dengan ekspektasi Log::error pada controller.
     *
     * @param  array<string, mixed>  $context
     */
    public function notifyFailure(string $operation, string $message, array $context = []): void
    {
        $payload = [
            'event' => 'security.continuity_failure',
            'operation' => $operation,
            'message' => $message,
            'context' => $context,
            'app_name' => (string) config('app.name', 'Ruang Temu Buku'),
            'app_env' => (string) config('app.env', 'production'),
            'timestamp' => now()->toIso8601String(),
        ];

        try {
            Log::critical("[CONTINUITY ALERT] {$operation}: {$message}", $payload);

            if ((bool) config('library.audit.siem_enabled', false)) {
                $channel = (string) config('library.audit.siem_channel', 'audit_siem');
                Log::channel($channel)->critical('continuity.failure', $payload);
            }
        } catch (Throwable) {
            // Abaikan bila logger gagal saat kondisi darurat
        }

        $alertEmail = trim((string) config('library.backup.alert_email', ''));
        if ($alertEmail !== '' && filter_var($alertEmail, FILTER_VALIDATE_EMAIL) !== false) {
            try {
                $appName = (string) config('app.name', 'Ruang Temu Buku');
                $body = implode("\n", [
                    "Peringatan Keamanan & Kesinambungan Data ({$appName})",
                    "Operasi   : {$operation}",
                    "Waktu     : {$payload['timestamp']}",
                    "Lingkungan: {$payload['app_env']}",
                    "Pesan     : {$message}",
                ]);

                Mail::raw($body, static function ($mail) use ($alertEmail, $appName, $operation): void {
                    $mail->to($alertEmail)
                        ->subject("[PERINGATAN] {$appName} — Kegagalan {$operation}");
                });
            } catch (Throwable) {
                // Jangan gagalkan proses utama bila server email tidak terjangkau
            }
        }

        $webhookUrl = trim((string) config('library.backup.alert_webhook_url', ''));
        if ($webhookUrl !== '' && $this->isAllowedWebhookUrl($webhookUrl)) {
            try {
                Http::timeout(5)->post($webhookUrl, $payload);
            } catch (Throwable) {
                // Jangan gagalkan proses utama bila webhook eksternal tidak terjangkau
            }
        }
    }

    private function isAllowedWebhookUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if ($scheme !== 'https' || $host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return true;
    }
}
