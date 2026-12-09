import React, { useState } from 'react';
import { formatIsk, formatThousands, parseThousands } from '../../utils/numberFormat';
import {
    StationFeeEndpoints,
    StationFeeRequest,
    StationFeeState,
    addMonths,
    cardClass,
    formatIskShort,
    formatMonth,
    inputClass,
    primaryButtonClass,
    secondaryButtonClass,
} from './types';

interface StationFeeSummaryProps {
    state: StationFeeState;
    canManage: boolean;
    isBusy: boolean;
    apiEndpoints: StationFeeEndpoints;
    request: StationFeeRequest;
    onSuccess: (text: string) => void;
}

function SummaryTile({ label, value, hint, tone = 'default' }: { label: string; value: string; hint?: string; tone?: 'default' | 'good' | 'bad' }) {
    const toneClass = tone === 'good' ? 'text-emerald-300' : tone === 'bad' ? 'text-red-300' : 'text-white';

    return (
        <div className="bg-[#0e1322] border border-eve-border/60 rounded-xl p-4">
            <div className="text-[11px] uppercase tracking-wider text-eve-muted font-semibold mb-1">{label}</div>
            <div className={`text-2xl font-bold ${toneClass}`}>{value}</div>
            {hint && <div className="text-xs text-eve-muted mt-1">{hint}</div>}
        </div>
    );
}

export default function StationFeeSummary({ state, canManage, isBusy, apiEndpoints, request, onSuccess }: StationFeeSummaryProps) {
    const { summary, rate } = state;
    const [isEditingRate, setIsEditingRate] = useState(false);
    const [rateDraft, setRateDraft] = useState('');
    const [showHistory, setShowHistory] = useState(false);

    // Without any rate the first one applies immediately, every change only from next month
    const rateTarget = rate.history.length > 0 ? addMonths(state.currentMonth, 1) : state.currentMonth;

    const saveRate = async () => {
        const amount = Math.round(parseThousands(rateDraft));
        if (await request(apiEndpoints.rate, 'POST', { amount })) {
            setIsEditingRate(false);
            onSuccess(`Monatsbeitrag von ${formatIsk(amount)} ISK gilt ab ${formatMonth(rateTarget)}.`);
        }
    };

    return (
        <div className="flex flex-col gap-4">
            <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-4">
                <SummaryTile
                    label="Monatsbeitrag"
                    value={`${formatIskShort(rate.current)} ISK`}
                    hint={rate.upcoming ? `ab ${formatMonth(rate.upcoming.validFrom)}: ${formatIskShort(rate.upcoming.amount)} ISK` : 'pro aktivem Member'}
                />
                <SummaryTile
                    label="Beitragszahler"
                    value={String(summary.activeMembers)}
                    hint={summary.pausedMembers > 0 ? `${summary.pausedMembers} pausiert` : 'keine pausiert'}
                />
                <SummaryTile
                    label={`Soll ${formatMonth(state.currentMonth)}`}
                    value={`${formatIskShort(summary.expectedThisMonth)} ISK`}
                    hint={`eingegangen: ${formatIskShort(summary.receivedThisMonth)} ISK`}
                />
                <SummaryTile label={`Eingegangen ${state.year}`} value={`${formatIskShort(summary.receivedThisYear)} ISK`} />
                <SummaryTile label="Offene Beiträge" value={`${formatIskShort(summary.outstanding)} ISK`} tone={summary.outstanding > 0 ? 'bad' : 'default'} />
                <SummaryTile label="Vorausbezahlt" value={`${formatIskShort(summary.credit)} ISK`} tone={summary.credit > 0 ? 'good' : 'default'} />
            </div>

            {(canManage || rate.history.length > 1) && (
                <div className={`${cardClass} !p-4 flex flex-col gap-3`}>
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="flex-1 text-sm text-eve-text">
                            Aktueller Beitrag: <span className="font-semibold text-white">{formatIsk(rate.current)} ISK</span>
                            {rate.upcoming && (
                                <span className="text-amber-300"> &middot; ab {formatMonth(rate.upcoming.validFrom)}: {formatIsk(rate.upcoming.amount)} ISK</span>
                            )}
                        </div>
                        {rate.history.length > 0 && (
                            <button type="button" className={secondaryButtonClass} onClick={() => setShowHistory(!showHistory)}>
                                {showHistory ? 'Verlauf ausblenden' : 'Verlauf anzeigen'}
                            </button>
                        )}
                        {canManage && !isEditingRate && (
                            <button
                                type="button"
                                className={secondaryButtonClass}
                                onClick={() => {
                                    setRateDraft(formatThousands(rate.upcoming?.amount ?? rate.current));
                                    setIsEditingRate(true);
                                }}
                            >
                                Beitrag ändern
                            </button>
                        )}
                    </div>

                    {canManage && isEditingRate && (
                        <div className="flex flex-wrap items-center gap-2">
                            <input
                                type="text"
                                inputMode="numeric"
                                className={`${inputClass} w-48 text-right`}
                                value={rateDraft}
                                onChange={(event) => setRateDraft(formatThousands(event.target.value))}
                                autoFocus
                            />
                            <span className="text-sm text-eve-muted">ISK, gilt ab {formatMonth(rateTarget)}</span>
                            <button type="button" className={primaryButtonClass} disabled={isBusy || parseThousands(rateDraft) <= 0} onClick={saveRate}>
                                Speichern
                            </button>
                            <button type="button" className={secondaryButtonClass} onClick={() => setIsEditingRate(false)}>
                                Abbrechen
                            </button>
                        </div>
                    )}

                    {showHistory && (
                        <table className="text-sm w-full max-w-xl">
                            <thead>
                                <tr className="text-left text-[11px] uppercase tracking-wider text-eve-muted">
                                    <th className="py-1 pr-4">Gültig ab</th>
                                    <th className="py-1 pr-4 text-right">Beitrag</th>
                                    <th className="py-1">Geändert von</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rate.history.map((entry) => (
                                    <tr key={entry.validFrom} className="border-t border-white/5">
                                        <td className="py-1 pr-4 text-eve-text">{formatMonth(entry.validFrom)}</td>
                                        <td className="py-1 pr-4 text-right text-white">{formatIsk(entry.amount)} ISK</td>
                                        <td className="py-1 text-eve-muted">{entry.changedBy ?? '-'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            )}
        </div>
    );
}
