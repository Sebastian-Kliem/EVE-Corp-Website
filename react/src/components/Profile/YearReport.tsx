import React, { useEffect, useMemo, useState } from 'react';
import BarChart, { BarSeries } from '../Chart/BarChart';
import PieChart, { PieSlice } from '../Chart/PieChart';
import StatTile from '../Chart/StatTile';
import { formatIsk, formatIskShort, MONTH_LABELS } from '../../utils/iskFormat';
import { CATEGORY_COLORS, CATEGORY_NAMES } from '../../utils/performanceCategories';

type CategoryValues = Record<string, number>;

interface MonthEntry {
    month: number;
    total: number;
    byCategory: CategoryValues;
}

interface ItemEntry {
    typeId: number;
    typeName: string;
    category: string;
    quantity: number;
    total: number;
}

interface CharacterEntry {
    name: string;
    total: number;
    byCategory: CategoryValues;
}

interface YearReportData {
    year: number;
    total: number;
    byCategory: CategoryValues;
    months: MonthEntry[];
    topItems: ItemEntry[];
    characters: CharacterEntry[];
    bestDay: { date: string; total: number } | null;
    activeDays: number;
    dataSince: string | null;
}

interface YearReportProps {
    availableYears: number[];
    currentYear: number;
    apiDataUrl: string;
    performanceUrl: string;
    imagePaths: { types: string };
}

type CategoryView = 'bars' | 'pie' | 'months';

const CATEGORY_VIEWS: Array<{ key: CategoryView; label: string }> = [
    { key: 'bars', label: 'Balken' },
    { key: 'pie', label: 'Kuchen' },
    { key: 'months', label: 'Pro Monat' },
];

const CATEGORY_ORDER = ['gas', 'ore_ice', 'blue_loot', 'abyss_loot', 'hacking_salvage', 'wallet_rewards', 'other', 'ship_losses'];

