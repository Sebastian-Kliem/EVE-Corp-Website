import React, { useMemo, useState } from 'react';
import { formatIsk, formatIskShort } from '../../utils/iskFormat';

export interface BarSeries {
    key: string;
    label: string;
    color: string;
    values: number[];
}

interface BarChartProps {
    labels: string[];
    series: BarSeries[];
    // stacked: series sum up per column (negative values stack downwards), grouped: series side by side
    mode?: 'stacked' | 'grouped';
    height?: number;
    showTotal?: boolean;
}

const VIEW_WIDTH = 900;
const PADDING_LEFT = 80;
const PADDING_RIGHT = 16;
const PADDING_TOP = 16;
const PADDING_BOTTOM = 32;
const GRID_LINE_COUNT = 4;

interface BarRect {
    key: string;
    x: number;
    y: number;
    width: number;
    height: number;
    color: string;
}

export default function BarChart({ labels, series, mode = 'stacked', height = 280, showTotal = true }: BarChartProps) {
    const [hoveredIndex, setHoveredIndex] = useState<number | null>(null);

    const layout = useMemo(() => {
        const columnCount = labels.length;
        let maxValue = 0;
        let minValue = 0;
        for (let index = 0; index < columnCount; index++) {
            let positiveSum = 0;
            let negativeSum = 0;
            for (const entry of series) {
                const value = entry.values[index] ?? 0;
                if (mode === 'grouped') {
                    maxValue = Math.max(maxValue, value);
                    minValue = Math.min(minValue, value);
                } else if (value >= 0) {
                    positiveSum += value;
                } else {
                    negativeSum += value;
                }
            }
            maxValue = Math.max(maxValue, positiveSum);
            minValue = Math.min(minValue, negativeSum);
        }
        if (maxValue === minValue) {
            maxValue = 1;
        }
        // Round the axis to readable steps like 1, 2, 2.5 or 5 times a power of ten
        const gridStep = niceStep((maxValue - minValue) / GRID_LINE_COUNT);
        maxValue = Math.ceil(maxValue / gridStep) * gridStep;
        minValue = Math.floor(minValue / gridStep) * gridStep;

        const plotHeight = height - PADDING_TOP - PADDING_BOTTOM;
        const plotWidth = VIEW_WIDTH - PADDING_LEFT - PADDING_RIGHT;
        const range = maxValue - minValue;
        const valueToY = (value: number) => PADDING_TOP + ((maxValue - value) / range) * plotHeight;
        const columnWidth = plotWidth / Math.max(columnCount, 1);
        const barAreaWidth = columnWidth * 0.7;

        const rects: BarRect[] = [];
        for (let index = 0; index < columnCount; index++) {
            const columnStart = PADDING_LEFT + index * columnWidth + (columnWidth - barAreaWidth) / 2;
            let positiveBase = 0;
            let negativeBase = 0;
            series.forEach((entry, seriesIndex) => {
                const value = entry.values[index] ?? 0;
                if (value === 0) {
                    return;
                }
                if (mode === 'grouped') {
                    const barWidth = barAreaWidth / series.length;
                    const top = valueToY(Math.max(value, 0));
                    const bottom = valueToY(Math.min(value, 0));
                    rects.push({ key: `${entry.key}-${index}`, x: columnStart + seriesIndex * barWidth, y: top, width: barWidth - 2, height: Math.max(bottom - top, 1), color: entry.color });
                    return;
                }
                const start = value >= 0 ? positiveBase : negativeBase;
                const end = start + value;
                if (value >= 0) {
                    positiveBase = end;
                } else {
                    negativeBase = end;
                }
                const top = valueToY(Math.max(start, end));
                const bottom = valueToY(Math.min(start, end));
                rects.push({ key: `${entry.key}-${index}`, x: columnStart, y: top, width: barAreaWidth, height: Math.max(bottom - top, 1), color: entry.color });
            });
        }

        const gridLines: Array<{ y: number; value: number }> = [];
        for (let value = minValue; value <= maxValue + gridStep / 2; value += gridStep) {
            gridLines.push({ y: valueToY(value), value });
        }

        return { rects, gridLines, columnWidth, zeroY: valueToY(0) };
    }, [labels, series, mode, height]);

    const hoveredTotal = hoveredIndex === null ? 0 : series.reduce((sum, entry) => sum + (entry.values[hoveredIndex] ?? 0), 0);

    return (
        <div className="relative w-full">
            <svg viewBox={`0 0 ${VIEW_WIDTH} ${height}`} width="100%" preserveAspectRatio="xMidYMid meet" onMouseLeave={() => setHoveredIndex(null)}>
                {layout.gridLines.map((line, index) => (
                    <g key={index}>
                        <line x1={PADDING_LEFT} y1={line.y} x2={VIEW_WIDTH - PADDING_RIGHT} y2={line.y} stroke="rgba(0, 240, 255, 0.08)" strokeDasharray="3,3" />
                        <text x={PADDING_LEFT - 8} y={line.y + 4} fill="var(--theme-text-muted)" fontSize="11" textAnchor="end">{formatIskShort(line.value)}</text>
                    </g>
                ))}
                <line x1={PADDING_LEFT} y1={layout.zeroY} x2={VIEW_WIDTH - PADDING_RIGHT} y2={layout.zeroY} stroke="rgba(255, 255, 255, 0.25)" />

                {hoveredIndex !== null && (
                    <rect x={PADDING_LEFT + hoveredIndex * layout.columnWidth} y={PADDING_TOP} width={layout.columnWidth} height={height - PADDING_TOP - PADDING_BOTTOM} fill="rgba(255, 255, 255, 0.04)" />
                )}

                {layout.rects.map(rect => (
                    <rect key={rect.key} x={rect.x} y={rect.y} width={rect.width} height={rect.height} fill={rect.color} rx="1.5" />
                ))}

                {labels.map((label, index) => (
                    <g key={label + index}>
                        <text x={PADDING_LEFT + (index + 0.5) * layout.columnWidth} y={height - 10} fill="var(--theme-text-muted)" fontSize="11" textAnchor="middle">{label}</text>
                        <rect
                            x={PADDING_LEFT + index * layout.columnWidth}
                            y={PADDING_TOP}
                            width={layout.columnWidth}
                            height={height - PADDING_TOP - PADDING_BOTTOM}
                            fill="transparent"
                            onMouseEnter={() => setHoveredIndex(index)}
                        />
                    </g>
                ))}
            </svg>

            {hoveredIndex !== null && (
                <div
                    className="absolute top-2 pointer-events-none bg-[#0b1020f2] border border-eve-border rounded px-3 py-2 text-xs shadow-eve z-10 min-w-[180px]"
                    style={{
                        left: `${((PADDING_LEFT + (hoveredIndex + 0.5) * layout.columnWidth) / VIEW_WIDTH) * 100}%`,
                        transform: hoveredIndex > labels.length / 2 ? 'translateX(-105%)' : 'translateX(5%)',
                    }}
                >
                    <div className="font-bold text-white mb-1">{labels[hoveredIndex]}</div>
                    {series.filter(entry => (entry.values[hoveredIndex] ?? 0) !== 0).map(entry => (
                        <div key={entry.key} className="flex justify-between gap-4">
                            <span className="flex items-center gap-1.5 text-eve-muted">
                                <span className="inline-block w-2 h-2 rounded-sm" style={{ backgroundColor: entry.color }}></span>
                                {entry.label}
                            </span>
                            <span className="font-mono text-white">{formatIskShort(entry.values[hoveredIndex] ?? 0)}</span>
                        </div>
                    ))}
                    {showTotal && (
                        <div className="flex justify-between gap-4 border-t border-eve-border mt-1 pt-1">
                            <span className="text-eve-muted">Summe</span>
                            <span className="font-mono font-bold" title={formatIsk(hoveredTotal)} style={{ color: hoveredTotal >= 0 ? '#00ffaa' : '#ff6b8b' }}>{formatIskShort(hoveredTotal)}</span>
                        </div>
                    )}
                </div>
            )}

            <div className="flex flex-wrap gap-x-4 gap-y-1 mt-2 text-xs text-eve-muted">
                {series.map(entry => (
                    <span key={entry.key} className="flex items-center gap-1.5">
                        <span className="inline-block w-2.5 h-2.5 rounded-sm" style={{ backgroundColor: entry.color }}></span>
                        {entry.label}
                    </span>
                ))}
            </div>
        </div>
    );
}

function niceStep(roughStep: number): number {
    const magnitude = Math.pow(10, Math.floor(Math.log10(roughStep)));
    for (const factor of [1, 2, 2.5, 5, 10]) {
        if (factor * magnitude >= roughStep) {
            return factor * magnitude;
        }
    }
    return 10 * magnitude;
}
