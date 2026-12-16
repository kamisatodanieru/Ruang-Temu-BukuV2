import QRCode from 'qrcode';

function copyText(btn) {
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
    textarea.className = 'fixed -left-full top-0 opacity-0';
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

function initQrUi() {
    document.querySelectorAll('canvas[data-qr-text]').forEach((canvasEl) => {
        const text = canvasEl.dataset.qrText;
        if (!text) return;

        QRCode.toCanvas(canvasEl, text, {
            width: 168,
            margin: 1,
        }).catch(() => {});
    });

    document.addEventListener('click', (event) => {
        const copyBtn = event.target.closest('[data-copy-text]');
        if (copyBtn) {
            copyText(copyBtn);
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initQrUi);
} else {
    initQrUi();
}
