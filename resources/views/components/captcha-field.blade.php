@props(['context'])

@if (config('captcha.enabled', true))
    @php
        $captchaToken = bin2hex(random_bytes(8));
        $captchaTtl = max(30, (int) config('captcha.ttl_seconds', 300));
        $captchaUrl = route('captcha.image', ['context' => $context, 'token' => $captchaToken]);
    @endphp

    <div>
        <label for="captcha" class="block text-xs font-semibold uppercase tracking-wider text-slate-600">
            Kode Keamanan
        </label>

        <input type="hidden" name="captcha_token" value="{{ $captchaToken }}">

        <div class="mt-1.5 flex items-center gap-2.5">
            <img id="captcha-image-{{ $context }}"
                 src="{{ $captchaUrl }}"
                 alt="Kode keamanan CAPTCHA"
                 width="200"
                 height="64"
                 data-captcha-base-url="{{ $captchaUrl }}"
                 data-captcha-ttl="{{ $captchaTtl }}"
                 data-captcha-notice="captcha-notice-{{ $context }}"
                 class="h-14 w-auto rounded-xl border border-slate-300 bg-[#F3EFE6] select-none">

            <button type="button"
                    data-captcha-refresh="captcha-image-{{ $context }}"
                    data-captcha-base-url="{{ $captchaUrl }}"
                    aria-label="Muat ulang kode keamanan"
                    title="Muat ulang kode keamanan"
                    class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl text-xs font-medium text-slate-600 bg-slate-100 hover:bg-slate-200 border border-slate-200 transition shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                </svg>
                <span>Ganti</span>
            </button>
        </div>

        <input id="captcha"
               name="captcha"
               type="text"
               required
               autocomplete="off"
               autocapitalize="none"
               autocorrect="off"
               spellcheck="false"
               maxlength="10"
               placeholder="Masukkan karakter (peka huruf besar/kecil)"
               class="mt-2 block w-full rounded-xl border bg-slate-50/50 px-3.5 py-2.5 font-mono text-sm tracking-widest shadow-sm {{ $errors->has('captcha') ? 'border-rose-500' : 'border-slate-300' }}">

        <p class="mt-1 text-[11px] text-slate-500">Peka huruf besar/kecil. Perhatikan tinggi huruf terhadap garis dasar.</p>

        <p id="captcha-notice-{{ $context }}" class="mt-1.5 text-xs text-amber-700 hidden" role="status"></p>

        @error('captcha')
            <p class="mt-1.5 text-xs text-rose-600">{{ $message }}</p>
        @enderror
    </div>
@endif
