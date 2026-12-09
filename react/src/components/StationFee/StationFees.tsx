import React, { useCallback, useState } from 'react';
import { StationFeeEndpoints, StationFeeRequest, StationFeeState } from './types';
import StationFeeSummary from './StationFeeSummary';
import StationFeeMemberTable from './StationFeeMemberTable';
import StationFeeYearMatrix from './StationFeeYearMatrix';
import StationFeePayments from './StationFeePayments';

interface StationFeesProps {
    initialState: StationFeeState;
    canManage: boolean;
    apiEndpoints: StationFeeEndpoints;
}

export default function StationFees({ initialState, canManage, apiEndpoints }: StationFeesProps) {
    const [state, setState] = useState<StationFeeState>(initialState);
    const [isBusy, setIsBusy] = useState(false);
    const [feedback, setFeedback] = useState<{ type: 'success' | 'error'; text: string } | null>(null);
    // Key forces the form to react to repeated clicks on the same member
    const [paymentRequest, setPaymentRequest] = useState<{ memberId: number; key: number } | null>(null);

    const showFeedback = (type: 'success' | 'error', text: string) => {
        setFeedback({ type, text });
        setTimeout(() => setFeedback(null), 4000);
    };

    const request: StationFeeRequest = useCallback(async (url, method, body) => {
        setIsBusy(true);
        try {
            const year = state.year;
            const target = method === 'POST' ? url : `${url}${url.includes('?') ? '&' : '?'}year=${year}`;
            const response = await fetch(target, {
                method,
                headers: { 'Content-Type': 'application/json' },
                body: method === 'POST' ? JSON.stringify({ ...body, year }) : undefined,
            });
            const data = await response.json();
            if (!response.ok) {
                showFeedback('error', data.error || 'Die Aktion ist fehlgeschlagen.');
                return false;
            }
            setState(data);
            return true;
        } catch (error: any) {
            showFeedback('error', error.message || 'Die Aktion ist fehlgeschlagen.');
            return false;
        } finally {
            setIsBusy(false);
        }
    }, [state.year]);

    const changeYear = async (year: number) => {
        setIsBusy(true);
        try {
            const response = await fetch(`${apiEndpoints.state}?year=${year}`);
            setState(await response.json());
        } catch (error: any) {
            showFeedback('error', error.message || 'Laden fehlgeschlagen.');
        } finally {
            setIsBusy(false);
        }
    };

    const startPayment = (memberId: number) => {
        setPaymentRequest({ memberId, key: Date.now() });
        document.getElementById('station-fee-payment-form')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    };

    return (
        <div className="flex flex-col gap-8">
            {feedback && (
                <div className={`border rounded-lg p-4 text-sm ${feedback.type === 'success'
                    ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-300'
                    : 'bg-red-500/10 border-red-500/30 text-red-300'}`}
                >
                    {feedback.text}
                </div>
            )}

            <StationFeeSummary
                state={state}
                canManage={canManage}
                isBusy={isBusy}
                apiEndpoints={apiEndpoints}
                request={request}
                onSuccess={(text) => showFeedback('success', text)}
            />

            <StationFeeMemberTable
                state={state}
                canManage={canManage}
                isBusy={isBusy}
                apiEndpoints={apiEndpoints}
                request={request}
                onStartPayment={startPayment}
                onSuccess={(text) => showFeedback('success', text)}
            />

            <StationFeeYearMatrix state={state} isBusy={isBusy} onChangeYear={changeYear} />

            <StationFeePayments
                state={state}
                canManage={canManage}
                isBusy={isBusy}
                apiEndpoints={apiEndpoints}
                request={request}
                paymentRequest={paymentRequest}
                onSuccess={(text) => showFeedback('success', text)}
            />
        </div>
    );
}
