import './bootstrap';

let pendingConfirmForm = null;

function toggleSidebar() {
    const sidebar = document.getElementById('app-sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    if (!sidebar || !backdrop) return;

    const isHidden = sidebar.classList.toggle('-translate-x-full');
    if (!isHidden) {
        backdrop.classList.remove('opacity-0', 'pointer-events-none');
        backdrop.classList.add('opacity-100', 'pointer-events-auto');
    } else {
        backdrop.classList.remove('opacity-100', 'pointer-events-auto');
        backdrop.classList.add('opacity-0', 'pointer-events-none');
    }
}

function toggleTheme() {
    const isDark = document.documentElement.classList.toggle('dark');
    try {
        localStorage.setItem('rtb_theme', isDark ? 'dark' : 'light');
    } catch (e) {}
}

function dismissAlert(btn) {
    const alertBox = btn.closest('[role="alert"]');
    if (!alertBox) return;

    alertBox.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
    alertBox.style.opacity = '0';
    alertBox.style.transform = 'translateY(-6px)';
    setTimeout(() => alertBox.remove(), 250);
}

function togglePasswordVisibility(inputId, btn) {
    const input = document.getElementById(inputId);
    if (!input) return;

    const isPassword = input.type === 'password';
    input.type = isPassword ? 'text' : 'password';

    const eyeIcon = btn.querySelector('.eye-icon');
    const eyeSlashIcon = btn.querySelector('.eye-slash-icon');
    if (eyeIcon && eyeSlashIcon) {
        eyeIcon.classList.toggle('hidden', isPassword);
        eyeSlashIcon.classList.toggle('hidden', !isPassword);
    }

    const label = isPassword ? 'Sembunyikan kata sandi' : 'Lihat kata sandi';
    btn.setAttribute('aria-label', label);
    btn.setAttribute('title', label);
}

function toggleTag(tagName) {
    const input = document.getElementById('tags');
    if (!input || !tagName) return;

    const current = input.value
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);
    const lowerList = current.map((s) => s.toLowerCase());
    const targetLower = tagName.toLowerCase();

    const index = lowerList.indexOf(targetLower);
    if (index > -1) {
        current.splice(index, 1);
    } else {
        if (current.length >= 5) {
            alert('Buku maksimal memiliki 5 tag.');
            return;
        }
        current.push(tagName);
    }

    input.value = current.join(', ');
}

function openConfirmModal(message, form) {
    pendingConfirmForm = form;
    const modal = document.getElementById('rtb-confirm-modal');
    const backdrop = document.getElementById('rtb-confirm-backdrop');
    const panel = document.getElementById('rtb-confirm-panel');
    const msgEl = document.getElementById('rtb-confirm-message');
    const okBtn = document.getElementById('rtb-confirm-ok');

    if (!modal || !backdrop || !panel || !msgEl) return;

    msgEl.textContent = message;
    modal.classList.remove('hidden');
    modal.classList.add('flex');

    requestAnimationFrame(() => {
        backdrop.classList.remove('opacity-0');
        backdrop.classList.add('opacity-100');
        panel.classList.remove('scale-95', 'opacity-0');
        panel.classList.add('scale-100', 'opacity-100');
    });

    if (okBtn) {
        okBtn.focus();
    }
}

function closeConfirmModal() {
    const modal = document.getElementById('rtb-confirm-modal');
    const backdrop = document.getElementById('rtb-confirm-backdrop');
    const panel = document.getElementById('rtb-confirm-panel');
    if (!modal || !backdrop || !panel) return;

    backdrop.classList.remove('opacity-100');
    backdrop.classList.add('opacity-0');
    panel.classList.remove('scale-100', 'opacity-100');
    panel.classList.add('scale-95', 'opacity-0');

    setTimeout(() => {
        modal.classList.remove('flex');
        modal.classList.add('hidden');
        pendingConfirmForm = null;
    }, 260);
}

function refreshCaptcha(btn) {
    const imgId = btn.dataset.captchaRefresh;
    const baseUrl = btn.dataset.captchaBaseUrl;
    const img = imgId ? document.getElementById(imgId) : null;
    if (!img || !baseUrl) return;

    const separator = baseUrl.includes('?') ? '&' : '?';
    img.src = `${baseUrl}${separator}t=${Date.now()}`;

    const input = document.getElementById('captcha');
    if (input) {
        input.value = '';
        input.focus();
    }
}

