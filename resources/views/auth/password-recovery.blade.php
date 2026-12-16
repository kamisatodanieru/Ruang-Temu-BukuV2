<x-guest-layout title="Atur Ulang Kata Sandi">
    <div class="mb-6 text-center">
        <h2 class="font-serif text-xl font-semibold text-slate-900">Atur Ulang Kata Sandi</h2>
        <p class="mt-1 text-xs text-slate-500">Masukkan kode konfirmasi out-of-band dari loket/staf dan buat kata sandi baru Anda.</p>
    </div>

    @if ($recoveryToken === null)
        <div role="alert" class="rounded-2xl bg-rose-50 border border-rose-200 p-4 text-sm text-rose-800 space-y-2">
            <p class="font-semibold">Tautan Pemulihan Tidak Valid atau Kedaluwarsa</p>
            <p class="text-xs text-rose-700">
                Tautan pemulihan ini sudah pernah digunakan, hangus, atau melewati masa berlaku. Silakan hubungi Petugas/Admin perpustakaan untuk menerbitkan tautan baru.
            </p>
        </div>

        <div class="mt-5 text-center">
            <a href="{{ route('login') }}" class="text-sm font-semibold text-indigo-600 hover:text-indigo-500">
                Kembali ke Halaman Masuk
            </a>
        </div>
    @else
        @error('recovery')
            <div role="alert" class="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-3.5 text-xs text-rose-800">
                {{ $message }}
            </div>
        @enderror

        <div class="mb-5 rounded-2xl bg-slate-50 border border-slate-200 p-4 text-xs text-slate-700 space-y-1">
            <div><span class="font-semibold text-slate-900">Akun:</span> {{ $recoveryToken->user->name }}</div>
            <div><span class="font-semibold text-slate-900">Email:</span> {{ $recoveryToken->user->email }}</div>
            <div><span class="font-semibold text-slate-900">Berlaku hingga:</span> {{ $recoveryToken->expires_at?->format('d M Y H:i') }}</div>
        </div>

        <form method="POST" action="{{ route('account.recovery.store', ['token' => $token]) }}" class="space-y-4" novalidate>
            @csrf

            <div>
                <label for="confirmation_code" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">Kode Konfirmasi (8 Karakter)</label>
                <input id="confirmation_code" name="confirmation_code" type="text" value="{{ old('confirmation_code') }}"
                       required autocomplete="off" placeholder="XXXX-XXXX"
                       class="mt-1.5 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 text-sm font-mono uppercase tracking-widest shadow-sm {{ $errors->has('confirmation_code') ? 'border-rose-500' : 'border-slate-300' }}">
                @error('confirmation_code')
                    <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="password" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">Kata Sandi Baru</label>
                <div class="relative mt-1.5">
                    <input id="password" name="password" type="password" minlength="15" maxlength="64" required autocomplete="new-password"
                           class="block w-full rounded-xl border bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm shadow-sm {{ $errors->has('password') ? 'border-rose-500' : 'border-slate-300' }}">
                    <x-password-toggle target="password" />
                </div>
                <p class="mt-1 text-xs text-slate-500">15 sampai 64 karakter.</p>
                @error('password')
                    <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="password_confirmation" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">Konfirmasi Kata Sandi Baru</label>
                <div class="relative mt-1.5">
                    <input id="password_confirmation" name="password_confirmation" type="password" minlength="15" maxlength="64" required autocomplete="new-password"
                           class="block w-full rounded-xl border border-slate-300 bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm shadow-sm">
                    <x-password-toggle target="password_confirmation" />
                </div>
            </div>

            <button type="submit" class="w-full flex justify-center py-2.5 px-4 rounded-xl shadow-sm text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 transition">
                Simpan Kata Sandi Baru
            </button>
        </form>
    @endif
</x-guest-layout>
