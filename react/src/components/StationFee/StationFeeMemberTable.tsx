import React, { useState } from 'react';
import { formatIsk } from '../../utils/numberFormat';
import MonthSelect from './MonthSelect';
import {
    StationFeeEndpoints,
    StationFeeMember,
    StationFeePause,
    StationFeeRequest,
    StationFeeState,
    addMonths,
    cardClass,
    dangerButtonClass,
    formatMonth,
    primaryButtonClass,
    secondaryButtonClass,
    withId,
} from './types';

interface StationFeeMemberTableProps {
    state: StationFeeState;
    canManage: boolean;
    isBusy: boolean;
    apiEndpoints: StationFeeEndpoints;
    request: StationFeeRequest;
    onStartPayment: (memberId: number) => void;
    onSuccess: (text: string) => void;
}

function formatPauseRange(pause: StationFeePause): string {
    return pause.endMonth ? `${formatMonth(pause.startMonth)} bis ${formatMonth(pause.endMonth)}` : `ab ${formatMonth(pause.startMonth)}, offen`;
}

function MemberStatus({ member, currentMonth }: { member: StationFeeMember; currentMonth: string }) {
    if (member.pausedNow) {
        const activePause = member.pauses.find((pause) => pause.startMonth <= currentMonth && (pause.endMonth === null || pause.endMonth >= currentMonth));
        return (
            <span className="text-[11px] font-bold px-2 py-1 rounded-md uppercase tracking-wide bg-slate-500/20 text-slate-300">
                Pausiert{activePause?.endMonth ? ` bis ${formatMonth(activePause.endMonth)}` : ''}
            </span>
        );
    }

    const upcomingPause = member.pauses.find((pause) => pause.startMonth > currentMonth);
    return (
        <span className="inline-flex flex-col items-start gap-1">
            <span className="text-[11px] font-bold px-2 py-1 rounded-md uppercase tracking-wide bg-emerald-500/15 text-emerald-300">Aktiv</span>
            {upcomingPause && <span className="text-[11px] text-amber-300">Pause ab {formatMonth(upcomingPause.startMonth)}</span>}
        </span>
    );
}

