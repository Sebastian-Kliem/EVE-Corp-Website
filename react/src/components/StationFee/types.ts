export interface StationFeePause {
    id: number;
    startMonth: string;
    endMonth: string | null;
}

export interface StationFeeMonth {
    month: string;
    paid: number;
    due: number;
    paused: boolean;
    beforeStart: boolean;
}

export interface StationFeeMember {
    id: number;
    name: string;
    startMonth: string;
    pausedNow: boolean;
    pauses: StationFeePause[];
    paid: number;
    due: number;
    balance: number;
    paidUntil: string | null;
    months: StationFeeMonth[];
}

export interface StationFeePayment {
    id: number;
    memberId: number;
    memberName: string;
    amount: number;
    paidAt: string;
    note: string;
    source: 'manual' | 'import' | 'wallet';
    createdBy: string | null;
    createdAt: string;
}

export interface StationFeeState {
    year: number;
    years: number[];
    currentMonth: string;
    rate: {
        current: number;
        upcoming: { amount: number; validFrom: string } | null;
        history: { amount: number; validFrom: string; changedBy: string | null }[];
    };
    summary: {
        activeMembers: number;
        pausedMembers: number;
        expectedThisMonth: number;
        receivedThisMonth: number;
        receivedThisYear: number;
        outstanding: number;
        credit: number;
    };
    members: StationFeeMember[];
    payments: StationFeePayment[];
    eligibleUsers: { id: number; name: string }[];
}

export interface StationFeeEndpoints {
    state: string;
    rate: string;
    members: string;
    member: string;
    memberPauses: string;
    pause: string;
    payments: string;
    payment: string;
}

/** Sends a request to the station fee API and returns the refreshed state. */
export type StationFeeRequest = (url: string, method: 'GET' | 'POST' | 'DELETE', body?: Record<string, unknown>) => Promise<boolean>;

const MONTH_NAMES = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
const MONTH_NAMES_LONG = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

/** Formats "2026-12" as "Dez 2026". */
export function formatMonth(month: string | null): string {
    if (!month) return '-';
    const [year, monthNumber] = month.split('-');
    return `${MONTH_NAMES[parseInt(monthNumber, 10) - 1]} ${year}`;
}

export function getMonthNameLong(month: string): string {
    return MONTH_NAMES_LONG[parseInt(month.split('-')[1], 10) - 1];
}

/** Formats "2026-12-09" as "09.12.2026". */
export function formatDate(date: string): string {
    const [year, month, day] = date.split('-');
    return `${day}.${month}.${year}`;
}

/** Short ISK display: 1,2 Mrd / 200 Mio. */
export function formatIskShort(value: number): string {
    const absolute = Math.abs(value);
    if (absolute >= 1_000_000_000) {
        return `${(value / 1_000_000_000).toLocaleString('de-DE', { maximumFractionDigits: 2 })} Mrd`;
    }
    if (absolute >= 1_000_000) {
        return `${(value / 1_000_000).toLocaleString('de-DE', { maximumFractionDigits: 1 })} Mio`;
    }
    return value.toLocaleString('de-DE');
}

/** Adds months to "YYYY-MM". */
export function addMonths(month: string, count: number): string {
    const [year, monthNumber] = month.split('-').map((part) => parseInt(part, 10));
    const date = new Date(Date.UTC(year, monthNumber - 1 + count, 1));
    return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`;
}

/** Replaces the id placeholder 0 of a generated route. */
export function withId(url: string, id: number): string {
    return url.replace(/\/0(?=\/|$)/, `/${id}`);
}

export const inputClass = 'rounded-lg px-3 py-2 text-sm border border-eve-border text-eve-text bg-[#0f172a59] focus:outline-none focus:border-eve-primary transition-all duration-300';
export const primaryButtonClass = 'inline-flex items-center gap-2 rounded-lg bg-eve-primary text-[#060911] font-semibold text-sm px-4 py-2 cursor-pointer transition-all duration-300 disabled:opacity-50 disabled:cursor-not-allowed';
export const secondaryButtonClass = 'inline-flex items-center gap-2 rounded-lg bg-white/10 hover:bg-white/20 text-white font-medium text-xs px-3 py-1.5 cursor-pointer transition-colors duration-200 disabled:opacity-50 disabled:cursor-not-allowed';
export const dangerButtonClass = 'inline-flex items-center gap-2 rounded-lg bg-red-500/15 hover:bg-red-500/30 text-red-300 font-medium text-xs px-3 py-1.5 cursor-pointer transition-colors duration-200 disabled:opacity-50 disabled:cursor-not-allowed';
export const cardClass = 'bg-eve-card border border-eve-border rounded-xl p-6 shadow-eve';
