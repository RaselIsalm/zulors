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

if (canvas) {
    const checkExpiry = () => {
        if (Date.now() >= Number(canvas.dataset.expiry) * 1000) {
            canvas.parentElement.hidden = true;
            location.reload();
        }
    };
    const timer = setInterval(checkExpiry, 1000);
    window.addEventListener('pageshow', checkExpiry);
    window.addEventListener('pagehide', () => clearInterval(timer), { once: true });
}
