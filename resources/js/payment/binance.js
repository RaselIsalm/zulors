import QRCode from 'qrcode';

const canvas = document.querySelector('[data-deposit-qr]');
if (canvas) {
    QRCode.toCanvas(canvas, canvas.dataset.address, { width: 280, margin: 4, errorCorrectionLevel: 'M' }).then(() => {
        document.querySelector('[data-save-qr]')?.removeAttribute('hidden');
    }).catch(() => {
        canvas.hidden = true;
        document.querySelector('[data-qr-error]')?.removeAttribute('hidden');
    });
    document.querySelector('[data-save-qr]')?.addEventListener('click', () => {
        const link = document.createElement('a');
        link.download = 'binance-deposit-address.png';
        link.href = canvas.toDataURL('image/png');
        link.click();
    });
}

document.querySelector('[data-copy-address]')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    const feedback = document.querySelector('[data-copy-feedback]');
    try {
        await navigator.clipboard.writeText(button.dataset.address);
        feedback.textContent = button.dataset.success;
    } catch {
        feedback.textContent = button.dataset.failure;
    }
});
// Refresh status without resubmitting the POST when a reviewer changes the order.
if (document.querySelector('[data-under-review]')) {
    const refresh = setTimeout(() => { if (document.visibilityState === 'visible') location.reload(); }, 30000);
    window.addEventListener('pagehide', () => clearTimeout(refresh), { once: true });
}
