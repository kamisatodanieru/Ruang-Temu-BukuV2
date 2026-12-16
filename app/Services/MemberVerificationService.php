<?php

namespace App\Services;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MemberVerificationService
{
    public function normalizeIdentityNumber(string $raw): string
    {
        $cleaned = preg_replace('/[\s-]+/', '', strtoupper(trim($raw)));

        return is_string($cleaned) ? $cleaned : '';
    }

    public function hashIdentityNumber(string $normalizedIdentity): string
    {
        $configuredKey = (string) config('library.member_verification.identity_key', '');
        $key = $configuredKey !== '' ? $configuredKey : (string) config('app.key');

        return hash_hmac('sha256', 'ktm-identity|'.$normalizedIdentity, $key);
    }

    public function maskIdentityNumber(string $normalizedIdentity): string
    {
        $length = strlen($normalizedIdentity);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        $prefixLen = $length <= 6 ? 2 : 4;
        $suffixLen = 2;
        $maskLen = max(2, $length - $prefixLen - $suffixLen);

        return substr($normalizedIdentity, 0, $prefixLen)
            .str_repeat('*', $maskLen)
            .substr($normalizedIdentity, -$suffixLen);
    }

    public function maxUploadAttempts(): int
    {
        return max(1, (int) config('library.member_verification.max_upload_attempts', 3));
    }