function PauseEditor({ member, state, isBusy, apiEndpoints, request, onSuccess }: {
    member: StationFeeMember;
    state: StationFeeState;
    isBusy: boolean;
    apiEndpoints: StationFeeEndpoints;
    request: StationFeeRequest;
    onSuccess: (text: string) => void;
}) {
    const [startMonth, setStartMonth] = useState(addMonths(state.currentMonth, 1));
    const [endMonth, setEndMonth] = useState('');
    const [editingPauseId, setEditingPauseId] = useState<number | null>(null);

    const resetForm = () => {
        setEditingPauseId(null);
        setStartMonth(addMonths(state.currentMonth, 1));
        setEndMonth('');
    };

    const savePause = async () => {
        const url = editingPauseId !== null ? withId(apiEndpoints.pause, editingPauseId) : withId(apiEndpoints.memberPauses, member.id);
        if (await request(url, 'POST', { startMonth, endMonth: endMonth || null })) {
            onSuccess(editingPauseId !== null ? `Pause von ${member.name} geändert.` : `${member.name} pausiert ab ${formatMonth(startMonth)}.`);
            resetForm();
        }
    };

    const endPause = async (pause: StationFeePause) => {
        // Last paused month is the current one, the fee is due again from next month
        if (await request(withId(apiEndpoints.pause, pause.id), 'POST', { startMonth: pause.startMonth, endMonth: state.currentMonth })) {
            onSuccess(`${member.name} zahlt ab ${formatMonth(addMonths(state.currentMonth, 1))} wieder.`);
        }
    };

    const deletePause = async (pause: StationFeePause) => {
        if (!window.confirm(`Pause ${formatPauseRange(pause)} von ${member.name} löschen? Die Monate werden dann wieder berechnet.`)) {
            return;
        }
        if (await request(withId(apiEndpoints.pause, pause.id), 'DELETE')) {
            onSuccess('Pause gelöscht.');
        }
    };

    return (
        <div className="flex flex-col gap-3 bg-black/20 border border-white/5 rounded-lg p-4">
            {member.pauses.length > 0 && (
                <ul className="flex flex-col gap-2">
                    {member.pauses.map((pause) => (
                        <li key={pause.id} className="flex flex-wrap items-center gap-2 text-sm text-eve-text">
                            <span className="flex-1">Pause {formatPauseRange(pause)}</span>
                            {pause.endMonth === null && pause.startMonth <= state.currentMonth && (
                                <button type="button" className={secondaryButtonClass} disabled={isBusy} onClick={() => endPause(pause)}>
                                    Ab {formatMonth(addMonths(state.currentMonth, 1))} wieder aktiv
                                </button>
                            )}
                            <button
                                type="button"
                                className={secondaryButtonClass}
                                disabled={isBusy}
                                onClick={() => {
                                    setEditingPauseId(pause.id);
                                    setStartMonth(pause.startMonth);
                                    setEndMonth(pause.endMonth ?? '');
                                }}
                            >
                                Bearbeiten
                            </button>
                            <button type="button" className={dangerButtonClass} disabled={isBusy} onClick={() => deletePause(pause)}>
                                Löschen
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            <div className="flex flex-wrap items-center gap-2 text-sm text-eve-muted">
                <span>{editingPauseId !== null ? 'Pause ändern:' : 'Neue Pause:'} von</span>
                <MonthSelect value={startMonth} onChange={setStartMonth} centerMonth={state.currentMonth} />
                <span>bis</span>
                <MonthSelect value={endMonth} onChange={setEndMonth} centerMonth={state.currentMonth} emptyLabel="offen" />
                <button type="button" className={primaryButtonClass} disabled={isBusy} onClick={savePause}>
                    {editingPauseId !== null ? 'Speichern' : 'Pausieren'}
                </button>
                {editingPauseId !== null && (
                    <button type="button" className={secondaryButtonClass} onClick={resetForm}>
                        Abbrechen
                    </button>
                )}
            </div>
        </div>
    );
}

function AddMemberForm({ state, isBusy, apiEndpoints, request, onSuccess }: {
    state: StationFeeState;
    isBusy: boolean;
    apiEndpoints: StationFeeEndpoints;
    request: StationFeeRequest;
    onSuccess: (text: string) => void;
}) {
    const [userId, setUserId] = useState('');
    const [startMonth, setStartMonth] = useState(state.currentMonth);

    if (state.eligibleUsers.length === 0) {
        return <p className="text-xs text-eve-muted">Alle freigeschalteten Member sind bereits eingetragen.</p>;
    }

    const addMember = async () => {
        const user = state.eligibleUsers.find((candidate) => String(candidate.id) === userId);
        if (await request(apiEndpoints.members, 'POST', { userId: parseInt(userId, 10), startMonth })) {
            onSuccess(`${user?.name ?? 'Member'} zahlt ab ${formatMonth(startMonth)} Beiträge.`);
            setUserId('');
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-2 text-sm text-eve-muted">
            <span>Beitragszahler hinzufügen:</span>
            <select className="rounded-lg px-3 py-2 text-sm border border-eve-border text-eve-text bg-[#0f172a59] cursor-pointer" value={userId} onChange={(event) => setUserId(event.target.value)}>
                <option value="">Member wählen</option>
                {state.eligibleUsers.map((user) => (
                    <option key={user.id} value={user.id}>
                        {user.name}
                    </option>
                ))}
            </select>
            <span>ab</span>
            <MonthSelect value={startMonth} onChange={setStartMonth} centerMonth={state.currentMonth} />
            <button type="button" className={primaryButtonClass} disabled={isBusy || userId === ''} onClick={addMember}>
                Hinzufügen
            </button>
        </div>
    );
}

export default function StationFeeMemberTable({ state, canManage, isBusy, apiEndpoints, request, onStartPayment, onSuccess }: StationFeeMemberTableProps) {
    const [openPauseEditorId, setOpenPauseEditorId] = useState<number | null>(null);
    const columnCount = canManage ? 8 : 7;

    const removeMember = async (member: StationFeeMember) => {
        if (!window.confirm(`${member.name} als Beitragszahler entfernen?`)) {
            return;
        }
        if (await request(withId(apiEndpoints.member, member.id), 'DELETE')) {
            onSuccess(`${member.name} entfernt.`);
        }
    };

    return (
        <div className={cardClass}>
            <div className="mb-4">
                <h2 className="text-xl font-bold text-white tracking-wide">Beitragszahler</h2>
                <p className="text-xs text-eve-muted">
                    Stand {formatMonth(state.currentMonth)}. "Gedeckt bis" zeigt, bis zu welchem Monat die Zahlungen den Beitrag abdecken.
                </p>
            </div>

            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-[11px] uppercase tracking-wider text-eve-muted border-b border-white/10">
                            <th className="py-2 pr-4">Member</th>
                            <th className="py-2 pr-4">Status</th>
                            <th className="py-2 pr-4">Zahlt seit</th>
                            <th className="py-2 pr-4 text-right">Gezahlt</th>
                            <th className="py-2 pr-4 text-right">Soll bis heute</th>
                            <th className="py-2 pr-4 text-right">Guthaben</th>
                            <th className="py-2 pr-4">Gedeckt bis</th>
                            {canManage && <th className="py-2 text-right">Aktionen</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {state.members.length === 0 && (
                            <tr>
                                <td colSpan={columnCount} className="py-8 text-center text-eve-muted italic">
                                    Noch keine Beitragszahler eingetragen.
                                </td>
                            </tr>
                        )}
                        {state.members.map((member) => (
                            <React.Fragment key={member.id}>
                                <tr className="border-b border-white/5 align-middle">
                                    <td className="py-3 pr-4 font-semibold text-white">{member.name}</td>
                                    <td className="py-3 pr-4"><MemberStatus member={member} currentMonth={state.currentMonth} /></td>
                                    <td className="py-3 pr-4 text-eve-text">{formatMonth(member.startMonth)}</td>
                                    <td className="py-3 pr-4 text-right text-eve-text whitespace-nowrap">{formatIsk(member.paid)}</td>
                                    <td className="py-3 pr-4 text-right text-eve-text whitespace-nowrap">{formatIsk(member.due)}</td>
                                    <td className={`py-3 pr-4 text-right font-semibold whitespace-nowrap ${member.balance < 0 ? 'text-red-300' : member.balance > 0 ? 'text-emerald-300' : 'text-white'}`}>
                                        {member.balance > 0 ? '+' : ''}{formatIsk(member.balance)}
                                    </td>
                                    <td className="py-3 pr-4 text-eve-text whitespace-nowrap">{formatMonth(member.paidUntil)}</td>
                                    {canManage && (
                                        <td className="py-3 text-right">
                                            <div className="inline-flex flex-wrap justify-end gap-2">
                                                <button type="button" className={secondaryButtonClass} disabled={isBusy} onClick={() => onStartPayment(member.id)}>
                                                    Zahlung erfassen
                                                </button>
                                                <button
                                                    type="button"
                                                    className={secondaryButtonClass}
                                                    onClick={() => setOpenPauseEditorId(openPauseEditorId === member.id ? null : member.id)}
                                                >
                                                    Pausen{member.pauses.length > 0 ? ` (${member.pauses.length})` : ''}
                                                </button>
                                                {member.paid === 0 && (
                                                    <button type="button" className={dangerButtonClass} disabled={isBusy} onClick={() => removeMember(member)}>
                                                        Entfernen
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    )}
                                </tr>
                                {!canManage && member.pauses.length > 0 && (
                                    <tr>
                                        <td colSpan={columnCount} className="pb-3 text-xs text-eve-muted">
                                            Pausen: {member.pauses.map(formatPauseRange).join(', ')}
                                        </td>
                                    </tr>
                                )}
                                {canManage && openPauseEditorId === member.id && (
                                    <tr>
                                        <td colSpan={columnCount} className="py-3">
                                            <PauseEditor
                                                member={member}
                                                state={state}
                                                isBusy={isBusy}
                                                apiEndpoints={apiEndpoints}
                                                request={request}
                                                onSuccess={onSuccess}
                                            />
                                        </td>
                                    </tr>
                                )}
                            </React.Fragment>
                        ))}
                    </tbody>
                </table>
            </div>

            {canManage && (
                <div className="mt-4 pt-4 border-t border-white/5">
                    <AddMemberForm state={state} isBusy={isBusy} apiEndpoints={apiEndpoints} request={request} onSuccess={onSuccess} />
                </div>
            )}
        </div>
    );
}
