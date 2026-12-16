function base64UrlToUint8Array(base64Url) {
    const padding = '='.repeat((4 - (base64Url.length % 4)) % 4);
    const base64 = (base64Url + padding).replace(/-/g, '+').replace(/_/g, '/');
    const binary = window.atob(base64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes;
}

function bufferToBase64Url(buffer) {
    if (!buffer) return '';
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (let i = 0; i < bytes.byteLength; i++) {
        binary += String.fromCharCode(bytes[i]);
    }
    return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
}

function setStatusBox(el, message, tone = 'error') {
    if (!el) return;

    if (!message) {
        el.textContent = '';
        el.classList.add('hidden');
        return;
    }

    el.textContent = message;
    el.classList.remove(
        'hidden',
        'bg-rose-50',
        'border-rose-200',
        'text-rose-800',
        'bg-emerald-50',
        'border-emerald-200',
        'text-emerald-800',
        'bg-amber-50',
        'border-amber-200',
        'text-amber-800'
    );

    if (tone === 'success') {
        el.classList.add('bg-emerald-50', 'border-emerald-200', 'text-emerald-800');
    } else if (tone === 'info') {
        el.classList.add('bg-amber-50', 'border-amber-200', 'text-amber-800');
    } else {
        el.classList.add('bg-rose-50', 'border-rose-200', 'text-rose-800');
    }
}

function mapWebAuthnError(err) {
    if (!err || !err.name) {
        return 'Terjadi kesalahan saat berkomunikasi dengan autentikator biometrik.';
    }

    switch (err.name) {
        case 'NotAllowedError':
            return 'Verifikasi biometrik dibatalkan atau melewati batas waktu. Silakan coba lagi.';
        case 'InvalidStateError':
            return 'Perangkat atau passkey ini sudah terdaftar di akun Anda.';
        case 'NotSupportedError':
            return 'Perangkat atau browser ini tidak mendukung metode WebAuthn yang diminta.';
        case 'SecurityError':
            return 'WebAuthn memerlukan koneksi HTTPS atau localhost yang valid.';
        case 'AbortError':
            return 'Permintaan autentikasi biometrik dibatalkan.';
        default:
            return err.message || 'Gagal memproses autentikasi biometrik.';
    }
}

function normalizeCreateOptions(publicKey) {
    const options = { ...publicKey };
    options.challenge = base64UrlToUint8Array(publicKey.challenge);
    options.user = {
        ...publicKey.user,
        id: base64UrlToUint8Array(publicKey.user.id),
    };

    if (Array.isArray(publicKey.excludeCredentials)) {
        options.excludeCredentials = publicKey.excludeCredentials.map((cred) => ({
            ...cred,
            id: base64UrlToUint8Array(cred.id),
        }));
    }

    return options;
}

function normalizeGetOptions(publicKey) {
    const options = { ...publicKey };
    options.challenge = base64UrlToUint8Array(publicKey.challenge);

    if (Array.isArray(publicKey.allowCredentials)) {
        options.allowCredentials = publicKey.allowCredentials.map((cred) => ({
            ...cred,
            id: base64UrlToUint8Array(cred.id),
        }));
    }

    return options;
}

async function postJson(url, body = {}) {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify(body),
    });

    let data = {};
    try {
        data = await response.json();
    } catch (_) {
        data = {};
    }

    return { response, data };
}

