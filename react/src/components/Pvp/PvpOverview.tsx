import React, { useEffect, useMemo, useState } from 'react';
import BarChart, { BarSeries } from '../Chart/BarChart';
import StatTile from '../Chart/StatTile';
import { formatIsk, formatIskShort, MONTH_LABELS } from '../../utils/iskFormat';
import KillmailDetailModal from './KillmailDetailModal';
import { ImagePaths, KillmailRow, participantLabel, securityColor } from './pvpShared';

interface PvpOverviewProps {
    characterNames: string[];
    currentYear: number;
    apiDataUrl: string;
    apiKillmailUrl: string;
    imagePaths: ImagePaths;
}

type TypeFilter = 'all' | 'kill' | 'loss';

const KILL_COLOR = '#00ffaa';
const LOSS_COLOR = '#ff6b8b';

export default function PvpOverview({ characterNames, currentYear, apiDataUrl, apiKillmailUrl, imagePaths }: PvpOverviewProps) {
    const [selectedYear, setSelectedYear] = useState<string>(String(currentYear));
    const [availableYears, setAvailableYears] = useState<number[]>([currentYear]);
    const [killmails, setKillmails] = useState<KillmailRow[]>([]);
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [characterFilter, setCharacterFilter] = useState<string>('all');
    const [typeFilter, setTypeFilter] = useState<TypeFilter>('all');
    const [selectedKillmailId, setSelectedKillmailId] = useState<string | null>(null);

    useEffect(() => {
        setIsLoading(true);
        setError(null);
        fetch(`${apiDataUrl}?year=${encodeURIComponent(selectedYear)}`)
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                setKillmails(data.killmails ?? []);
                const years: number[] = data.availableYears ?? [];
                setAvailableYears(years.includes(currentYear) ? years : [currentYear, ...years]);
            })
            .catch(fetchError => setError(`Daten konnten nicht geladen werden (${fetchError.message}).`))
            .finally(() => setIsLoading(false));
    }, [apiDataUrl, selectedYear, currentYear]);

    const characterFiltered = useMemo(() => {
        if (characterFilter === 'all') {
            return killmails;
        }
        return killmails.filter(row => row.ownCharacters.includes(characterFilter));
    }, [killmails, characterFilter]);

    const visibleRows = useMemo(() => {
        if (typeFilter === 'all') {
            return characterFiltered;
        }
        return characterFiltered.filter(row => row.type === typeFilter);
    }, [characterFiltered, typeFilter]);

    const summary = useMemo(() => {
        const result = { killCount: 0, killValue: 0, lossCount: 0, lossValue: 0, unvaluedCount: 0 };
        for (const row of characterFiltered) {
            if (row.value === null) {
                result.unvaluedCount++;
            }
            if (row.type === 'kill') {
                result.killCount++;
                result.killValue += row.value ?? 0;
            } else {
                result.lossCount++;
                result.lossValue += row.value ?? 0;
            }
        }
        return result;
    }, [characterFiltered]);

    const efficiency = summary.killValue + summary.lossValue > 0
        ? (summary.killValue / (summary.killValue + summary.lossValue)) * 100
        : null;

    const chart = useMemo(() => buildMonthlyChart(characterFiltered, selectedYear), [characterFiltered, selectedYear]);
    const visibleSum = visibleRows.reduce((sum, row) => sum + (row.type === 'kill' ? 1 : -1) * (row.value ?? 0), 0);

    return (
        <div className="w-full">
            <div className="flex flex-wrap gap-3 items-center mb-6">
                <FilterSelect label="Jahr" value={selectedYear} onChange={setSelectedYear}>
                    {availableYears.map(year => <option key={year} value={year} style={{ background: '#101525' }}>{year}</option>)}
                    <option value="" style={{ background: '#101525' }}>Alle Jahre</option>
                </FilterSelect>
                <FilterSelect label="Charakter" value={characterFilter} onChange={setCharacterFilter}>
                    <option value="all" style={{ background: '#101525' }}>Alle Charaktere</option>
                    {characterNames.map(name => <option key={name} value={name} style={{ background: '#101525' }}>{name}</option>)}
                </FilterSelect>
                <div className="flex rounded border border-eve-border overflow-hidden text-xs ml-auto">
                    {(['all', 'kill', 'loss'] as TypeFilter[]).map(filter => (
                        <button
                            key={filter}
                            type="button"
                            onClick={() => setTypeFilter(filter)}
                            className={`px-3 py-1.5 transition-colors ${typeFilter === filter ? 'bg-eve-primary/20 text-white' : 'text-eve-muted hover:text-white'}`}
                        >
                            {filter === 'all' ? 'Alle' : filter === 'kill' ? 'Kills' : 'Verluste'}
                        </button>
                    ))}
                </div>
            </div>

            {error && <div className="mb-4 p-3 rounded border border-red-500/40 text-red-300 text-sm">{error}</div>}

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                <StatTile label="Kills" color={KILL_COLOR} value={formatIskShort(summary.killValue)} title={formatIsk(summary.killValue)} hint={`${summary.killCount} Killmails`} />
                <StatTile label="Verluste" color={LOSS_COLOR} value={formatIskShort(summary.lossValue)} title={formatIsk(summary.lossValue)} hint={`${summary.lossCount} Killmails`} />
                <StatTile
                    label="Bilanz"
                    color="var(--theme-primary)"
                    value={formatIskShort(summary.killValue - summary.lossValue)}
                    title={formatIsk(summary.killValue - summary.lossValue)}
                    hint="Zerstört minus verloren"
                />
                <StatTile label="ISK-Effizienz" color="#3ab0ff" value={efficiency === null ? '-' : `${efficiency.toLocaleString('de-DE', { maximumFractionDigits: 1 })} %`} hint="Anteil zerstörter ISK" />
            </div>

            {summary.unvaluedCount > 0 && (
                <p className="text-xs text-eve-muted mb-4">{summary.unvaluedCount} Killmails sind noch nicht bewertet und werden beim nächsten Killmail-Sync nachgetragen.</p>
            )}

            <div className="bg-eve-card border border-eve-border shadow-eve p-5 rounded-lg mb-6">
                <h3 className="text-sm font-semibold text-eve-muted mb-3">Kills und Verluste pro Monat (ISK)</h3>
                {chart.labels.length > 0 ? <BarChart labels={chart.labels} series={chart.series} mode="grouped" showTotal={false} /> : <p className="text-sm text-eve-muted">Keine Daten.</p>}
            </div>

            <div className="bg-eve-card border border-eve-border shadow-eve rounded-lg overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-xs uppercase text-eve-muted border-b border-eve-border">
                            <th className="p-3 text-left">Datum</th>
                            <th className="p-3 text-left">Typ</th>
                            <th className="p-3 text-left">Schiff</th>
                            <th className="p-3 text-left">Opfer</th>
                            <th className="p-3 text-left">Final Blow</th>
                            <th className="p-3 text-left">System</th>
                            <th className="p-3 text-left">Eigene Piloten</th>
                            <th className="p-3 text-right">Wert</th>
                        </tr>
                    </thead>
                    <tbody>
                        {isLoading && (
                            <tr><td colSpan={8} className="p-6 text-center text-eve-muted">Lade Killmails...</td></tr>
                        )}
                        {!isLoading && visibleRows.length === 0 && (
                            <tr><td colSpan={8} className="p-6 text-center text-eve-muted">Keine Killmails im gewählten Zeitraum.</td></tr>
                        )}
                        {!isLoading && visibleRows.map(row => (
                            <tr
                                key={row.killmailId}
                                onClick={() => setSelectedKillmailId(row.killmailId)}
                                className="border-b border-eve-border/40 hover:bg-white/5 cursor-pointer"
                            >
                                <td className="p-3 whitespace-nowrap text-eve-muted">{new Date(row.time).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' })}</td>
                                <td className="p-3"><TypeBadge type={row.type} /></td>
                                <td className="p-3">
                                    <div className="flex items-center gap-2">
                                        <img src={imagePaths.types.replace('12345', String(row.ship.typeId))} alt="" className="w-7 h-7 rounded" loading="lazy" />
                                        <span className="text-white">{row.ship.name}</span>
                                    </div>
                                </td>
                                <td className="p-3">
                                    <div className="text-white">{participantLabel(row.victim)}</div>
                                    <div className="text-xs text-eve-muted">{row.victim.corporationName ?? ''}{row.victim.allianceName ? ` / ${row.victim.allianceName}` : ''}</div>
                                </td>
                                <td className="p-3">
                                    <div className="text-white">{participantLabel(row.finalBlow)}</div>
                                    <div className="text-xs text-eve-muted">{row.attackerCount} Beteiligte</div>
                                </td>
                                <td className="p-3 whitespace-nowrap">
                                    <span className="font-mono mr-1.5" style={{ color: securityColor(row.solarSystem.security) }}>
                                        {row.solarSystem.security === null ? '' : row.solarSystem.security.toFixed(1)}
                                    </span>
                                    <span className="text-white">{row.solarSystem.name}</span>
                                    <div className="text-xs text-eve-muted">{row.solarSystem.region ?? ''}</div>
                                </td>
                                <td className="p-3 text-xs text-eve-muted">{row.ownCharacters.join(', ')}</td>
                                <td className="p-3 text-right font-mono whitespace-nowrap" style={{ color: row.type === 'kill' ? KILL_COLOR : LOSS_COLOR }} title={row.value === null ? 'Noch nicht bewertet' : formatIsk(row.value)}>
                                    {row.value === null ? '-' : formatIskShort(row.value)}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                    {!isLoading && visibleRows.length > 0 && (
                        <tfoot>
                            <tr className="border-t border-eve-border">
                                <td colSpan={7} className="p-3 text-right text-xs uppercase text-eve-muted">Summe ({visibleRows.length} Killmails{typeFilter === 'all' ? ', Kills minus Verluste' : ''})</td>
                                <td className="p-3 text-right font-mono font-bold whitespace-nowrap" style={{ color: visibleSum >= 0 ? KILL_COLOR : LOSS_COLOR }} title={formatIsk(visibleSum)}>
                                    {formatIskShort(visibleSum)}
                                </td>
                            </tr>
                        </tfoot>
                    )}
                </table>
            </div>

            {selectedKillmailId !== null && (
                <KillmailDetailModal
                    killmailUrl={apiKillmailUrl.replace(/\/0$/, `/${selectedKillmailId}`)}
                    imagePaths={imagePaths}
                    onClose={() => setSelectedKillmailId(null)}
                />
            )}
        </div>
    );
}

function buildMonthlyChart(rows: KillmailRow[], selectedYear: string): { labels: string[]; series: BarSeries[] } {
    const monthKeys: string[] = [];
    if (selectedYear !== '') {
        for (let month = 1; month <= 12; month++) {
            monthKeys.push(`${selectedYear}-${String(month).padStart(2, '0')}`);
        }
    } else {
        const keySet = new Set<string>();
        for (const row of rows) {
            keySet.add(row.time.substring(0, 7));
        }
        monthKeys.push(...Array.from(keySet).sort());
    }

    const killValues: number[] = new Array(monthKeys.length).fill(0);
    const lossValues: number[] = new Array(monthKeys.length).fill(0);
    for (const row of rows) {
        const index = monthKeys.indexOf(row.time.substring(0, 7));
        if (index === -1) {
            continue;
        }
        if (row.type === 'kill') {
            killValues[index] += row.value ?? 0;
        } else {
            lossValues[index] += row.value ?? 0;
        }
    }

    const labels: string[] = [];
    for (const key of monthKeys) {
        const [year, month] = key.split('-');
        const monthLabel = MONTH_LABELS[parseInt(month, 10) - 1];
        labels.push(selectedYear !== '' ? monthLabel : `${monthLabel} ${year.substring(2)}`);
    }

    return {
        labels,
        series: [
            { key: 'kills', label: 'Kills', color: KILL_COLOR, values: killValues },
            { key: 'losses', label: 'Verluste', color: LOSS_COLOR, values: lossValues },
        ],
    };
}

function TypeBadge({ type }: { type: 'kill' | 'loss' }) {
    const color = type === 'kill' ? KILL_COLOR : LOSS_COLOR;
    return (
        <span className="px-2 py-0.5 rounded text-xs font-semibold" style={{ backgroundColor: `${color}20`, color, border: `1px solid ${color}40` }}>
            {type === 'kill' ? 'Kill' : 'Verlust'}
        </span>
    );
}

function FilterSelect({ label, value, onChange, children }: { label: string; value: string; onChange: (value: string) => void; children: React.ReactNode }) {
    return (
        <label className="flex gap-2 items-center text-xs text-eve-muted">
            {label}:
            <select
                value={value}
                onChange={event => onChange(event.target.value)}
                className="rounded px-2.5 py-1 text-xs border border-eve-border text-eve-text bg-[#0f172a59] focus:outline-none focus:border-eve-primary"
            >
                {children}
            </select>
        </label>
    );
}
