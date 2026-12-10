function initPayFineButton() {
    const payButton = document.getElementById('pay-fine-button');
    if (!payButton) return;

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

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPayFineButton);
} else {
    initPayFineButton();
}
