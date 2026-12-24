/**
 * ISK formatting shared by the reports (German locale).
 */
export function formatIsk(value: number): string {
    return new Intl.NumberFormat('de-DE', { maximumFractionDigits: 0 }).format(value) + ' ISK';
}

export function formatIskShort(value: number): string {
    const absoluteValue = Math.abs(value);
    if (absoluteValue >= 1e12) {
        return (value / 1e12).toLocaleString('de-DE', { maximumFractionDigits: 2 }) + ' T';
    }
    if (absoluteValue >= 1e9) {
        return (value / 1e9).toLocaleString('de-DE', { maximumFractionDigits: 2 }) + ' B';
    }
    if (absoluteValue >= 1e6) {
        return (value / 1e6).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' M';
    }
    if (absoluteValue >= 1e3) {
        return (value / 1e3).toLocaleString('de-DE', { maximumFractionDigits: 0 }) + ' K';
    }
    return value.toLocaleString('de-DE', { maximumFractionDigits: 0 });
}

export const MONTH_LABELS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
