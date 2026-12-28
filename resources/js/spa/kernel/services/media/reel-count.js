const compactCount = new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 });

export function formatReelCount(count) {
    const value = count?.raw ?? count?.formatted ?? count ?? 0;
    const number = Number(String(value).replace(/,/g, ''));
    if (Number.isFinite(number)) return compactCount.format(Math.max(0, number));

    const abbreviated = String(value).trim();
    return /^\d{1,3}(?:\.\d)?[KMBT]$/i.test(abbreviated) ? abbreviated : '0';
}
