<x-guest-layout title="Konfirmasi Kata Sandi">
    <div class="mb-6 text-center">
        <h2 class="font-serif text-xl font-semibold text-slate-900">Konfirmasi Kata Sandi</h2>
        <p class="mt-1 text-xs text-slate-500">
            Ini adalah area sensitif aplikasi. Masukkan ulang kata sandi Anda sebelum melanjutkan.
        </p>
    </div>

    <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-5" novalidate>
        @csrf

        <div>
            <label for="password" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">Kata Sandi</label>
            <div class="relative mt-1.5">
                <input id="password" name="password" type="password" required autofocus autocomplete="current-password"
                       class="block w-full rounded-xl border bg-slate-50/50 pl-3.5 pr-10 py-2.5 text-sm shadow-sm {{ $errors->has('password') ? 'border-rose-500' : 'border-slate-300' }}">
                <x-password-toggle target="password" />
            </div>
            @error('password')
                <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        <button type="submit" class="w-full flex justify-center py-2.5 px-4 rounded-xl shadow-sm text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 transition">
            Konfirmasi Kata Sandi
        </button>

        <div class="text-center pt-2 border-t border-slate-200/70">
            <a href="{{ route('dashboard') }}" class="text-xs font-medium text-slate-500 hover:text-indigo-600">
                &larr; Kembali ke Beranda
            </a>
        </div>
    </form>
</x-guest-layout>
