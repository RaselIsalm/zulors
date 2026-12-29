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

const checkout = document.querySelector('[data-checkout-status]');
if (checkout) {
    const countdown = document.querySelector('[data-time-left]');
    const code = document.querySelector('[data-payment-code]');
    const expired = document.querySelector('[data-quote-expired]');
    const support = document.querySelector('[data-deposit-support]');
    const { url, wallet, timeLabel } = checkout.dataset;
    const expiry = Number(checkout.dataset.expiry);
    const supportAfter = Number(checkout.dataset.supportAfter);
    let serverTime = Number(checkout.dataset.now);
    let syncedAt = performance.now();
    let timer;
    let fetching = false;
    let done = false;

    function currentTime() {
        return serverTime + (performance.now() - syncedAt) / 1000;
    }
    function updateDisplay() {
        const left = Math.max(0, Math.ceil(expiry - currentTime()));
        if (left === 0) {
            code.hidden = true;
            expired.hidden = false;
            countdown.hidden = true;
        } else if (code.hidden) {
            code.hidden = false;
            expired.hidden = true;
            countdown.hidden = false;
        }
        countdown.textContent = timeLabel.replace(':time', `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`);
        support.hidden = left !== 0 && currentTime() < supportAfter;
    }
    async function poll() {
        clearTimeout(timer);
        if (done || fetching || document.hidden) return;
        fetching = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 4000);
        try {
            updateDisplay();
            const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
            if (response.status === 401 || response.redirected) {
                done = true;
                location.reload();
                return;
            }
            if (response.ok) {
                const { state, time } = await response.json();
                serverTime = time;
                syncedAt = performance.now();
                if (['processing', 'credited', 'rejected'].includes(state)) {
                    done = true;
                    location.replace(wallet);
                    return;
                }
                // Keep checking expired orders less frequently while the page remains open.
                updateDisplay();
            }
        } catch {
            // Display the countdown and recover on the next poll.
        } finally {
            clearTimeout(timeout);
            fetching = false;
            if (!done && !document.hidden) timer = setTimeout(poll, currentTime() >= expiry ? 5000 : 1000);
        }
    }
    document.addEventListener('visibilitychange', poll);
    window.addEventListener('pageshow', poll);
    window.addEventListener('pagehide', () => clearTimeout(timer));
    poll();
} else if (canvas) {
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
