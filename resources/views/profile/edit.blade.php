<x-app-layout title="Profil" header="Profil Saya">
    @vite(['resources/js/webauthn.js'])

    <div class="max-w-3xl space-y-6">
        <div class="rtb-card rounded-2xl p-6 sm:p-7">
            <h2 class="font-serif text-lg font-semibold text-slate-900 mb-1">Informasi Akun</h2>
            <p class="text-xs text-slate-500 mb-6">Perbarui nama, email, atau kata sandi akun Anda.</p>

            <form method="POST" action="{{ route('profile.update') }}" class="space-y-5" novalidate>
                @csrf
                @method('PUT')

                <div>
                    <label for="name" class="block text-sm font-medium text-slate-700">Nama Lengkap</label>
                    <input id="name" name="name" type="text" value="{{ old('name', $user->name) }}" required
                           class="mt-1.5 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 text-sm shadow-sm {{ $errors->has('name') ? 'border-rose-500' : 'border-slate-300' }}">
                    @error('name')
                        <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="email" class="block text-sm font-medium text-slate-700">Alamat Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email', $user->email) }}" required
                           class="mt-1.5 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 text-sm shadow-sm {{ $errors->has('email') ? 'border-rose-500' : 'border-slate-300' }}">
                    @error('email')
                        <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="pt-5 border-t border-slate-200">
                    <h3 class="font-serif text-base font-semibold text-slate-800 mb-1">Ubah Kata Sandi</h3>
                    <p class="text-xs text-slate-500 mb-4">Isi kata sandi saat ini jika Anda mengubah email atau kata sandi.</p>

                    <div class="space-y-4">
                        <div>
                            <label for="current_password" class="block text-sm font-medium text-slate-700">Kata Sandi Saat Ini</label>
                            <div class="relative mt-1.5">
                                <input id="current_password" name="current_password" type="password" autocomplete="current-password"
                                       class="block w-full rounded-xl border bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm shadow-sm {{ $errors->has('current_password') ? 'border-rose-500' : 'border-slate-300' }}">
                                <x-password-toggle target="current_password" />
                            </div>
                            @error('current_password')
                                <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password" class="block text-sm font-medium text-slate-700">Kata Sandi Baru</label>
                            <div class="relative mt-1.5">
                                <input id="password" name="password" type="password" minlength="15" maxlength="64" autocomplete="new-password"
                                       class="block w-full rounded-xl border bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm shadow-sm {{ $errors->has('password') ? 'border-rose-500' : 'border-slate-300' }}">
                                <x-password-toggle target="password" />
                            </div>
                            <p class="mt-1 text-xs text-slate-500">15 sampai 64 karakter.</p>
                            @error('password')
                                <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password_confirmation" class="block text-sm font-medium text-slate-700">Konfirmasi Kata Sandi Baru</label>
                            <div class="relative mt-1.5">
                                <input id="password_confirmation" name="password_confirmation" type="password" minlength="15" maxlength="64" autocomplete="new-password"
                                       class="block w-full rounded-xl border border-slate-300 bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm shadow-sm">
                                <x-password-toggle target="password_confirmation" />
                            </div>
                        </div>
                    </div>
                </div>

                <div class="pt-2">
                    <button type="submit" class="inline-flex justify-center py-2.5 px-5 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition">
                        Simpan Perubahan
                    </button>
                </div>
            </form>
        </div>

        {{-- Kartu Keamanan 2FA Biometrik (WebAuthn / Passkey) --}}
        <section id="keamanan-2fa" class="rtb-card rounded-2xl p-6 sm:p-7 space-y-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <h2 class="font-serif text-lg font-semibold text-slate-900">Autentikasi Dua Faktor (2FA Biometrik)</h2>
                        @if ($user->hasTwoFactorEnabled())
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                Aktif ({{ $credentials->count() }} perangkat)
                            </span>
                        @else
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200">
                                Belum Aktif
                            </span>
                        @endif
                    </div>
                    <p class="mt-1 text-xs text-slate-500">
                        Lindungi akun dengan sidik jari, Face ID, Windows Hello (wajah/sidik jari/PIN), atau Passkey HP Anda.
                    </p>
                </div>
            </div>

            @if ($requiresTwoFactorSetup)
                <div role="alert" class="rounded-xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-800 leading-relaxed">
                    <strong class="font-semibold">Wajib untuk {{ ucfirst((string) $user->role?->name) }}:</strong>
                    Akses menu operasional dikunci sementara hingga Anda mendaftarkan minimal 1 perangkat biometrik di bawah ini.
                </div>
            @endif

            @error('two_factor')
                <div role="alert" class="rounded-xl bg-rose-50 border border-rose-200 p-3.5 text-xs font-medium text-rose-800">
                    {{ $message }}
                </div>
            @enderror

            @if (session('two_factor_recovery_codes'))
                @php
                    $freshRecoveryCodes = session('two_factor_recovery_codes');
                @endphp
                <div class="rounded-2xl bg-amber-50 border border-amber-200 p-5 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="font-serif text-sm font-semibold text-amber-900">Kode Pemulihan Sekali Pakai (Simpan Sekarang!)</h3>
                            <p class="text-xs text-amber-800 mt-0.5">
                                Kode ini hanya ditampilkan satu kali. Gunakan salah satunya jika perangkat biometrik tidak tersedia.
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <button type="button" data-copy-recovery-codes
                                    class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-white text-amber-900 border border-amber-300 hover:bg-amber-100 transition">
                                Salin Semua
                            </button>
                            <button type="button" data-download-recovery-codes
                                    class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-amber-900 text-white hover:bg-amber-950 transition">
                                Unduh .txt
                            </button>
                        </div>
                    </div>

                    <div id="recovery-codes-list" class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                        @foreach ($freshRecoveryCodes as $code)
                            <div data-recovery-code class="px-3 py-2 rounded-lg bg-white border border-amber-200 font-mono text-xs font-semibold text-center text-slate-900 tracking-wider">
                                {{ $code }}
                            </div>
                        @endforeach
                    </div>
                    <p id="recovery-codes-feedback" class="hidden text-xs font-medium text-emerald-700"></p>
                </div>
            @endif

            {{-- Daftar Perangkat Biometrik Terdaftar --}}
            <div class="space-y-2.5">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-600">Perangkat Terdaftar</h3>
                @forelse ($credentials as $cred)
                    @php
                        $cannotDeleteLast = $isPrivilegedTwoFactorRequired && $credentials->count() <= 1;
                    @endphp
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50/50 px-4 py-3">
                        <div class="min-w-0">
                            <div class="text-sm font-semibold text-slate-900">{{ $cred->name }}</div>
                            <div class="mt-0.5 text-[11px] text-slate-500 font-mono">
                                Terdaftar {{ $cred->created_at?->format('d M Y H:i') }}
                                &bull;
                                @if ($cred->last_used_at)
                                    Terakhir dipakai {{ $cred->last_used_at->format('d M Y H:i') }}
                                @else
                                    Belum pernah dipakai login
                                @endif
                            </div>
                        </div>

                        @if ($cannotDeleteLast)
                            <button type="button" disabled
                                    title="Tambahkan perangkat biometrik baru terlebih dahulu sebelum menghapus perangkat terakhir."
                                    class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-100 text-slate-400 border border-slate-200 cursor-not-allowed">
                                Hapus (Wajib Min. 1)
                            </button>
                        @else
                            <form method="POST" action="{{ route('profile.two-factor.webauthn.destroy', $cred) }}"
                                  data-confirm="Hapus perangkat biometrik '{{ $cred->name }}' dari akun Anda?">
                                @csrf
                                @method('DELETE')
                                <button type="submit"
                                        class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-rose-50 text-rose-700 hover:bg-rose-100 border border-rose-200 transition">
                                    Hapus
                                </button>
                            </form>
                        @endif
                    </div>
                @empty
                    <div class="rounded-xl border border-dashed border-slate-300 p-4 text-xs text-slate-500">
                        Belum ada perangkat biometrik atau passkey yang terdaftar.
                    </div>
                @endforelse
            </div>

            {{-- Form Pendaftaran Perangkat Baru --}}
            <form data-webauthn-register-form
                  data-options-url="{{ route('profile.two-factor.webauthn.options') }}"
                  data-store-url="{{ route('profile.two-factor.webauthn.store') }}"
                  class="pt-4 border-t border-slate-200 space-y-3" novalidate>
                <div>
                    <label for="webauthn_device_name" class="block text-sm font-medium text-slate-700">Tambah Perangkat Biometrik / Passkey</label>
                    <p class="mt-0.5 text-xs text-slate-500">
                        Disarankan mendaftarkan minimal 2 perangkat (mis. Laptop Windows Hello + HP) sebagai cadangan.
                        @if (! $passwordConfirmedRecently)
                            Anda akan diminta konfirmasi kata sandi terlebih dahulu.
                        @endif
                    </p>
                </div>

                <div id="webauthn-register-status" role="alert" class="hidden rounded-xl border p-3.5 text-xs font-medium"></div>

                <div class="flex flex-col sm:flex-row gap-2.5">
                    <input id="webauthn_device_name" name="device_name" type="text" maxlength="100"
                           placeholder="Contoh: Laptop Windows Hello / HP Android"
                           class="flex-1 rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 py-2.5 text-sm shadow-sm">
                    <button type="submit"
                            class="inline-flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 shadow-sm whitespace-nowrap transition">
                        Daftarkan Perangkat Biometrik
                    </button>
                </div>
            </form>

            {{-- Manajemen Recovery Codes --}}
            @if ($user->hasTwoFactorEnabled())
                <div class="pt-4 border-t border-slate-200 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p class="text-sm font-medium text-slate-800">Kode Pemulihan Cadangan</p>
                        <p class="text-xs text-slate-500">
                            Sisa kode aktif yang belum digunakan:
                            <strong class="font-mono {{ $unusedRecoveryCodesCount <= 2 ? 'text-rose-600' : 'text-slate-800' }}">{{ $unusedRecoveryCodesCount }}</strong> kode.
                        </p>
                    </div>
                    <form method="POST" action="{{ route('profile.two-factor.recovery-codes.regenerate') }}"
                          data-confirm="Buat ulang 8 kode pemulihan baru? Seluruh kode pemulihan sebelumnya akan langsung dibatalkan.">
                        @csrf
                        <button type="submit"
                                class="px-3.5 py-2 rounded-xl text-xs font-semibold bg-slate-100 text-slate-700 hover:bg-slate-200 border border-slate-300 transition">
                            Buat Ulang Kode Pemulihan
                        </button>
                    </form>
                </div>
            @endif
        </section>
    </div>
</x-app-layout>
