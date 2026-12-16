<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use Throwable;

class WebAuthnService
{
    private const ALLOWED_FORMATS = [
        'android-key',
        'android-safetynet',
        'apple',
        'fido-u2f',
        'none',
        'packed',
        'tpm',
    ];

    private const ALLOWED_TRANSPORTS = [
        'internal',
        'hybrid',
        'usb',
        'nfc',
        'ble',
    ];

    private const SESSION_REGISTRATION_KEY = 'webauthn.registration_challenge';

    private const SESSION_AUTHENTICATION_KEY = 'webauthn.authentication_challenge';

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        $trimmed = trim($encoded);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9_-]+$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'credential' => 'Format data kriptografi WebAuthn tidak valid.',
            ]);
        }

        $padded = strtr($trimmed, '-_', '+/').str_repeat('=', (4 - (strlen($trimmed) % 4)) % 4);
        $decoded = base64_decode($padded, true);

        if (! is_string($decoded)) {
            throw ValidationException::withMessages([
                'credential' => 'Gagal mendekode data WebAuthn.',
            ]);
        }

        return $decoded;
    }

    public function resolveRpId(Request $request): string
    {
        $configured = trim((string) config('webauthn.rp_id', ''));
        if ($configured !== '') {
            return strtolower($configured);
        }

        $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
        if (is_string($appHost) && $appHost !== '') {
            return strtolower(trim($appHost, '[]'));
        }

        $requestHost = strtolower(trim($request->getHost(), '[]'));

        return $requestHost !== '' ? $requestHost : 'localhost';
    }

    /**
     * @return list<string>
     */
    public function resolveExpectedOrigins(Request $request): array
    {
        $rpId = $this->resolveRpId($request);
        $origins = [];

        $appOrigin = $this->extractOriginFromUrl((string) config('app.url', ''));
        if ($appOrigin !== null) {
            $origins[] = $appOrigin;
        }

        if ($rpId === 'localhost') {
            $origins[] = 'http://localhost';
            $origins[] = 'https://localhost';

            $reqOrigin = $this->extractOriginFromUrl($request->getSchemeAndHttpHost());
            if ($reqOrigin !== null && parse_url($reqOrigin, PHP_URL_HOST) === 'localhost') {
                $origins[] = $reqOrigin;
            }
        } elseif (trim((string) config('webauthn.rp_id', '')) !== '') {
            $reqOrigin = $this->extractOriginFromUrl($request->getSchemeAndHttpHost());
            if ($reqOrigin !== null && str_starts_with($reqOrigin, 'https://')) {
                $reqHost = strtolower((string) parse_url($reqOrigin, PHP_URL_HOST));
                if ($reqHost === $rpId || str_ends_with($reqHost, '.'.$rpId)) {
                    $origins[] = $reqOrigin;
                }
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * @return array<string, mixed>
     */
    public function createRegistrationOptions(User $user, Request $request): array
    {
        $rpId = $this->resolveRpId($request);
        $server = $this->makeServer($rpId);

        $existingBinaryIds = $user->webAuthnCredentials()
            ->pluck('credential_id')
            ->map(function (string $encodedId): ?ByteBuffer {
                try {
                    return new ByteBuffer(self::base64UrlDecode($encodedId));
                } catch (Throwable) {
                    return null;
                }
            })
            ->filter()
            ->values()
            ->all();

        $timeoutSeconds = max(15, intdiv((int) config('webauthn.timeout_ms', 60000), 1000));
        $userVerification = $this->normalizedUserVerification();

        // Menggunakan userHandle acak stabil berbasis HMAC agar tidak mengekspos email/ID mentah di authenticator
        $userHandle = hash_hmac('sha256', 'webauthn-user:'.$user->id, (string) config('app.key'), true);

        $createArgs = $server->getCreateArgs(
            userId: $userHandle,
            userName: $user->email,
            userDisplayName: $user->name,
            timeout: $timeoutSeconds,
            requireResidentKey: 'preferred',
            requireUserVerification: $userVerification,
            crossPlatformAttachment: null,
            excludeCredentialIds: $existingBinaryIds,
        );

        $challengeBinary = $server->getChallenge()->getBinaryString();
        $ttl = max(30, (int) config('webauthn.challenge_ttl', 120));

        $request->session()->put(self::SESSION_REGISTRATION_KEY, [
            'challenge' => self::base64UrlEncode($challengeBinary),
            'nonce' => bin2hex(random_bytes(16)),
            'user_id' => $user->id,
            'rp_id' => $rpId,
            'expires_at' => now()->addSeconds($ttl)->getTimestamp(),
        ]);

        return json_decode((string) json_encode($createArgs, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyAndStoreRegistration(
        User $user,
        Request $request,
        array $payload,
        string $deviceName,
    ): WebAuthnCredential {
        $challengeState = $request->session()->pull(self::SESSION_REGISTRATION_KEY);

        if (! is_array($challengeState)) {
            throw ValidationException::withMessages([
                'credential' => 'Sesi pendaftaran biometrik tidak ditemukan atau sudah kedaluwarsa. Silakan ulangi.',
            ]);
        }

        if (
            (int) ($challengeState['user_id'] ?? 0) !== $user->id
            || (int) ($challengeState['expires_at'] ?? 0) < now()->getTimestamp()
            || ! $this->claimChallengeAtomically('reg', $request, $user->id, $challengeState)
        ) {
            throw ValidationException::withMessages([
                'credential' => 'Batas waktu pendaftaran biometrik telah habis. Silakan muat ulang.',
            ]);
        }

        $rpId = (string) ($challengeState['rp_id'] ?? $this->resolveRpId($request));
        $challengeBinary = self::base64UrlDecode((string) ($challengeState['challenge'] ?? ''));

        $clientDataJson = self::base64UrlDecode((string) ($payload['clientDataJSON'] ?? ''));
        $attestationObject = self::base64UrlDecode((string) ($payload['attestationObject'] ?? ''));

        $this->assertAllowedClientOrigin($clientDataJson, $request);

        $server = $this->makeServer($rpId);
        $requireUv = $this->normalizedUserVerification() === 'required';

        try {
            $data = $server->processCreate(
                clientDataJSON: $clientDataJson,
                attestationObject: $attestationObject,
                challenge: $challengeBinary,
                requireUserVerification: $requireUv,
                requireUserPresent: true,
                failIfRootMismatch: false,
                requireCtsProfileMatch: false,
            );
        } catch (WebAuthnException $e) {
            throw ValidationException::withMessages([
                'credential' => 'Verifikasi perangkat biometrik gagal. Pastikan Anda menyetujui autentikasi pada domain yang benar.',
            ]);
        }

        $credentialBinary = (string) $data->credentialId;
        $credentialEncoded = self::base64UrlEncode($credentialBinary);
        $credentialHash = hash('sha256', $credentialBinary);

        if (WebAuthnCredential::query()->where('credential_id_hash', $credentialHash)->exists()) {
            throw ValidationException::withMessages([
                'credential' => 'Perangkat atau passkey ini sudah terdaftar sebelumnya.',
            ]);
        }

        $aaguidHex = is_string($data->AAGUID ?? null) && strlen($data->AAGUID) === 16
            ? $this->formatAaguid($data->AAGUID)
            : null;

        $credential = new WebAuthnCredential([
            'name' => trim($deviceName),
        ]);
        $credential->user_id = $user->id;
        $credential->credential_id = $credentialEncoded;
        $credential->credential_id_hash = $credentialHash;
        $credential->public_key_pem = (string) $data->credentialPublicKey;
        $credential->sign_count = max(0, (int) ($data->signatureCounter ?? 0));
        $credential->transports = $this->normalizeTransports($payload['transports'] ?? []);
        $credential->aaguid = $aaguidHex;
        $credential->save();

        return $credential;
    }

    /**
     * @return array<string, mixed>
     */
    public function createAuthenticationOptions(User $user, Request $request): array
    {
        $credentials = $user->webAuthnCredentials()->get();

        if ($credentials->isEmpty()) {
            throw ValidationException::withMessages([
                'credential' => 'Akun ini belum memiliki perangkat biometrik terdaftar.',
            ]);
        }

        $rpId = $this->resolveRpId($request);
        $server = $this->makeServer($rpId);

        $credentialIds = $credentials->map(function (WebAuthnCredential $cred): ByteBuffer {
            return new ByteBuffer(self::base64UrlDecode($cred->credential_id));
        })->all();

        $timeoutSeconds = max(15, intdiv((int) config('webauthn.timeout_ms', 60000), 1000));
        $userVerification = $this->normalizedUserVerification();

        $getArgs = $server->getGetArgs(
            credentialIds: $credentialIds,
            timeout: $timeoutSeconds,
            allowUsb: true,
            allowNfc: true,
            allowBle: true,
            allowHybrid: true,
            allowInternal: true,
            requireUserVerification: $userVerification,
        );

        // Gunakan transports tersimpan per kredensial jika tersedia
        $transportsByEncodedId = $credentials->mapWithKeys(
            static fn (WebAuthnCredential $cred): array => [$cred->credential_id => $cred->transports]
        )->all();

        $encoded = json_decode((string) json_encode($getArgs, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        if (isset($encoded['publicKey']['allowCredentials']) && is_array($encoded['publicKey']['allowCredentials'])) {
            foreach ($encoded['publicKey']['allowCredentials'] as $index => $item) {
                $id = (string) ($item['id'] ?? '');
                $storedTransports = $transportsByEncodedId[$id] ?? null;
                if (is_array($storedTransports) && count($storedTransports) > 0) {
                    $encoded['publicKey']['allowCredentials'][$index]['transports'] = $storedTransports;
                }
            }
        }

        $challengeBinary = $server->getChallenge()->getBinaryString();
        $ttl = max(30, (int) config('webauthn.challenge_ttl', 120));

        $request->session()->put(self::SESSION_AUTHENTICATION_KEY, [
            'challenge' => self::base64UrlEncode($challengeBinary),
            'nonce' => bin2hex(random_bytes(16)),
            'user_id' => $user->id,
            'rp_id' => $rpId,
            'expires_at' => now()->addSeconds($ttl)->getTimestamp(),
        ]);

        return $encoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyAuthentication(User $user, Request $request, array $payload): WebAuthnCredential
    {
        $challengeState = $request->session()->pull(self::SESSION_AUTHENTICATION_KEY);

        if (! is_array($challengeState)) {
            throw ValidationException::withMessages([
                'credential' => 'Tantangan autentikasi tidak ditemukan atau sudah kedaluwarsa. Silakan coba lagi.',
            ]);
        }

        if (
            (int) ($challengeState['user_id'] ?? 0) !== $user->id
            || (int) ($challengeState['expires_at'] ?? 0) < now()->getTimestamp()
            || ! $this->claimChallengeAtomically('auth', $request, $user->id, $challengeState)
        ) {
            throw ValidationException::withMessages([
                'credential' => 'Batas waktu verifikasi biometrik telah berakhir. Silakan ulangi.',
            ]);
        }

        $rpId = (string) ($challengeState['rp_id'] ?? $this->resolveRpId($request));
        $challengeBinary = self::base64UrlDecode((string) ($challengeState['challenge'] ?? ''));

        $rawIdBinary = self::base64UrlDecode((string) ($payload['rawId'] ?? $payload['id'] ?? ''));
        $credentialHash = hash('sha256', $rawIdBinary);

        $credential = WebAuthnCredential::query()
            ->where('user_id', $user->id)
            ->where('credential_id_hash', $credentialHash)
            ->first();

        if ($credential === null) {
            throw ValidationException::withMessages([
                'credential' => 'Perangkat biometrik tidak dikenali untuk akun ini.',
            ]);
        }

        $clientDataJson = self::base64UrlDecode((string) ($payload['clientDataJSON'] ?? ''));
        $authenticatorData = self::base64UrlDecode((string) ($payload['authenticatorData'] ?? ''));
        $signature = self::base64UrlDecode((string) ($payload['signature'] ?? ''));

        $this->assertAllowedClientOrigin($clientDataJson, $request);

        $server = $this->makeServer($rpId);
        $requireUv = $this->normalizedUserVerification() === 'required';

        try {
            $server->processGet(
                clientDataJSON: $clientDataJson,
                authenticatorData: $authenticatorData,
                signature: $signature,
                credentialPublicKey: $credential->public_key_pem,
                challenge: $challengeBinary,
                prevSignatureCnt: null,
                requireUserVerification: $requireUv,
                requireUserPresent: true,
            );
        } catch (WebAuthnException) {
            throw ValidationException::withMessages([
                'credential' => 'Tanda tangan biometrik tidak valid atau verifikasi dibatalkan.',
            ]);
        }

        $newSignCount = max(0, (int) ($server->getSignatureCounter() ?? 0));

        /** @var array{status: string, credential?: WebAuthnCredential, prev?: int, name?: string} $outcome */
        $outcome = DB::transaction(function () use ($user, $credentialHash, $newSignCount): array {
            $locked = WebAuthnCredential::query()
                ->where('user_id', $user->id)
                ->where('credential_id_hash', $credentialHash)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return ['status' => 'missing'];
            }

            $prevSignCount = max(0, (int) $locked->sign_count);

            // W3C WebAuthn §7.2: jika salah satu counter > 0, nilai baru wajib meningkat ketat
            if (($prevSignCount > 0 || $newSignCount > 0) && $newSignCount <= $prevSignCount) {
                return [
                    'status' => 'anomaly',
                    'prev' => $prevSignCount,
                    'name' => $locked->name,
                ];
            }

            $locked->sign_count = $newSignCount;
            $locked->last_used_at = now();
            $locked->save();

            return [
                'status' => 'ok',
                'credential' => $locked,
            ];
        });

        if ($outcome['status'] === 'missing') {
            throw ValidationException::withMessages([
                'credential' => 'Perangkat biometrik tidak dikenali untuk akun ini.',
            ]);
        }

        if ($outcome['status'] === 'anomaly') {
            $prevSignCount = (int) ($outcome['prev'] ?? 0);
            $deviceName = (string) ($outcome['name'] ?? $credential->name);

            ActivityLogger::record(
                action: ActivityLog::ACTION_2FA_SIGN_COUNT_ANOMALY,
                description: "Anomali sign_count WebAuthn pada akun {$user->email} (perangkat: {$deviceName}; lama={$prevSignCount}, baru={$newSignCount}).",
                subject: $user,
                actor: $user,
                request: $request,
            );

            throw ValidationException::withMessages([
                'credential' => 'Anomali keamanan perangkat terdeteksi (signature counter tidak valid). Gunakan perangkat lain atau kode pemulihan.',
            ]);
        }

        /** @var WebAuthnCredential $verifiedCredential */
        $verifiedCredential = $outcome['credential'];

        return $verifiedCredential;
    }

    private function makeServer(string $rpId): WebAuthn
    {
        $rpName = (string) config('webauthn.rp_name', config('app.name', 'Ruang Temu Buku'));

        return new WebAuthn($rpName, $rpId, self::ALLOWED_FORMATS, true);
    }

    private function normalizedUserVerification(): string
    {
        $configured = strtolower((string) config('webauthn.user_verification', 'required'));

        return in_array($configured, ['required', 'preferred', 'discouraged'], true)
            ? $configured
            : 'required';
    }

    private function assertAllowedClientOrigin(string $clientDataJson, Request $request): void
    {
        $decoded = json_decode($clientDataJson, true);
        if (! is_array($decoded) || ! is_string($decoded['challenge'] ?? null) || trim($decoded['challenge']) === '') {
            throw ValidationException::withMessages([
                'credential' => 'Format data klien WebAuthn tidak valid.',
            ]);
        }

        $origin = is_string($decoded['origin'] ?? null)
            ? $this->extractOriginFromUrl($decoded['origin'])
            : null;

        $allowedOrigins = $this->resolveExpectedOrigins($request);

        if ($origin === null || ! in_array($origin, $allowedOrigins, true)) {
            throw ValidationException::withMessages([
                'credential' => 'Origin permintaan WebAuthn tidak cocok dengan domain resmi aplikasi.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $challengeState
     */
    private function claimChallengeAtomically(string $scope, Request $request, int $userId, array $challengeState): bool
    {
        $nonce = $challengeState['nonce'] ?? null;
        $challenge = $challengeState['challenge'] ?? null;
        if (! is_string($nonce) || $nonce === '' || ! is_string($challenge) || $challenge === '') {
            return false;
        }

        $ttl = max(30, ((int) ($challengeState['expires_at'] ?? 0)) - now()->getTimestamp() + 30);
        $sessionId = $request->hasSession() ? $request->session()->getId() : '';
        $cacheKey = "rtb_webauthn_consumed:{$scope}:".hash('sha256', $sessionId.'|'.$userId.'|'.$nonce.'|'.$challenge);

        return Cache::add($cacheKey, 1, $ttl);
    }

    private function extractOriginFromUrl(string $url): ?string
    {
        $parsed = parse_url(trim($url));
        if (! is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = isset($parsed['port']) ? (int) $parsed['port'] : null;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $portSuffix = ($port !== null && $port !== $defaultPort) ? ':'.$port : '';

        return "{$scheme}://{$host}{$portSuffix}";
    }

    /**
     * @return list<string>
     */
    private function normalizeTransports(mixed $rawTransports): array
    {
        if (! is_array($rawTransports)) {
            return [];
        }

        $filtered = [];
        foreach ($rawTransports as $item) {
            if (is_string($item) && in_array($item, self::ALLOWED_TRANSPORTS, true)) {
                $filtered[] = $item;
            }
        }

        return array_values(array_unique($filtered));
    }

    private function formatAaguid(string $binary): string
    {
        $hex = bin2hex($binary);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
