import React from 'react';
import { addMonths, formatMonth, inputClass } from './types';

interface MonthSelectProps {
    value: string;
    onChange: (month: string) => void;
    centerMonth: string;
    /** Label of an empty option (e.g. "offen"); without it a month is required. */
    emptyLabel?: string;
    monthsBack?: number;
    monthsAhead?: number;
}

/** Month picker as select, because Firefox has no native month input. */
export default function MonthSelect({ value, onChange, centerMonth, emptyLabel, monthsBack = 36, monthsAhead = 24 }: MonthSelectProps) {
    const options: string[] = [];
    for (let offset = monthsAhead; offset >= -monthsBack; offset--) {
        options.push(addMonths(centerMonth, offset));
    }
    if (value && !options.includes(value)) {
        options.push(value);
        options.sort().reverse();
    }

    return (
        <select className={`${inputClass} cursor-pointer`} value={value} onChange={(event) => onChange(event.target.value)}>
            {emptyLabel !== undefined && <option value="">{emptyLabel}</option>}
            {options.map((month) => (
                <option key={month} value={month}>
                    {formatMonth(month)}
                </option>
            ))}
        </select>
    );
}
