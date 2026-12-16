<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * Hanya Admin yang berhak mengelola daftar akun pengguna.
     */
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    /**
     * Pengguna hanya dapat melihat profilnya sendiri, kecuali Admin dan Petugas pelayanan.
     */
    public function view(User $actor, User $target): bool
    {
        return $actor->isAdmin() || $actor->isPetugas() || $actor->id === $target->id;
    }

    /**
     * Hanya Admin yang dapat membuat akun Petugas atau Admin baru.
     */
    public function create(User $actor): bool
    {
        return $actor->isAdmin();
    }

    /**
     * Pengguna hanya dapat mengubah profil miliknya sendiri.
     */
    public function updateProfile(User $actor, User $target): bool
    {
        return $actor->id === $target->id;
    }

    /**
     * Hanya Admin yang dapat mengaktifkan/menonaktifkan akun,
     * dan Admin dilarang menonaktifkan akunnya sendiri (mencegah self-lockout).
     */
    public function toggleStatus(User $actor, User $target): bool
    {
        return $actor->isAdmin() && $actor->id !== $target->id;
    }

    /**
     * Hanya Admin yang dapat mengubah role pengguna lain, bukan dirinya sendiri.
     */
    public function changeRole(User $actor, User $target): bool
    {
        return $actor->isAdmin() && $actor->id !== $target->id;
    }

    /**
     * Hanya Admin yang dapat meninjau akses akun pengguna lain (tidak boleh self-certification).
     */
    public function reviewAccess(User $actor, User $target): bool
    {
        return $actor->isAdmin() && $actor->id !== $target->id;
    }

    /**
     * Hanya Admin yang dapat mereset 2FA akun pengguna lain dalam keadaan darurat.
     */
    public function resetTwoFactor(User $actor, User $target): bool
    {
        return $actor->isAdmin() && $actor->id !== $target->id;
    }

    /**
     * Hanya Admin yang dapat menerbitkan ulang atau membatalkan undangan akun yang masih berstatus invited.
     */
    public function manageInvitation(User $actor, User $target): bool
    {
        return $actor->isAdmin() && $actor->id !== $target->id && $target->isInvited();
    }

    /**
     * Segregation of Duties pemulihan sandi out-of-band:
     * - Petugas berwenang menerbitkan tautan pemulihan khusus Anggota.
     * - Admin berwenang menerbitkan tautan pemulihan khusus Petugas.
     * - Akun Admin dipulihkan melalui CLI break-glass server.
     */
    public function issuePasswordRecovery(User $actor, User $target): bool
    {
        if ($actor->id === $target->id || ! $target->canAuthenticate()) {
            return false;
        }

        if ($actor->isPetugas()) {
            return $target->isAnggota();
        }

        if ($actor->isAdmin()) {
            return $target->isPetugas();
        }

        return false;
    }

    /**
     * Hanya Petugas yang berwenang memverifikasi atau menolak pendaftaran KTM Anggota.
     */
    public function verifyMember(User $actor, User $target): bool
    {
        return $actor->isPetugas() && $target->isAnggota();
    }

    /**
     * Hanya Petugas yang berwenang melihat foto KTM privat milik Anggota menunggu verifikasi.
     */
    public function viewKtmPhoto(User $actor, User $target): bool
    {
        return $actor->isPetugas() && $target->isAnggota();
    }
}
