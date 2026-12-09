import React from 'react';
import { formatIsk } from '../../utils/numberFormat';
import { StationFeeState, cardClass, formatIskShort, getMonthNameLong, inputClass } from './types';

interface StationFeeYearMatrixProps {
    state: StationFeeState;
    isBusy: boolean;
    onChangeYear: (year: number) => void;
}

/** Month by member table like the former spreadsheet: payments booked per month. */
export default function StationFeeYearMatrix({ state, isBusy, onChangeYear }: StationFeeYearMatrixProps) {
    const monthKeys: string[] = [];
    for (let monthNumber = 1; monthNumber <= 12; monthNumber++) {
        monthKeys.push(`${state.year}-${String(monthNumber).padStart(2, '0')}`);
    }

    const yearTotals: Record<number, number> = {};
    for (const member of state.members) {
        let total = 0;
        for (const month of member.months) {
            total += month.paid;
        }
        yearTotals[member.id] = total;
    }

    return (
        <div className={cardClass}>
            <div className="flex flex-wrap items-center justify-between gap-4 mb-4">
                <div>
                    <h2 className="text-xl font-bold text-white tracking-wide">Zahlungen nach Monat</h2>
                    <p className="text-xs text-eve-muted">Gebuchte Zahlungen je Monat. Grau hinterlegte Monate sind pausiert, dort fällt kein Beitrag an.</p>
                </div>
                <select
                    className={`${inputClass} cursor-pointer`}
                    value={state.year}
                    disabled={isBusy}
                    onChange={(event) => onChangeYear(parseInt(event.target.value, 10))}
                >
                    {state.years.map((year) => (
                        <option key={year} value={year}>{year}</option>
                    ))}
                </select>
            </div>

            {state.members.length === 0 ? (
                <p className="text-sm text-eve-muted italic">Noch keine Beitragszahler eingetragen.</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="text-[11px] uppercase tracking-wider text-eve-muted border-b border-white/10">
                                <th className="py-2 pr-4 text-left">Monat</th>
                                {state.members.map((member) => (
                                    <th key={member.id} className="py-2 px-2 text-right whitespace-nowrap">{member.name}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {monthKeys.map((monthKey, monthIndex) => {
                                const isCurrent = monthKey === state.currentMonth;
                                return (
                                    <tr key={monthKey} className={`border-b border-white/5 ${isCurrent ? 'bg-eve-primary/5' : ''}`}>
                                        <td className={`py-2 pr-4 whitespace-nowrap ${isCurrent ? 'text-eve-primary font-semibold' : 'text-eve-text'}`}>
                                            {getMonthNameLong(monthKey)}
                                        </td>
                                        {state.members.map((member) => {
                                            const month = member.months[monthIndex];
                                            const cellTone = month.paused || month.beforeStart ? 'bg-white/[0.03] text-eve-muted' : 'text-white';
                                            return (
                                                <td
                                                    key={member.id}
                                                    className={`py-2 px-2 text-right whitespace-nowrap ${cellTone}`}
                                                    title={month.paid !== 0 ? `${formatIsk(month.paid)} ISK` : month.paused ? 'pausiert' : undefined}
                                                >
                                                    {month.paid !== 0 ? formatIskShort(month.paid) : month.paused ? 'Pause' : month.beforeStart ? '' : '-'}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                );
                            })}
                        </tbody>
                        <tfoot>
                            <tr className="border-t border-white/10 text-[11px] uppercase tracking-wider text-eve-muted">
                                <td className="py-2 pr-4">Summe {state.year}</td>
                                {state.members.map((member) => (
                                    <td key={member.id} className="py-2 px-2 text-right text-white font-semibold whitespace-nowrap" title={`${formatIsk(yearTotals[member.id])} ISK`}>
                                        {formatIskShort(yearTotals[member.id])}
                                    </td>
                                ))}
                            </tr>
                        </tfoot>
                    </table>
                </div>
            )}
        </div>
    );
}
