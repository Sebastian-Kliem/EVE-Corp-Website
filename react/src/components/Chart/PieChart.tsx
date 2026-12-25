import React, { useMemo, useState } from 'react';
import { formatIsk, formatIskShort } from '../../utils/iskFormat';

export interface PieSlice {
    key: string;
    label: string;
    color: string;
    value: number;
}

interface PieChartProps {
    slices: PieSlice[];
    centerLabel?: string;
    size?: number;
}

const OUTER_RADIUS = 100;
const INNER_RADIUS = 62;

interface SlicePath {
    slice: PieSlice;
    path: string;
    share: number;
}

// Donut chart; only positive values are drawn
export default function PieChart({ slices, centerLabel = 'Summe', size = 260 }: PieChartProps) {
    const [hoveredKey, setHoveredKey] = useState<string | null>(null);

    const { paths, total } = useMemo(() => {
        let sum = 0;
        for (const slice of slices) {
            sum += Math.max(slice.value, 0);
        }
        const result: SlicePath[] = [];
        let startAngle = 0;
        for (const slice of slices) {
            if (slice.value <= 0 || sum <= 0) {
                continue;
            }
            const share = slice.value / sum;
            const endAngle = startAngle + share * Math.PI * 2;
            result.push({ slice, path: describeDonutSegment(startAngle, endAngle), share });
            startAngle = endAngle;
        }
        return { paths: result, total: sum };
    }, [slices]);

    const hovered = paths.find(entry => entry.slice.key === hoveredKey) ?? null;

    return (
        <div className="flex flex-col md:flex-row items-center gap-6">
            <svg viewBox="-110 -110 220 220" width={size} height={size} className="shrink-0" onMouseLeave={() => setHoveredKey(null)}>
                {paths.map(entry => (
                    <path
                        key={entry.slice.key}
                        d={entry.path}
                        fill={entry.slice.color}
                        stroke="#0f1523"
                        strokeWidth="1.5"
                        opacity={hoveredKey === null || hoveredKey === entry.slice.key ? 1 : 0.35}
                        onMouseEnter={() => setHoveredKey(entry.slice.key)}
                    >
                        <title>{`${entry.slice.label}: ${formatIsk(entry.slice.value)}`}</title>
                    </path>
                ))}
                <text x="0" y="-6" textAnchor="middle" fontSize="11" fill="var(--theme-text-muted)">{hovered ? hovered.slice.label : centerLabel}</text>
                <text x="0" y="14" textAnchor="middle" fontSize="18" fontWeight="bold" fill="white">{formatIskShort(hovered ? hovered.slice.value : total)}</text>
                {hovered && (
                    <text x="0" y="32" textAnchor="middle" fontSize="11" fill="var(--theme-text-muted)">{formatShare(hovered.share)}</text>
                )}
            </svg>

            <div className="w-full space-y-1.5">
                {paths.map(entry => (
                    <div
                        key={entry.slice.key}
                        className={`flex items-center justify-between gap-4 text-xs rounded px-2 py-1 ${hoveredKey === entry.slice.key ? 'bg-white/5' : ''}`}
                        onMouseEnter={() => setHoveredKey(entry.slice.key)}
                        onMouseLeave={() => setHoveredKey(null)}
                    >
                        <span className="flex items-center gap-2 text-white">
                            <span className="inline-block w-2.5 h-2.5 rounded-sm" style={{ backgroundColor: entry.slice.color }}></span>
                            {entry.slice.label}
                        </span>
                        <span className="font-mono text-white" title={formatIsk(entry.slice.value)}>
                            {formatIskShort(entry.slice.value)} <span className="text-eve-muted">({formatShare(entry.share)})</span>
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

function formatShare(share: number): string {
    return `${(share * 100).toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} %`;
}

function polarPoint(radius: number, angle: number): string {
    // Angle 0 points upwards, clockwise
    return `${(radius * Math.sin(angle)).toFixed(3)} ${(-radius * Math.cos(angle)).toFixed(3)}`;
}

function describeDonutSegment(startAngle: number, endAngle: number): string {
    // A full circle cannot be drawn as one arc, so it is split in two halves
    if (endAngle - startAngle >= Math.PI * 2 - 0.0001) {
        const middle = startAngle + Math.PI;
        return describeDonutSegment(startAngle, middle) + ' ' + describeDonutSegment(middle, endAngle);
    }
    const largeArc = endAngle - startAngle > Math.PI ? 1 : 0;
    return [
        `M ${polarPoint(OUTER_RADIUS, startAngle)}`,
        `A ${OUTER_RADIUS} ${OUTER_RADIUS} 0 ${largeArc} 1 ${polarPoint(OUTER_RADIUS, endAngle)}`,
        `L ${polarPoint(INNER_RADIUS, endAngle)}`,
        `A ${INNER_RADIUS} ${INNER_RADIUS} 0 ${largeArc} 0 ${polarPoint(INNER_RADIUS, startAngle)}`,
        'Z',
    ].join(' ');
}