function initRegistrationForm() {
    const form = document.querySelector('[data-webauthn-register-form]');
    if (!form) return;

    const statusBox = document.getElementById('webauthn-register-status');
    const submitBtn = form.querySelector('button[type="submit"]');
    const nameInput = form.querySelector('input[name="device_name"]');
    const optionsUrl = form.dataset.optionsUrl;
    const storeUrl = form.dataset.storeUrl;

    if (!window.PublicKeyCredential) {
        setStatusBox(
            statusBox,
            'Browser Anda belum mendukung WebAuthn / Passkey. Gunakan browser modern seperti Chrome, Edge, Firefox, atau Safari.',
            'info'
        );
        if (submitBtn) submitBtn.disabled = true;
        return;
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        const deviceName = nameInput ? nameInput.value.trim() : '';
        if (deviceName.length < 2) {
            setStatusBox(statusBox, 'Masukkan nama perangkat minimal 2 karakter (contoh: Laptop Kerja atau HP Android).');
            if (nameInput) nameInput.focus();
            return;
        }

        if (submitBtn) submitBtn.disabled = true;
        setStatusBox(statusBox, 'Menyiapkan pendaftaran biometrik/passkey...', 'info');

        try {
            const { response: optRes, data: optData } = await postJson(optionsUrl, {});

            if (optRes.status === 423 && optData.confirm_url) {
                window.location.assign(optData.confirm_url);
                return;
            }

            if (!optRes.ok || !optData.publicKey) {
                setStatusBox(statusBox, optData.message || 'Gagal menyiapkan pendaftaran biometrik.');
                return;
            }

            setStatusBox(statusBox, 'Ikuti prompt biometrik/PIN pada perangkat Anda atau scan QR dengan HP...', 'info');

            const credential = await navigator.credentials.create({
                publicKey: normalizeCreateOptions(optData.publicKey),
            });

            if (!credential || !credential.response) {
                setStatusBox(statusBox, 'Perangkat tidak mengembalikan kredensial biometrik.');
                return;
            }

            const transports = typeof credential.response.getTransports === 'function'
                ? credential.response.getTransports()
                : [];

            const { response: storeRes, data: storeData } = await postJson(storeUrl, {
                name: deviceName,
                clientDataJSON: bufferToBase64Url(credential.response.clientDataJSON),
                attestationObject: bufferToBase64Url(credential.response.attestationObject),
                transports,
            });

            if (storeRes.status === 423 && storeData.confirm_url) {
                window.location.assign(storeData.confirm_url);
                return;
            }

            if (!storeRes.ok) {
                setStatusBox(statusBox, storeData.message || 'Gagal memverifikasi perangkat biometrik.');
                return;
            }

            setStatusBox(statusBox, storeData.message || 'Perangkat berhasil didaftarkan.', 'success');
            window.location.hash = 'keamanan-2fa';
            window.location.reload();
        } catch (err) {
            setStatusBox(statusBox, mapWebAuthnError(err));
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });
}

function initChallengeTabs() {
    const tabButtons = Array.from(document.querySelectorAll('[data-2fa-tab]'));
    if (tabButtons.length === 0) return;

    const activateTab = (tabName) => {
        tabButtons.forEach((btn) => {
            const isActive = btn.dataset['2faTab'] === tabName;
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
            btn.classList.toggle('bg-white', isActive);
            btn.classList.toggle('text-slate-900', isActive);
            btn.classList.toggle('shadow-sm', isActive);
            btn.classList.toggle('text-slate-600', !isActive);
        });

        document.querySelectorAll('[data-2fa-panel]').forEach((panel) => {
            panel.classList.toggle('hidden', panel.dataset['2faPanel'] !== tabName);
        });
    };

    tabButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            activateTab(btn.dataset['2faTab']);
        });
    });

    const container = document.querySelector('[data-2fa-challenge-root]');
    const initialTab = container?.dataset.initialTab || 'biometric';
    activateTab(initialTab);
}