export default function YearReport({ availableYears, currentYear, apiDataUrl, performanceUrl, imagePaths }: YearReportProps) {
    const [selectedYear, setSelectedYear] = useState<number>(currentYear);
    const [report, setReport] = useState<YearReportData | null>(null);
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [categoryView, setCategoryView] = useState<CategoryView>('bars');

    useEffect(() => {
        setIsLoading(true);
        setError(null);
        fetch(apiDataUrl.replace(/\/2000$/, `/${selectedYear}`))
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                return response.json();
            })
            .then(setReport)
            .catch(fetchError => setError(`Auswertung konnte nicht geladen werden (${fetchError.message}).`))
            .finally(() => setIsLoading(false));
    }, [apiDataUrl, selectedYear]);

    const chartSeries = useMemo<BarSeries[]>(() => {
        if (!report) {
            return [];
        }
        const series: BarSeries[] = [];
        for (const category of CATEGORY_ORDER) {
            const values = report.months.map(month => month.byCategory[category] ?? 0);
            if (values.some(value => value !== 0)) {
                series.push({ key: category, label: CATEGORY_NAMES[category] ?? category, color: CATEGORY_COLORS[category] ?? '#888888', values });
            }
        }
        return series;
    }, [report]);

    const pieSlices = useMemo<PieSlice[]>(() => {
        if (!report) {
            return [];
        }
        const slices: PieSlice[] = [];
        for (const category of CATEGORY_ORDER) {
            const value = report.byCategory[category] ?? 0;
            if (value > 0) {
                slices.push({ key: category, label: CATEGORY_NAMES[category] ?? category, color: CATEGORY_COLORS[category] ?? '#888888', value });
            }
        }
        slices.sort((left, right) => right.value - left.value);
        return slices;
    }, [report]);

    const bestMonth = useMemo(() => {
        if (!report) {
            return null;
        }
        let best: MonthEntry | null = null;
        for (const month of report.months) {
            if (month.total !== 0 && (best === null || month.total > best.total)) {
                best = month;
            }
        }
        return best;
    }, [report]);

    const grossIncome = useMemo(() => {
        if (!report) {
            return 0;
        }
        let sum = 0;
        for (const category of CATEGORY_ORDER) {
            sum += Math.max(report.byCategory[category] ?? 0, 0);
        }
        return sum;
    }, [report]);

    return (
        <div className="w-full">
            <div className="flex flex-wrap gap-3 items-center mb-6">
                <label className="flex gap-2 items-center text-xs text-eve-muted">
                    Jahr:
                    <select
                        value={selectedYear}
                        onChange={event => setSelectedYear(parseInt(event.target.value, 10))}
                        className="rounded px-2.5 py-1 text-xs border border-eve-border text-eve-text bg-[#0f172a59] focus:outline-none focus:border-eve-primary"
                    >
                        {availableYears.map(year => <option key={year} value={year} style={{ background: '#101525' }}>{year}</option>)}
                    </select>
                </label>
                {report?.dataSince && (
                    <span className="text-xs text-eve-muted">
                        Daten erfasst seit {new Date(report.dataSince).toLocaleDateString('de-DE')}. Einzelne Buchungen ausblenden oder ergänzen: <a href={performanceUrl} className="text-eve-primary hover:underline">Ertragsjournal</a>
                    </span>
                )}
            </div>

            {error && <div className="mb-4 p-3 rounded border border-red-500/40 text-red-300 text-sm">{error}</div>}
            {isLoading && <div className="p-6 text-center text-eve-muted text-sm">Lade Jahresauswertung...</div>}

            {!isLoading && report && (
                <>
                    <div className="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-6">
                        <StatTile label={`Gewinn ${report.year}`} color="var(--theme-primary)" value={formatIskShort(report.total)} title={formatIsk(report.total)} hint="netto nach Schiffsverlusten" />
                        <StatTile label="Bester Monat" color="#3ab0ff" value={bestMonth ? formatIskShort(bestMonth.total) : '-'} hint={bestMonth ? MONTH_LABELS[bestMonth.month - 1] : 'Keine Daten'} />
                        <StatTile
                            label="Bester Tag"
                            color="#00ffaa"
                            value={report.bestDay ? formatIskShort(report.bestDay.total) : '-'}
                            hint={report.bestDay ? new Date(report.bestDay.date).toLocaleDateString('de-DE') : 'Keine Daten'}
                        />
                        <StatTile
                            label="Pro aktivem Tag"
                            color="#ffaa00"
                            value={report.activeDays > 0 ? formatIskShort(report.total / report.activeDays) : '-'}
                            hint={`${report.activeDays} Tage mit Erträgen`}
                        />
                        <StatTile label="Schiffsverluste" color={CATEGORY_COLORS.ship_losses} value={formatIskShort(report.byCategory.ship_losses ?? 0)} title={formatIsk(report.byCategory.ship_losses ?? 0)} hint="im Gewinn enthalten" />
                    </div>

                    <div className="bg-eve-card border border-eve-border shadow-eve p-5 rounded-lg mb-6">
                        <div className="flex flex-wrap gap-3 items-center justify-between mb-4">
                            <h3 className="text-sm font-semibold text-eve-muted">Erträge {report.year} nach Kategorie</h3>
                            <div className="flex rounded border border-eve-border overflow-hidden text-xs">
                                {CATEGORY_VIEWS.map(view => (
                                    <button
                                        key={view.key}
                                        type="button"
                                        onClick={() => setCategoryView(view.key)}
                                        className={`px-3 py-1.5 transition-colors ${categoryView === view.key ? 'bg-eve-primary/20 text-white' : 'text-eve-muted hover:text-white'}`}
                                    >
                                        {view.label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        {categoryView === 'bars' && <CategoryBars report={report} grossIncome={grossIncome} />}
                        {categoryView === 'pie' && (
                            pieSlices.length > 0
                                ? <PieChart slices={pieSlices} centerLabel="Brutto-Erträge" />
                                : <p className="text-sm text-eve-muted">Keine Erträge in diesem Jahr.</p>
                        )}
                        {categoryView === 'months' && (
                            chartSeries.length > 0
                                ? <BarChart labels={MONTH_LABELS} series={chartSeries} mode="stacked" height={300} />
                                : <p className="text-sm text-eve-muted">Keine Erträge in diesem Jahr.</p>
                        )}

                        <div className="flex flex-wrap gap-x-6 gap-y-1 border-t border-eve-border mt-4 pt-3 text-xs">
                            <span className="text-eve-muted">Brutto-Erträge: <span className="font-mono text-white" title={formatIsk(grossIncome)}>{formatIskShort(grossIncome)}</span></span>
                            <span className="text-eve-muted">Schiffsverluste: <span className="font-mono" style={{ color: '#ff6b8b' }} title={formatIsk(report.byCategory.ship_losses ?? 0)}>{formatIskShort(report.byCategory.ship_losses ?? 0)}</span></span>
                            <span className="text-eve-muted">Netto: <span className="font-mono font-bold" style={{ color: report.total >= 0 ? '#00ffaa' : '#ff6b8b' }} title={formatIsk(report.total)}>{formatIskShort(report.total)}</span></span>
                        </div>
                    </div>

                    <div className="bg-eve-card border border-eve-border shadow-eve p-5 rounded-lg mb-6">
                        <h3 className="text-sm font-semibold text-eve-muted mb-4">Nach Charakter</h3>
                        <div className="space-y-3">
                            {report.characters.map(character => (
                                <CharacterBar key={character.name} character={character} maxTotal={report.characters[0]?.total ?? 0} />
                            ))}
                            {report.characters.length === 0 && <p className="text-sm text-eve-muted">Keine Daten.</p>}
                        </div>
                    </div>

                    <div className="bg-eve-card border border-eve-border shadow-eve rounded-lg overflow-x-auto">
                        <h3 className="text-sm font-semibold text-eve-muted p-5 pb-2">Top-Erträge nach Item</h3>
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-xs uppercase text-eve-muted border-b border-eve-border">
                                    <th className="p-3 text-left">Item</th>
                                    <th className="p-3 text-left">Kategorie</th>
                                    <th className="p-3 text-right">Menge</th>
                                    <th className="p-3 text-right">Wert</th>
                                </tr>
                            </thead>
                            <tbody>
                                {report.topItems.map(item => (
                                    <tr key={`${item.category}-${item.typeName}`} className="border-b border-eve-border/40">
                                        <td className="p-3">
                                            <div className="flex items-center gap-2">
                                                {item.typeId > 0
                                                    ? <img src={imagePaths.types.replace('12345', String(item.typeId))} alt="" className="w-7 h-7 rounded" loading="lazy" />
                                                    : <span className="w-7 h-7"></span>}
                                                <span className="text-white">{item.typeName}</span>
                                            </div>
                                        </td>
                                        <td className="p-3">
                                            <span
                                                className="px-2 py-0.5 rounded text-xs"
                                                style={{ backgroundColor: `${CATEGORY_COLORS[item.category]}20`, color: CATEGORY_COLORS[item.category], border: `1px solid ${CATEGORY_COLORS[item.category]}40` }}
                                            >
                                                {CATEGORY_NAMES[item.category] ?? item.category}
                                            </span>
                                        </td>
                                        <td className="p-3 text-right font-mono text-eve-muted">{item.category === 'wallet_rewards' ? `${item.quantity.toLocaleString('de-DE')}x` : item.quantity.toLocaleString('de-DE')}</td>
                                        <td className="p-3 text-right font-mono text-white" title={formatIsk(item.total)}>{formatIskShort(item.total)}</td>
                                    </tr>
                                ))}
                                {report.topItems.length === 0 && (
                                    <tr><td colSpan={4} className="p-6 text-center text-eve-muted">Keine Erträge in diesem Jahr.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </div>
    );
}

function CategoryBars({ report, grossIncome }: { report: YearReportData; grossIncome: number }) {
    const categories: string[] = [];
    for (const category of CATEGORY_ORDER) {
        if ((report.byCategory[category] ?? 0) !== 0) {
            categories.push(category);
        }
    }
    // Income sorted by value, ship losses always last
    categories.sort((left, right) => {
        if (left === 'ship_losses' || right === 'ship_losses') {
            return left === 'ship_losses' ? 1 : -1;
        }
        return (report.byCategory[right] ?? 0) - (report.byCategory[left] ?? 0);
    });

    if (categories.length === 0) {
        return <p className="text-sm text-eve-muted">Keine Erträge in diesem Jahr.</p>;
    }

    return (
        <div className="space-y-3">
            {categories.map(category => {
                const value = report.byCategory[category] ?? 0;
                const share = grossIncome > 0 ? (Math.abs(value) / grossIncome) * 100 : 0;
                return (
                    <div key={category}>
                        <div className="flex justify-between text-xs mb-1">
                            <span className="text-white">{CATEGORY_NAMES[category] ?? category}</span>
                            <span className="font-mono" title={formatIsk(value)} style={{ color: value < 0 ? '#ff6b8b' : 'white' }}>
                                {formatIskShort(value)} <span className="text-eve-muted">({share.toLocaleString('de-DE', { maximumFractionDigits: 1 })} %)</span>
                            </span>
                        </div>
                        <div className="h-2.5 rounded bg-white/5 overflow-hidden">
                            <div className="h-full rounded" style={{ width: `${Math.min(share, 100)}%`, backgroundColor: CATEGORY_COLORS[category] ?? '#888888' }}></div>
                        </div>
                    </div>
                );
            })}
            <p className="text-[11px] text-eve-muted">Anteile bezogen auf die Brutto-Erträge; Verluste im Verhältnis dazu.</p>
        </div>
    );
}

function CharacterBar({ character, maxTotal }: { character: CharacterEntry; maxTotal: number }) {
    const positiveTotal = CATEGORY_ORDER.reduce((sum, category) => sum + Math.max(character.byCategory[category] ?? 0, 0), 0);
    const barWidth = maxTotal > 0 ? Math.max((character.total / maxTotal) * 100, 0) : 0;

    return (
        <div>
            <div className="flex justify-between text-xs mb-1">
                <span className="text-white">{character.name}</span>
                <span className="font-mono text-white" title={formatIsk(character.total)}>{formatIskShort(character.total)}</span>
            </div>
            <div className="h-2 rounded bg-white/5 overflow-hidden">
                <div className="h-full flex" style={{ width: `${Math.min(barWidth, 100)}%` }}>
                    {CATEGORY_ORDER.filter(category => (character.byCategory[category] ?? 0) > 0).map(category => (
                        <div
                            key={category}
                            title={`${CATEGORY_NAMES[category]}: ${formatIskShort(character.byCategory[category])}`}
                            style={{ width: `${(character.byCategory[category] / positiveTotal) * 100}%`, backgroundColor: CATEGORY_COLORS[category] }}
                        ></div>
                    ))}
                </div>
            </div>
        </div>
    );
}
