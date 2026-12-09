import React, { useEffect, useState } from 'react';
import { formatIsk, formatThousands, parseThousands } from '../../utils/numberFormat';
import {
    StationFeeEndpoints,
    StationFeePayment,
    StationFeeRequest,
    StationFeeState,
    cardClass,
    dangerButtonClass,
    formatDate,
    inputClass,
    primaryButtonClass,
    secondaryButtonClass,
    withId,
} from './types';

interface StationFeePaymentsProps {
    state: StationFeeState;
    canManage: boolean;
    isBusy: boolean;
    apiEndpoints: StationFeeEndpoints;
    request: StationFeeRequest;
    paymentRequest: { memberId: number; key: number } | null;
    onSuccess: (text: string) => void;
}

const SOURCE_LABELS: Record<StationFeePayment['source'], string> = {
    manual: 'manuell',
    import: 'Import',
    wallet: 'Corp-Wallet',
};

function today(): string {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

function PaymentForm({ state, isBusy, apiEndpoints, request, paymentRequest, editingPayment, onDone, onSuccess }: {
    state: StationFeeState;
    isBusy: boolean;
    apiEndpoints: StationFeeEndpoints;
    request: StationFeeRequest;
    paymentRequest: { memberId: number; key: number } | null;
    editingPayment: StationFeePayment | null;
    onDone: () => void;
    onSuccess: (text: string) => void;
}) {
    const [memberId, setMemberId] = useState('');
    const [amount, setAmount] = useState('');
    const [paidAt, setPaidAt] = useState(today());
    const [note, setNote] = useState('');

    useEffect(() => {
        if (editingPayment) {
            setMemberId(String(editingPayment.memberId));
            setAmount(formatThousands(editingPayment.amount));
            setPaidAt(editingPayment.paidAt);
            setNote(editingPayment.note);
        }
    }, [editingPayment]);

    useEffect(() => {
        if (paymentRequest !== null && !editingPayment) {
            setMemberId(String(paymentRequest.memberId));
        }
    }, [paymentRequest]);

    const resetForm = () => {
        setMemberId('');
        setAmount('');
        setPaidAt(today());
        setNote('');
        onDone();
    };

    const savePayment = async () => {
        const payload = { memberId: parseInt(memberId, 10), amount: Math.round(parseThousands(amount)), paidAt, note };
        const url = editingPayment ? withId(apiEndpoints.payment, editingPayment.id) : apiEndpoints.payments;
        if (await request(url, 'POST', payload)) {
            const memberName = state.members.find((member) => member.id === payload.memberId)?.name ?? '';
            onSuccess(editingPayment ? 'Zahlung geändert.' : `Zahlung über ${formatIsk(payload.amount)} ISK von ${memberName} erfasst.`);
            resetForm();
        }
    };

    const rate = state.rate.current;

    return (
        <div id="station-fee-payment-form" className="flex flex-col gap-3 bg-black/20 border border-white/5 rounded-lg p-4 mb-6">
            <div className="text-sm font-semibold text-white">{editingPayment ? 'Zahlung bearbeiten' : 'Zahlung erfassen'}</div>
            <div className="flex flex-wrap items-center gap-2">
                <select className={`${inputClass} cursor-pointer`} value={memberId} onChange={(event) => setMemberId(event.target.value)}>
                    <option value="">Member wählen</option>
                    {state.members.map((member) => (
                        <option key={member.id} value={member.id}>{member.name}</option>
                    ))}
                </select>
                <input
                    type="text"
                    inputMode="numeric"
                    placeholder="Betrag in ISK"
                    className={`${inputClass} w-44 text-right`}
                    value={amount}
                    onChange={(event) => setAmount(formatThousands(event.target.value))}
                />
                <input type="date" className={inputClass} value={paidAt} onChange={(event) => setPaidAt(event.target.value)} />
                <input
                    type="text"
                    placeholder="Notiz (optional)"
                    maxLength={255}
                    className={`${inputClass} flex-1 min-w-[200px]`}
                    value={note}
                    onChange={(event) => setNote(event.target.value)}
                />
            </div>
            <div className="flex flex-wrap items-center gap-2">
                {rate > 0 && [1, 3, 6, 12].map((monthCount) => (
                    <button
                        key={monthCount}
                        type="button"
                        className={secondaryButtonClass}
                        onClick={() => setAmount(formatThousands(rate * monthCount))}
                    >
                        {monthCount} {monthCount === 1 ? 'Monat' : 'Monate'}
                    </button>
                ))}
                <div className="flex-1" />
                {(editingPayment || memberId || amount) && (
                    <button type="button" className={secondaryButtonClass} onClick={resetForm}>
                        Abbrechen
                    </button>
                )}
                <button
                    type="button"
                    className={primaryButtonClass}
                    disabled={isBusy || memberId === '' || parseThousands(amount) === 0 || paidAt === ''}
                    onClick={savePayment}
                >
                    {editingPayment ? 'Speichern' : 'Erfassen'}
                </button>
            </div>
        </div>
    );
}

export default function StationFeePayments({ state, canManage, isBusy, apiEndpoints, request, paymentRequest, onSuccess }: StationFeePaymentsProps) {
    const [editingPayment, setEditingPayment] = useState<StationFeePayment | null>(null);
    const [memberFilter, setMemberFilter] = useState('');

    const visiblePayments = memberFilter === ''
        ? state.payments
        : state.payments.filter((payment) => String(payment.memberId) === memberFilter);

    const deletePayment = async (payment: StationFeePayment) => {
        if (!window.confirm(`Zahlung über ${formatIsk(payment.amount)} ISK von ${payment.memberName} vom ${formatDate(payment.paidAt)} löschen?`)) {
            return;
        }
        if (await request(withId(apiEndpoints.payment, payment.id), 'DELETE')) {
            onSuccess('Zahlung gelöscht.');
        }
    };

    return (
        <div className={cardClass}>
            <div className="flex flex-wrap items-center justify-between gap-4 mb-4">
                <div>
                    <h2 className="text-xl font-bold text-white tracking-wide">Zahlungen {state.year}</h2>
                    <p className="text-xs text-eve-muted">Alle gebuchten Zahlungen, neueste zuerst.</p>
                </div>
                <select className={`${inputClass} cursor-pointer`} value={memberFilter} onChange={(event) => setMemberFilter(event.target.value)}>
                    <option value="">Alle Member</option>
                    {state.members.map((member) => (
                        <option key={member.id} value={member.id}>{member.name}</option>
                    ))}
                </select>
            </div>

            {canManage && state.members.length > 0 && (
                <PaymentForm
                    state={state}
                    isBusy={isBusy}
                    apiEndpoints={apiEndpoints}
                    request={request}
                    paymentRequest={paymentRequest}
                    editingPayment={editingPayment}
                    onDone={() => setEditingPayment(null)}
                    onSuccess={onSuccess}
                />
            )}

            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-[11px] uppercase tracking-wider text-eve-muted border-b border-white/10">
                            <th className="py-2 pr-4">Datum</th>
                            <th className="py-2 pr-4">Member</th>
                            <th className="py-2 pr-4 text-right">Betrag</th>
                            <th className="py-2 pr-4">Notiz</th>
                            <th className="py-2 pr-4">Erfasst</th>
                            {canManage && <th className="py-2 text-right">Aktionen</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {visiblePayments.length === 0 && (
                            <tr>
                                <td colSpan={canManage ? 6 : 5} className="py-8 text-center text-eve-muted italic">
                                    Keine Zahlungen in {state.year}.
                                </td>
                            </tr>
                        )}
                        {visiblePayments.map((payment) => (
                            <tr key={payment.id} className="border-b border-white/5">
                                <td className="py-2 pr-4 text-eve-text whitespace-nowrap">{formatDate(payment.paidAt)}</td>
                                <td className="py-2 pr-4 text-white font-medium">{payment.memberName}</td>
                                <td className={`py-2 pr-4 text-right whitespace-nowrap font-semibold ${payment.amount < 0 ? 'text-red-300' : 'text-emerald-300'}`}>
                                    {formatIsk(payment.amount)} ISK
                                </td>
                                <td className="py-2 pr-4 text-eve-text">{payment.note}</td>
                                <td className="py-2 pr-4 text-xs text-eve-muted whitespace-nowrap">
                                    {SOURCE_LABELS[payment.source]}{payment.createdBy ? ` von ${payment.createdBy}` : ''}, {payment.createdAt}
                                </td>
                                {canManage && (
                                    <td className="py-2 text-right whitespace-nowrap">
                                        <div className="inline-flex gap-2">
                                            <button
                                                type="button"
                                                className={secondaryButtonClass}
                                                disabled={isBusy}
                                                onClick={() => {
                                                    setEditingPayment(payment);
                                                    document.getElementById('station-fee-payment-form')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                                }}
                                            >
                                                Bearbeiten
                                            </button>
                                            <button type="button" className={dangerButtonClass} disabled={isBusy} onClick={() => deletePayment(payment)}>
                                                Löschen
                                            </button>
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
