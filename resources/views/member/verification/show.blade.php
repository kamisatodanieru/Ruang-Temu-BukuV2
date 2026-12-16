<x-app-layout title="Verifikasi KTM Anggota" header="Verifikasi Keanggotaan (KTM)">
    @php
        $attemptsUsed = (int) $member->ktm_upload_attempts;
        $attemptsLeft = max(0, $maxAttempts - $attemptsUsed);
    @endphp

    <div class="max-w-3xl space-y-6">
        <div class="rtb-card rounded-2xl p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="font-serif text-xl font-semibold text-slate-900">Status Verifikasi Keanggotaan</h2>
                    <p class="mt-1 text-sm text-slate-600">
                        Nomor Identitas / KTM: <span class="font-mono font-semibold text-slate-900">{{ $member->identity_masked ?? '-' }}</span>
                    </p>
                </div>

                @if ($member->isVerifiedMember())
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        Terverifikasi
                    </span>
                @elseif ($member->hasPendingKtmReview())
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                        Sedang Ditinjau Petugas
                    </span>
                @else
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-amber-50 text-amber-800 border border-amber-200">
                        Menunggu Unggah KTM
                    </span>
                @endif
            </div>

            @if ($member->isVerifiedMember())
                <div class="rounded-xl bg-emerald-50 border border-emerald-200 p-4 text-sm text-emerald-800">
                    Akun Anda sudah terverifikasi sejak {{ $member->member_verified_at?->format('d M Y H:i') }}. Foto KTM telah dihapus permanen demi menjaga privasi Anda.
                </div>
                <div>
                    <a href="{{ route('catalog.index') }}" class="inline-flex items-center px-4 py-2 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 transition">
                        Jelajahi Katalog Buku
                    </a>
                </div>
            @else
                @if ($member->verification_rejection_reason)
                    <div class="rounded-xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-800 space-y-1">
                        <p class="font-semibold">Unggahan Sebelumnya Ditolak</p>
                        <p>{{ $member->verification_rejection_reason }}</p>
                        <p class="text-xs text-rose-700">Foto lama telah dihapus dari server. Silakan unggah ulang foto KTM yang lebih jelas.</p>
                    </div>
                @endif

                @if ($member->hasPendingKtmReview())
                    <div class="rounded-xl bg-indigo-50 border border-indigo-200 p-4 text-sm text-indigo-800">
                        Foto KTM Anda diunggah pada {{ $member->ktm_uploaded_at?->format('d M Y H:i') }} dan sedang menunggu pemeriksaan Petugas. Setelah disetujui, file foto KTM akan otomatis dihapus permanen.
                    </div>
                @endif

                <div class="border-t border-slate-200/70 pt-4">
                    <h3 class="font-serif text-base font-semibold text-slate-900">
                        {{ $member->hasPendingKtmReview() ? 'Ganti Foto KTM' : 'Unggah Foto KTM' }}
                    </h3>
                    <p class="mt-1 text-xs text-slate-600">
                        Format yang didukung: JPG, JPEG, PNG, WEBP (maks. 2 MB, minimal 200x120 px). Sisa kesempatan unggah: <span class="font-semibold">{{ $attemptsLeft }}</span> dari {{ $maxAttempts }}.
                    </p>

                    @if ($attemptsLeft > 0)
                        <form method="POST" action="{{ route('member.verification.upload') }}" enctype="multipart/form-data" class="mt-4 space-y-4">
                            @csrf

                            <div>
                                <label for="ktm_photo" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">Berkas Foto KTM</label>
                                <input id="ktm_photo" name="ktm_photo" type="file" accept="image/jpeg,image/png,image/webp" required
                                       class="mt-1.5 block w-full text-sm text-slate-700 file:mr-4 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100">
                                @error('ktm_photo')
                                    <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <button type="submit" class="px-4 py-2.5 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition">
                                Unggah & Ajukan Verifikasi
                            </button>
                        </form>
                    @else
                        <p class="mt-3 text-sm font-medium text-rose-600">
                            Batas maksimal unggah foto KTM telah habis. Silakan datang langsung ke loket perpustakaan dengan membawa KTM fisik.
                        </p>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