    /**
     * Re-encode foto KTM dengan PHP GD untuk membuang metadata EXIF/payload tersembunyi,
     * lalu simpan di disk privat (`storage/app/private/ktm/`).
     *
     * @throws ValidationException
     */
    public function uploadKtmPhoto(User $member, UploadedFile $file, ?Request $request = null): User
    {
        $maxAttempts = $this->maxUploadAttempts();

        if (! $member->isAnggota() || ! $member->isPendingVerification()) {
            throw ValidationException::withMessages([
                'ktm_photo' => 'Akun Anda tidak berada dalam status menunggu verifikasi KTM.',
            ]);
        }

        if ((int) $member->ktm_upload_attempts >= $maxAttempts) {
            throw ValidationException::withMessages([
                'ktm_photo' => "Batas maksimal unggah foto KTM ({$maxAttempts} kali) telah tercapai. Silakan hubungi Petugas perpustakaan.",
            ]);
        }

        $encodedImage = $this->reencodeKtmToSafeJpeg($file);
        $newPath = 'ktm/'.Str::uuid()->toString().'.jpg';
        Storage::disk('local')->put($newPath, $encodedImage);

        $oldPath = null;

        try {
            $updated = DB::transaction(function () use ($member, $newPath, $maxAttempts, $request, &$oldPath): User {
                $lockedMember = User::query()->with('role')->whereKey($member->id)->lockForUpdate()->firstOrFail();

                if (! $lockedMember->isAnggota() || ! $lockedMember->isPendingVerification()) {
                    throw ValidationException::withMessages([
                        'ktm_photo' => 'Akun Anda sudah diverifikasi atau tidak berstatus menunggu verifikasi.',
                    ]);
                }

                if ((int) $lockedMember->ktm_upload_attempts >= $maxAttempts) {
                    throw ValidationException::withMessages([
                        'ktm_photo' => "Batas maksimal unggah foto KTM ({$maxAttempts} kali) telah tercapai.",
                    ]);
                }

                $oldPath = $lockedMember->ktm_photo_path;

                $lockedMember->ktm_photo_path = $newPath;
                $lockedMember->ktm_uploaded_at = now();
                $lockedMember->ktm_upload_attempts = (int) $lockedMember->ktm_upload_attempts + 1;
                $lockedMember->verification_rejected_at = null;
                $lockedMember->verification_rejected_by = null;
                $lockedMember->verification_rejection_reason = null;
                $lockedMember->save();

                ActivityLogger::record(
                    action: ActivityLog::ACTION_MEMBER_KTM_UPLOADED,
                    description: "Anggota {$lockedMember->email} mengunggah foto KTM untuk verifikasi (percobaan ke-{$lockedMember->ktm_upload_attempts}).",
                    subject: $lockedMember,
                    actor: $lockedMember,
                    request: $request,
                );

                return $lockedMember;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($newPath);
            throw $e;
        }

        if ($oldPath !== null && $oldPath !== '' && $oldPath !== $newPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return $updated;
    }

    /**
     * Setujui verifikasi KTM Anggota oleh Petugas dan hapus foto KTM secara permanen.
     *
     * @throws ValidationException
     */
    public function approveMember(User $member, User $staff, ?Request $request = null): User
    {
        $pathToDelete = null;

        $verifiedUser = DB::transaction(function () use ($member, $staff, $request, &$pathToDelete): User {
            $lockedMember = User::query()->with('role')->whereKey($member->id)->lockForUpdate()->firstOrFail();

            if (! $staff->isPetugas()) {
                throw ValidationException::withMessages([
                    'verification' => 'Hanya Petugas perpustakaan yang berwenang memverifikasi anggota.',
                ]);
            }

            if (! $lockedMember->isAnggota() || ! $lockedMember->isPendingVerification()) {
                throw ValidationException::withMessages([
                    'verification' => 'Akun ini tidak berada pada status menunggu verifikasi.',
                ]);
            }

            if ($lockedMember->ktm_photo_path === null || $lockedMember->ktm_photo_path === '') {
                throw ValidationException::withMessages([
                    'verification' => 'Anggota belum mengunggah foto KTM untuk diverifikasi.',
                ]);
            }

            $pathToDelete = $lockedMember->ktm_photo_path;

            $lockedMember->status = UserStatus::Active;
            $lockedMember->member_verified_at = now();
            $lockedMember->member_verified_by = $staff->id;
            $lockedMember->ktm_photo_path = null;
            $lockedMember->verification_rejected_at = null;
            $lockedMember->verification_rejected_by = null;
            $lockedMember->verification_rejection_reason = null;
            $lockedMember->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_MEMBER_VERIFIED,
                description: "Petugas {$staff->email} menyetujui verifikasi KTM anggota {$lockedMember->email} (foto KTM dihapus).",
                subject: $lockedMember,
                actor: $staff,
                request: $request,
            );

            return $lockedMember;
        });

        if ($pathToDelete !== null && $pathToDelete !== '') {
            Storage::disk('local')->delete($pathToDelete);
        }

        return $verifiedUser;
    }

    /**
     * Tolak verifikasi KTM Anggota oleh Petugas dengan alasan wajib dan hapus foto lama.
     *
     * @throws ValidationException
     */
    public function rejectMember(User $member, User $staff, string $reason, ?Request $request = null): User
    {
        $trimmedReason = trim($reason);
        $pathToDelete = null;

        $rejectedUser = DB::transaction(function () use ($member, $staff, $trimmedReason, $request, &$pathToDelete): User {
            $lockedMember = User::query()->with('role')->whereKey($member->id)->lockForUpdate()->firstOrFail();

            if (! $staff->isPetugas()) {
                throw ValidationException::withMessages([
                    'verification' => 'Hanya Petugas perpustakaan yang berwenang menolak verifikasi anggota.',
                ]);
            }

            if (! $lockedMember->isAnggota() || ! $lockedMember->isPendingVerification()) {
                throw ValidationException::withMessages([
                    'verification' => 'Akun ini tidak berada pada status menunggu verifikasi.',
                ]);
            }

            if ($lockedMember->ktm_photo_path === null || $lockedMember->ktm_photo_path === '') {
                throw ValidationException::withMessages([
                    'verification' => 'Tidak ada foto KTM yang dapat ditolak pada akun ini.',
                ]);
            }

            $pathToDelete = $lockedMember->ktm_photo_path;

            $lockedMember->ktm_photo_path = null;
            $lockedMember->verification_rejected_at = now();
            $lockedMember->verification_rejected_by = $staff->id;
            $lockedMember->verification_rejection_reason = $trimmedReason;
            $lockedMember->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_MEMBER_VERIFICATION_REJECTED,
                description: "Petugas {$staff->email} menolak verifikasi KTM {$lockedMember->email}: {$trimmedReason}",
                subject: $lockedMember,
                actor: $staff,
                request: $request,
            );

            return $lockedMember;
        });

        if ($pathToDelete !== null && $pathToDelete !== '') {
            Storage::disk('local')->delete($pathToDelete);
        }

        return $rejectedUser;
    }

    /**
     * Bersihkan akun anggota yang belum terverifikasi melebihi batas hari dan belum memiliki transaksi.
     */
    public function pruneUnverifiedMembers(?int $days = null): int
    {
        $thresholdDays = max(1, $days ?? (int) config('library.member_verification.prune_days', 7));
        $cutoff = now()->subDays($thresholdDays);
        $connectionName = (string) config('library.member_verification.pruner_db_connection', '');
        $connection = $connectionName !== '' ? $connectionName : null;

        $staleIds = User::on($connection)
            ->whereHas('role', fn ($q) => $q->where('name', RoleName::Anggota->value))
            ->where('status', UserStatus::PendingVerification->value)
            ->whereNull('member_verified_at')
            ->where('created_at', '<=', $cutoff)
            ->doesntHave('loans')
            ->doesntHave('fines')
            ->doesntHave('payments')
            ->pluck('id');

        $deletedCount = 0;

        foreach ($staleIds as $staleId) {
            // Re-lock and re-verify invariants inside a transaction so concurrent approveMember()/uploadKtmPhoto() cannot be overwritten.
            $deletedKtmPath = DB::connection($connection)->transaction(function () use ($connection, $staleId, $cutoff): ?string {
                $lockedMember = User::on($connection)
                    ->with('role')
                    ->whereKey($staleId)
                    ->lockForUpdate()
                    ->first();

                if (
                    $lockedMember === null
                    || ! $lockedMember->isAnggota()
                    || ! $lockedMember->isPendingVerification()
                    || $lockedMember->member_verified_at !== null
                    || $lockedMember->created_at === null
                    || $lockedMember->created_at->gt($cutoff)
                    || $lockedMember->loans()->exists()
                    || $lockedMember->fines()->exists()
                    || $lockedMember->payments()->exists()
                ) {
                    return null;
                }

                $ktmPath = $lockedMember->ktm_photo_path;
                $lockedMember->delete();

                return is_string($ktmPath) ? $ktmPath : '';
            });

            if ($deletedKtmPath === null) {
                continue;
            }

            if ($deletedKtmPath !== '') {
                Storage::disk('local')->delete($deletedKtmPath);
            }

            $deletedCount++;
        }

        if ($deletedCount > 0) {
            ActivityLogger::record(
                action: ActivityLog::ACTION_MEMBER_UNVERIFIED_PRUNED,
                description: "Pembersihan otomatis menghapus {$deletedCount} akun anggota belum terverifikasi yang melewati batas {$thresholdDays} hari.",
                subject: null,
                actor: null,
            );
        }

        return $deletedCount;
    }

    /**
     * Dekode dan re-encode ulang foto KTM menjadi JPEG bersih tanpa metadata EXIF.
     *
     * @throws ValidationException
     */
    private function reencodeKtmToSafeJpeg(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                'ktm_photo' => 'File gambar KTM tidak dapat dibaca.',
            ]);
        }

        $imageInfo = @getimagesize($realPath);
        if ($imageInfo === false || ! isset($imageInfo[0], $imageInfo[1], $imageInfo[2])) {
            throw ValidationException::withMessages([
                'ktm_photo' => 'File yang diunggah bukan gambar valid.',
            ]);
        }

        [$srcWidth, $srcHeight, $imageType] = $imageInfo;
        if ($srcWidth < 200 || $srcHeight < 120 || $srcWidth > 6000 || $srcHeight > 6000) {
            throw ValidationException::withMessages([
                'ktm_photo' => 'Dimensi foto KTM harus antara 200x120 hingga 6000x6000 piksel.',
            ]);
        }

        $source = match ($imageType) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($realPath),
            IMAGETYPE_PNG => @imagecreatefrompng($realPath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($realPath) : false,
            default => false,
        };

        if ($source === false) {
            throw ValidationException::withMessages([
                'ktm_photo' => 'Format gambar KTM hanya mendukung JPG, PNG, atau WEBP yang valid.',
            ]);
        }

        $maxEdge = 1600;
        $targetWidth = $srcWidth;
        $targetHeight = $srcHeight;

        if ($srcWidth > $maxEdge || $srcHeight > $maxEdge) {
            $scale = min($maxEdge / $srcWidth, $maxEdge / $srcHeight);
            $targetWidth = max(1, (int) round($srcWidth * $scale));
            $targetHeight = max(1, (int) round($srcHeight * $scale));
        }

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($canvas === false) {
            throw new RuntimeException('Gagal menginisialisasi kanvas gambar GD.');
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        if ($white !== false) {
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $white);
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $srcWidth, $srcHeight);

        ob_start();
        $encodedOk = imagejpeg($canvas, null, 85);
        $binary = ob_get_clean();

        unset($source, $canvas);

        if (! $encodedOk || ! is_string($binary) || $binary === '') {
            throw new RuntimeException('Gagal memproses ulang gambar KTM.');
        }

        return $binary;
    }
}