function initChallengeVerification() {
    const verifyBtn = document.querySelector('[data-webauthn-verify-btn]');
    if (!verifyBtn) return;

    const statusBox = document.getElementById('webauthn-challenge-status');
    const optionsUrl = verifyBtn.dataset.optionsUrl;
    const verifyUrl = verifyBtn.dataset.verifyUrl;

    if (!window.PublicKeyCredential) {
        setStatusBox(
            statusBox,
            'Perangkat/browser ini tidak mendukung WebAuthn. Silakan gunakan tab Kode Pemulihan.',
            'info'
        );
        verifyBtn.disabled = true;
        return;
    }

    verifyBtn.addEventListener('click', async () => {
        verifyBtn.disabled = true;
        setStatusBox(statusBox, 'Menghubungi perangkat biometrik...', 'info');

        try {
            const { response: optRes, data: optData } = await postJson(optionsUrl, {});

            if (optRes.status === 401 && optData.redirect) {
                window.location.assign(optData.redirect);
                return;
            }

            if (!optRes.ok || !optData.publicKey) {
                setStatusBox(statusBox, optData.message || 'Gagal memuat tantangan verifikasi biometrik.');
                return;
            }

            setStatusBox(statusBox, 'Konfirmasi dengan wajah, sidik jari, PIN, atau scan QR dari HP Anda...', 'info');

            const assertion = await navigator.credentials.get({
                publicKey: normalizeGetOptions(optData.publicKey),
            });

            if (!assertion || !assertion.response) {
                setStatusBox(statusBox, 'Tidak ada respons dari perangkat biometrik.');
                return;
            }

            const { response: verifyRes, data: verifyData } = await postJson(verifyUrl, {
                id: assertion.id,
                rawId: bufferToBase64Url(assertion.rawId),
                clientDataJSON: bufferToBase64Url(assertion.response.clientDataJSON),
                authenticatorData: bufferToBase64Url(assertion.response.authenticatorData),
                signature: bufferToBase64Url(assertion.response.signature),
            });

            if (verifyRes.status === 401 && verifyData.redirect) {
                setStatusBox(statusBox, verifyData.message || 'Sesi berakhir. Mengalihkan...');
                window.location.assign(verifyData.redirect);
                return;
            }

            if (!verifyRes.ok) {
                setStatusBox(statusBox, verifyData.message || 'Verifikasi biometrik ditolak.');
                return;
            }

            setStatusBox(statusBox, 'Verifikasi berhasil! Mengalihkan ke aplikasi...', 'success');
            window.location.assign(verifyData.redirect || '/dashboard');
        } catch (err) {
            setStatusBox(statusBox, mapWebAuthnError(err));
        } finally {
            verifyBtn.disabled = false;
        }
    });
}

function initRecoveryCodeActions() {
    const copyBtn = document.querySelector('[data-copy-recovery-codes]');
    const downloadBtn = document.querySelector('[data-download-recovery-codes]');
    const listEl = document.getElementById('recovery-codes-list');
    const feedbackEl = document.getElementById('recovery-codes-feedback');

    if (!listEl) return;

    const getCodesText = () => {
        const items = Array.from(listEl.querySelectorAll('[data-recovery-code]'));
        return items.map((el) => el.textContent.trim()).filter(Boolean).join('\n');
    };

    if (copyBtn) {
        copyBtn.addEventListener('click', async () => {
            const text = getCodesText();
            if (!text) return;

            try {
                await navigator.clipboard.writeText(text);
                if (feedbackEl) {
                    feedbackEl.textContent = 'Seluruh kode pemulihan berhasil disalin ke clipboard.';
                    feedbackEl.classList.remove('hidden');
                }
            } catch (_) {
                if (feedbackEl) {
                    feedbackEl.textContent = 'Gagal menyalin otomatis. Silakan salin kode secara manual.';
                    feedbackEl.classList.remove('hidden');
                }
            }
        });
    }

    if (downloadBtn) {
        downloadBtn.addEventListener('click', () => {
            const text = getCodesText();
            if (!text) return;

            const content = `Ruang Temu Buku — Kode Pemulihan 2FA (Sekali Pakai)\nSimpan di tempat aman dan jangan bagikan kepada siapa pun.\n\n${text}\n`;
            const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = 'ruang-temu-buku-recovery-codes.txt';
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            URL.revokeObjectURL(url);
        });
    }
}

function initWebAuthnUi() {
    initRegistrationForm();
    initChallengeTabs();
    initChallengeVerification();
    initRecoveryCodeActions();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initWebAuthnUi);
} else {
    initWebAuthnUi();
}