function copyTextToClipboard(btn) {
    const text = btn.dataset.copyText;
    if (!text) return;

    const labelEl = btn.querySelector('[data-copy-label]') || btn;
    if (!btn.dataset.originalLabel) {
        btn.dataset.originalLabel = labelEl.textContent;
    }

    const markCopied = () => {
        labelEl.textContent = 'Tersalin!';
        clearTimeout(btn._copyResetTimer);
        btn._copyResetTimer = setTimeout(() => {
            labelEl.textContent = btn.dataset.originalLabel;
        }, 1500);
    };

    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(markCopied).catch(() => {});
        return;
    }

    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.left = '-9999px';
    document.body.appendChild(textarea);
    textarea.select();
    try {
        if (document.execCommand('copy')) {
            markCopied();
        }
    } finally {
        document.body.removeChild(textarea);
    }
}

document.addEventListener('click', (event) => {
    const actionEl = event.target.closest('[data-action]');
    if (actionEl) {
        const action = actionEl.dataset.action;
        if (action === 'toggle-sidebar') {
            toggleSidebar();
            return;
        }
        if (action === 'toggle-theme') {
            toggleTheme();
            return;
        }
        if (action === 'dismiss-alert') {
            dismissAlert(actionEl);
            return;
        }
        if (action === 'close-confirm-modal') {
            closeConfirmModal();
            return;
        }
        if (action === 'toggle-tag') {
            toggleTag(actionEl.dataset.tagName);
            return;
        }
        if (action === 'print-page') {
            window.print();
            return;
        }
    }

    const passwordToggleBtn = event.target.closest('[data-password-toggle]');
    if (passwordToggleBtn) {
        togglePasswordVisibility(passwordToggleBtn.dataset.passwordToggle, passwordToggleBtn);
        return;
    }

    const captchaRefreshBtn = event.target.closest('[data-captcha-refresh]');
    if (captchaRefreshBtn) {
        refreshCaptcha(captchaRefreshBtn);
        return;
    }

    const copyBtn = event.target.closest('[data-copy-text]');
    if (copyBtn) {
        copyTextToClipboard(copyBtn);
    }
});

function syncBackupScheduleFields() {
    const dbSelect = document.querySelector('select[data-schedule-frequency="db"]');
    const dbWeekly = document.querySelector('[data-schedule-field="db-weekly"]');
    if (dbSelect && dbWeekly) {
        dbWeekly.classList.toggle('hidden', dbSelect.value !== 'weekly');
    }

    const fullSelect = document.querySelector('select[data-schedule-frequency="full"]');
    const fullWeekly = document.querySelector('[data-schedule-field="full-weekly"]');
    const fullMonthly = document.querySelector('[data-schedule-field="full-monthly"]');
    if (fullSelect) {
        if (fullWeekly) {
            fullWeekly.classList.toggle('hidden', fullSelect.value !== 'weekly');
        }
        if (fullMonthly) {
            fullMonthly.classList.toggle('hidden', fullSelect.value !== 'monthly');
        }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    syncBackupScheduleFields();
    document.querySelectorAll('select[data-schedule-frequency]').forEach((selectEl) => {
        selectEl.addEventListener('change', syncBackupScheduleFields);
    });
    const okBtn = document.getElementById('rtb-confirm-ok');
    if (okBtn) {
        okBtn.addEventListener('click', () => {
            if (pendingConfirmForm) {
                const formToSubmit = pendingConfirmForm;
                formToSubmit.dataset.confirmed = 'true';
                closeConfirmModal();
                formToSubmit.requestSubmit ? formToSubmit.requestSubmit() : formToSubmit.submit();
            }
        });
    }

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (e) => {
            if (form.dataset.confirm && form.dataset.confirmed !== 'true') {
                e.preventDefault();
                openConfirmModal(form.dataset.confirm, form);
            }
        });
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && pendingConfirmForm) {
            closeConfirmModal();
        }
    });

    const payButton = document.getElementById('pay-fine-button');
    if (payButton) {
        payButton.addEventListener('click', async () => {
            const originalText = payButton.textContent;
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            payButton.disabled = true;
            payButton.textContent = 'Memproses...';

            try {
                const response = await fetch(payButton.dataset.payUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                });

                const data = await response.json();

                if (!response.ok || !data.snap_token) {
                    alert(data.message || 'Gagal membuat transaksi pembayaran.');
                    payButton.disabled = false;
                    payButton.textContent = originalText;
                    return;
                }

                if (window.snap) {
                    window.snap.pay(data.snap_token, {
                        onSuccess: () => window.location.reload(),
                        onPending: () => window.location.reload(),
                        onError: () => {
                            alert('Pembayaran gagal diproses.');
                            payButton.disabled = false;
                            payButton.textContent = originalText;
                        },
                        onClose: () => {
                            payButton.disabled = false;
                            payButton.textContent = originalText;
                        },
                    });
                }
            } catch (err) {
                alert('Terjadi kesalahan koneksi saat menghubungi server pembayaran.');
                payButton.disabled = false;
                payButton.textContent = originalText;
            }
        });
    }
});
