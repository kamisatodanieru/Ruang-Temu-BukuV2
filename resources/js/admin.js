import QRCode from 'qrcode';

let accessReviewContext = { isDormant: false, hasLoans: false };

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

function syncAccessReviewModalState() {
    const decisionSelect = document.getElementById('rtb-review-decision');
    const noteInput = document.getElementById('rtb-review-note');
    const dormantHint = document.getElementById('rtb-review-dormant-hint');
    const loansHint = document.getElementById('rtb-review-loans-hint');
    if (!decisionSelect || !noteInput) return;

    const deactivateOption = decisionSelect.querySelector('option[value="deactivated"]');
    if (deactivateOption) {
        deactivateOption.disabled = accessReviewContext.hasLoans;
        if (accessReviewContext.hasLoans && decisionSelect.value === 'deactivated') {
            decisionSelect.value = 'retained';
        }
    }

    if (loansHint) {
        loansHint.classList.toggle('hidden', !accessReviewContext.hasLoans);
    }

    const requireNote = accessReviewContext.isDormant && decisionSelect.value === 'retained';
    noteInput.required = requireNote;

    if (dormantHint) {
        dormantHint.classList.toggle('hidden', !accessReviewContext.isDormant);
    }
}

function openAccessReviewModal(btn) {
    const modal = document.getElementById('rtb-access-review-modal');
    const backdrop = document.getElementById('rtb-access-review-backdrop');
    const panel = document.getElementById('rtb-access-review-panel');
    const form = document.getElementById('rtb-access-review-form');
    const metaEl = document.getElementById('rtb-review-user-meta');
    const lastLoginEl = document.getElementById('rtb-review-last-login');
    const decisionSelect = document.getElementById('rtb-review-decision');
    const noteInput = document.getElementById('rtb-review-note');

    if (!modal || !backdrop || !panel || !form) return;

    const url = btn.dataset.reviewUrl || '';
    const userName = btn.dataset.userName || '';
    const userEmail = btn.dataset.userEmail || '';
    const userRole = btn.dataset.userRole || '';
    const lastLogin = btn.dataset.userLastLogin || '-';

    accessReviewContext = {
        isDormant: btn.dataset.userDormant === '1',
        hasLoans: btn.dataset.userHasLoans === '1',
    };

    form.action = url;
    if (metaEl) {
        metaEl.textContent = `${userName} (${userEmail}) • Role: ${userRole}`;
    }
    if (lastLoginEl) {
        lastLoginEl.textContent = lastLogin;
    }
    if (decisionSelect) {
        decisionSelect.value = 'retained';
    }
    if (noteInput) {
        noteInput.value = '';
    }

    syncAccessReviewModalState();

    modal.classList.remove('hidden');
    modal.classList.add('flex');

    requestAnimationFrame(() => {
        backdrop.classList.remove('opacity-0');
        backdrop.classList.add('opacity-100');
        panel.classList.remove('scale-95', 'opacity-0');
        panel.classList.add('scale-100', 'opacity-100');
    });

    if (decisionSelect) {
        decisionSelect.focus();
    }
}

function closeAccessReviewModal() {
    const modal = document.getElementById('rtb-access-review-modal');
    const backdrop = document.getElementById('rtb-access-review-backdrop');
    const panel = document.getElementById('rtb-access-review-panel');
    if (!modal || !backdrop || !panel) return;

    backdrop.classList.remove('opacity-100');
    backdrop.classList.add('opacity-0');
    panel.classList.remove('scale-100', 'opacity-100');
    panel.classList.add('scale-95', 'opacity-0');

    setTimeout(() => {
        modal.classList.remove('flex');
        modal.classList.add('hidden');
    }, 260);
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

function syncBackupScheduleFields() {
    const backupSelect = document.querySelector('select[data-schedule-frequency="backup"]');
    const backupWeekly = document.querySelector('[data-schedule-field="backup-weekly"]');
    const backupMonthly = document.querySelector('[data-schedule-field="backup-monthly"]');
    if (backupSelect) {
        if (backupWeekly) {
            backupWeekly.classList.toggle('hidden', backupSelect.value !== 'weekly');
        }
        if (backupMonthly) {
            backupMonthly.classList.toggle('hidden', backupSelect.value !== 'monthly');
        }
    }
}

function syncAdminCurrentPasswordField() {
    const roleSelect = document.querySelector('select[data-role-admin-password-toggle]');
    if (!roleSelect) return;

    const targetId = roleSelect.dataset.roleAdminPasswordToggle;
    const group = targetId ? document.getElementById(targetId) : null;
    if (!group) return;

    const isAdmin = roleSelect.value === 'admin';
    group.classList.toggle('hidden', !isAdmin);

    const passwordInput = group.querySelector('input[name="current_password"]');
    if (passwordInput) {
        passwordInput.required = isAdmin;
        if (!isAdmin) {
            passwordInput.value = '';
        }
    }
}

document.addEventListener('click', (event) => {
    const actionEl = event.target.closest('[data-action]');
    if (actionEl) {
        const action = actionEl.dataset.action;
        if (action === 'close-access-review-modal') {
            closeAccessReviewModal();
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

    const copyBtn = event.target.closest('[data-copy-text]');
    if (copyBtn) {
        copyTextToClipboard(copyBtn);
        return;
    }

    const accessReviewBtn = event.target.closest('[data-access-review-open]');
    if (accessReviewBtn) {
        openAccessReviewModal(accessReviewBtn);
    }
});

function renderQrCanvases() {
    document.querySelectorAll('canvas[data-qr-text]').forEach((canvasEl) => {
        const text = canvasEl.dataset.qrText;
        if (!text) return;

        QRCode.toCanvas(canvasEl, text, {
            width: 168,
            margin: 1,
        }).catch(() => {});
    });
}

function initAdminUi() {
    syncBackupScheduleFields();
    syncAdminCurrentPasswordField();
    renderQrCanvases();

    document.querySelectorAll('select[data-schedule-frequency]').forEach((selectEl) => {
        selectEl.addEventListener('change', syncBackupScheduleFields);
    });

    document.querySelectorAll('select[data-role-admin-password-toggle]').forEach((selectEl) => {
        selectEl.addEventListener('change', syncAdminCurrentPasswordField);
    });

    const reviewDecisionSelect = document.getElementById('rtb-review-decision');
    if (reviewDecisionSelect) {
        reviewDecisionSelect.addEventListener('change', syncAccessReviewModalState);
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const reviewModal = document.getElementById('rtb-access-review-modal');
            if (reviewModal && !reviewModal.classList.contains('hidden')) {
                closeAccessReviewModal();
            }
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAdminUi);
} else {
    initAdminUi();
}
