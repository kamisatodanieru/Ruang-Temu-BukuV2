<x-guest-layout title="Verifikasi Dua Faktor">
    @vite(['resources/js/webauthn.js'])

    @php
        $initialTab = ($errors->has('recovery_code') || old('tab') === 'recovery') ? 'recovery' : 'biometric';
    @endphp

    <div data-2fa-challenge-root data-initial-tab="{{ $initialTab }}">
        <div class="mb-6 text-center">
            <div class="mx-auto mb-3 w-11 h-11 rounded-2xl bg-indigo-50 border border-indigo-200 text-indigo-700 flex items-center justify-center">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 008 11a4 4 0 118 0c0 1.017-.07 2.019-.203 3m-2.118 6.844A21.88 21.88 0 0015.171 17m3.839 1.132c.645-2.266.99-4.659.99-7.132A8 8 0 008 4.07M3 15.364c.64-1.319 1-2.8 1-4.364 0-1.457.39-2.823 1.07-4" />
                </svg>
            </div>
            <h2 class="font-serif text-xl font-semibold text-slate-900">Verifikasi Dua Faktor</h2>
            <p class="mt-1 text-xs text-slate-500">
                Konfirmasi identitas untuk <span class="font-mono font-semibold text-slate-700">{{ $maskedEmail }}</span>
            </p>
        </div>

        <div class="grid grid-cols-2 gap-1 p-1 rounded-xl bg-slate-100 border border-slate-200 mb-5" role="tablist">
            <button type="button" role="tab" data-2fa-tab="biometric" aria-selected="{{ $initialTab === 'biometric' ? 'true' : 'false' }}"
                    class="py-2 px-3 rounded-lg text-xs font-semibold transition">
                Biometrik / Passkey
            </button>
            <button type="button" role="tab" data-2fa-tab="recovery" aria-selected="{{ $initialTab === 'recovery' ? 'true' : 'false' }}"
                    class="py-2 px-3 rounded-lg text-xs font-semibold transition">
                Kode Pemulihan
            </button>
        </div>

        <div data-2fa-panel="biometric" class="space-y-4">
            <div class="rounded-xl bg-slate-50 border border-slate-200 p-4 text-xs text-slate-600 leading-relaxed space-y-1.5">
                <p class="font-semibold text-slate-800">
                    {{ $deviceCount }} perangkat biometrik terdaftar pada akun ini.
                </p>
                <p>
                    Gunakan sidik jari, Face ID, Windows Hello (wajah/sidik jari/PIN), atau pilih opsi
                    <strong>Gunakan ponsel/tablet</strong> untuk memindai QR Code dari HP Anda.
                </p>
            </div>

            <div id="webauthn-challenge-status" role="alert" class="hidden rounded-xl border p-3.5 text-xs font-medium"></div>

            <button type="button"
                    data-webauthn-verify-btn
                    data-options-url="{{ route('two-factor.webauthn.options') }}"
                    data-verify-url="{{ route('two-factor.webauthn.verify') }}"
                    class="w-full flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl shadow-sm text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                </svg>
                <span>Verifikasi dengan Biometrik</span>
            </button>
        </div>

        <div data-2fa-panel="recovery" class="hidden space-y-4">
            <div class="rounded-xl bg-amber-50 border border-amber-200 p-3.5 text-xs text-amber-800">
                Masukkan salah satu kode pemulihan 8 karakter (<span class="font-mono font-semibold">XXXX-XXXX</span>) jika perangkat biometrik Anda tidak tersedia. Setiap kode hanya berlaku satu kali.
            </div>

            @if (! $hasRecoveryCodes)
                <div class="rounded-xl bg-rose-50 border border-rose-200 p-3.5 text-xs text-rose-800">
                    Seluruh kode pemulihan Anda sudah habis terpakai. Hubungi Admin perpustakaan untuk melakukan Reset 2FA.
                </div>
            @endif

            <form method="POST" action="{{ route('two-factor.recovery') }}" class="space-y-4" novalidate>
                @csrf
                <div>
                    <label for="recovery_code" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">Kode Pemulihan</label>
                    <input id="recovery_code" name="recovery_code" type="text" required autocomplete="one-time-code"
                           placeholder="ABCD-EFGH"
                           class="mt-1.5 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 text-sm font-mono uppercase tracking-widest shadow-sm {{ $errors->has('recovery_code') ? 'border-rose-500' : 'border-slate-300' }}">
                    @error('recovery_code')
                        <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <button type="submit" class="w-full flex justify-center py-2.5 px-4 rounded-xl shadow-sm text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 transition">
                    Masuk dengan Kode Pemulihan
                </button>
            </form>
        </div>

        <form method="POST" action="{{ route('two-factor.cancel') }}" class="mt-6 pt-4 border-t border-slate-200/70 text-center">
            @csrf
            <button type="submit" class="text-xs font-medium text-slate-500 hover:text-rose-600 transition">
                &larr; Batalkan &amp; Kembali ke Halaman Masuk
            </button>
        </form>
    </div>
</x-guest-layout>
