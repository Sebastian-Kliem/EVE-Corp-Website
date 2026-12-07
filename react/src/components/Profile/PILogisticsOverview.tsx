import React, { useEffect, useMemo, useState } from 'react';
import { formatThousands } from '../../utils/numberFormat';
import PIFlowDiagram, { FlowEdge, FlowNode } from './PIFlowDiagram';

interface LaunchpadReference {
    pinId: string;
    label: string;
}

interface PlanetReference {
    characterId: number;
    characterName: string;
    planetId: number;
    planetName: string;
    planetType: string;
}

interface Producer extends PlanetReference {
    perHour: number;
    factories: number;
}

interface Consumer extends PlanetReference {
    perHour: number;
    launchpads: LaunchpadReference[];
}

export interface Material {
    typeId: number;
    name: string;
    tier: number;
    producedPerHour: number;
    consumedPerHour: number;
    balancePerHour: number;
    stock: number;
    producers: Producer[];
    consumers: Consumer[];
}

interface Delivery {
    typeId: number;
    name: string;
    tier: number;
    perHour: number;
    volume: number;
    stock: number;
    launchpads: LaunchpadReference[];
}

interface Product {
    typeId: number;
    name: string;
    tier: number;
    perHour: number;
}

export interface Destination extends PlanetReference {
    deliveries: Delivery[];
    products: Product[];
}

interface LogisticsResponse {
    materials: Material[];
    destinations: Destination[];
    flow: { nodes: FlowNode[]; edges: FlowEdge[] };
    oldestSync: string | null;
}

interface PILogisticsOverviewProps {
    logisticsUrl: string;
    getTypeIconUrl: (typeId: number) => string;
}

type LogisticsView = 'destinations' | 'materials' | 'flow';
const LOGISTICS_VIEWS: LogisticsView[] = ['destinations', 'materials', 'flow'];

// Capacity of a launchpad in m3
const LAUNCHPAD_CAPACITY = 10000;
const INTERVAL_STORAGE_KEY = 'pi_logistics_interval_days';
const VIEW_STORAGE_KEY = 'pi_logistics_view';
const DEFAULT_INTERVAL_DAYS = 7;

function readStoredValue(key: string, fallback: string): string {
    try {
        return window.localStorage.getItem(key) ?? fallback;
    } catch {
        return fallback;
    }
}

function writeStoredValue(key: string, value: string): void {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Storage unavailable, the setting just is not remembered
    }
}

function formatRate(perHour: number, hours: number): string {
    return formatThousands(Math.round(perHour * hours));
}

function planetLabel(planet: PlanetReference): string {
    return `${planet.planetName} (${planet.characterName})`;
}

// Groups deliveries by the launchpads they are unloaded into
function groupByLaunchpad(deliveries: Delivery[], unassignedLabel = 'Kein Launchpad zugeordnet'): { key: string; labels: string[]; deliveries: Delivery[] }[] {
    const groups: { key: string; labels: string[]; deliveries: Delivery[] }[] = [];
    for (const delivery of deliveries) {
        const labels = delivery.launchpads.map((launchpad) => launchpad.label);
        const key = labels.length > 0 ? labels.join(' + ') : unassignedLabel;
        let group = groups.find((entry) => entry.key === key);
        if (!group) {
            group = { key, labels, deliveries: [] };
            groups.push(group);
        }
        group.deliveries.push(delivery);
    }
    return groups;
}

export default function PILogisticsOverview({ logisticsUrl, getTypeIconUrl }: PILogisticsOverviewProps) {
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [data, setData] = useState<LogisticsResponse | null>(null);
    const [intervalDays, setIntervalDays] = useState(() => {
        const stored = parseInt(readStoredValue(INTERVAL_STORAGE_KEY, String(DEFAULT_INTERVAL_DAYS)), 10);
        return stored > 0 ? stored : DEFAULT_INTERVAL_DAYS;
    });
    const [view, setView] = useState<LogisticsView>(() => {
        const storedView = readStoredValue(VIEW_STORAGE_KEY, 'destinations') as LogisticsView;
        return LOGISTICS_VIEWS.includes(storedView) ? storedView : 'destinations';
    });

    useEffect(() => {
        setLoading(true);
        fetch(logisticsUrl, { credentials: 'same-origin' })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Fehler beim Laden der Logistikdaten.');
                }
                return response.json();
            })
            .then((loaded: LogisticsResponse) => {
                setData(loaded);
                setLoading(false);
            })
            .catch((loadError) => {
                setError(loadError.message || 'Ein unbekannter Fehler ist aufgetreten.');
                setLoading(false);
            });
    }, [logisticsUrl]);

    const materialsByTypeId = useMemo(() => {
        const map: Record<number, Material> = {};
        for (const material of data?.materials ?? []) {
            map[material.typeId] = material;
        }
        return map;
    }, [data]);

    const changeIntervalDays = (rawValue: string) => {
        const value = parseInt(rawValue.replace(/\D/g, ''), 10);
        const days = value > 0 ? Math.min(value, 90) : 1;
        setIntervalDays(days);
        writeStoredValue(INTERVAL_STORAGE_KEY, String(days));
    };

    const changeView = (nextView: LogisticsView) => {
        setView(nextView);
        writeStoredValue(VIEW_STORAGE_KEY, nextView);
    };

    if (loading) {
        return (
            <div className="flex flex-col items-center justify-center p-16 text-eve-muted gap-4">
                <div className="w-10 h-10 border-4 border-eve-primary/10 border-t-eve-primary rounded-full animate-spin"></div>
                <p>Berechne Transportplan...</p>
            </div>
        );
    }

    if (error || !data) {
        return (
            <div className="p-4 rounded-md mb-8 bg-rose-500/10 border border-rose-500/30 text-rose-400">
                <strong>Fehler:</strong> {error}
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-center justify-between gap-4 bg-eve-card border border-eve-border rounded-lg p-4">
                <p className="text-sm text-eve-muted m-0 max-w-3xl">
                    Abgeleitet aus den Fabriken und Routen deiner Planeten bei voller Auslastung. Rohstoffe (P0) werden auf dem Planeten verarbeitet und fehlen hier.
                    {data.oldestSync && <> Ältester PI-Sync: {new Date(data.oldestSync).toLocaleString('de-DE')}.</>}
                </p>
                <div className="flex flex-wrap items-center gap-4 text-sm">
                    <div className="flex rounded border border-eve-border overflow-hidden">
                        {([['destinations', 'Nach Zielplanet'], ['materials', 'Nach Material'], ['flow', 'Fluss']] as [LogisticsView, string][]).map(([option, label]) => (
                            <button
                                key={option}
                                type="button"
                                className={`px-3 py-1 ${view === option ? 'bg-eve-primary/20 text-eve-primary' : 'text-eve-muted hover:text-slate-200'}`}
                                onClick={() => changeView(option)}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                    <label className="flex items-center gap-2 text-slate-300">
                        Lieferung alle
                        <input
                            type="text"
                            inputMode="numeric"
                            className="w-14 bg-black/40 border border-eve-border rounded px-2 py-1 text-right font-mono text-slate-200"
                            value={intervalDays}
                            onChange={(event) => changeIntervalDays(event.target.value)}
                        />
                        Tage
                    </label>
                </div>
            </div>

            {view === 'destinations' && (
                <DestinationList
                    destinations={data.destinations}
                    materialsByTypeId={materialsByTypeId}
                    intervalHours={intervalDays * 24}
                    getTypeIconUrl={getTypeIconUrl}
                />
            )}
            {view === 'materials' && <MaterialBalance materials={data.materials} flowNodes={data.flow.nodes} getTypeIconUrl={getTypeIconUrl} />}
            {view === 'flow' && <PIFlowDiagram nodes={data.flow.nodes} edges={data.flow.edges} getTypeIconUrl={getTypeIconUrl} />}
        </div>
    );
}

interface DestinationListProps {
    destinations: Destination[];
    materialsByTypeId: Record<number, Material>;
    intervalHours: number;
    getTypeIconUrl: (typeId: number) => string;
    unassignedLabel?: string;
}

export function DestinationList({ destinations, materialsByTypeId, intervalHours, getTypeIconUrl, unassignedLabel }: DestinationListProps) {
    if (destinations.length === 0) {
        return <div className="bg-eve-card border border-eve-border rounded-lg p-6 text-center text-eve-muted">Keine Planeten benötigen Lieferungen.</div>;
    }

    return (
        <div className="columns-1 xl:columns-2 gap-6">
            {destinations.map((destination) => (
                <div key={destination.planetId + '-' + destination.characterId} className="bg-eve-card border border-eve-border rounded-lg overflow-hidden break-inside-avoid mb-6">
                    <div className="p-4 bg-black/30 border-b border-white/5">
                        <h3 className="text-lg font-bold text-white m-0">
                            {destination.planetName} <span className="text-sm font-normal text-eve-muted capitalize">{destination.planetType}</span>
                        </h3>
                        <div className="text-xs text-eve-muted mt-1">{destination.characterName}</div>
                        {destination.products.length > 0 && (
                            <div className="flex flex-wrap gap-1 mt-2">
                                {destination.products.map((product) => (
                                    <span key={product.typeId} className="text-[11px] px-1.5 py-0.5 rounded bg-emerald-500/10 border border-emerald-500/30 text-emerald-300">
                                        P{product.tier} {product.name}
                                    </span>
                                ))}
                            </div>
                        )}
                    </div>
                    {groupByLaunchpad(destination.deliveries, unassignedLabel).map((group) => {
                        let groupVolume = 0;
                        for (const delivery of group.deliveries) {
                            groupVolume += Math.round(delivery.perHour * intervalHours) * delivery.volume;
                        }
                        const exceedsCapacity = group.labels.length === 1 && groupVolume > LAUNCHPAD_CAPACITY;
                        return (
                            <div key={group.key} className="border-b border-white/5 last:border-b-0">
                                <div className="flex justify-between items-center gap-3 px-4 pt-3 pb-1">
                                    <span className="font-mono text-sm text-eve-primary">{group.key}</span>
                                    <span className={`text-xs font-mono ${exceedsCapacity ? 'text-rose-300' : 'text-eve-muted'}`} title="Volumen der Lieferung für das gewählte Intervall">
                                        {formatThousands(Math.round(groupVolume))} m³{exceedsCapacity && ' (über 10.000 m³)'}
                                    </span>
                                </div>
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-[11px] text-eve-muted uppercase tracking-wider">
                                            <th className="text-left font-normal px-4 py-1">Material</th>
                                            <th className="text-right font-normal px-2 py-1">pro Tag</th>
                                            <th className="text-right font-normal px-2 py-1">Lieferung</th>
                                            <th className="text-right font-normal px-4 py-1">Lager</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {group.deliveries.map((delivery) => {
                                            const deliveryAmount = Math.round(delivery.perHour * intervalHours);
                                            const material = materialsByTypeId[delivery.typeId];
                                            return (
                                                <tr key={delivery.typeId} className="border-t border-white/5" title={material ? sourceTooltip(material) : ''}>
                                                    <td className="px-4 py-1.5">
                                                        <span className="flex items-center gap-2">
                                                            <img src={getTypeIconUrl(delivery.typeId)} alt="" className="w-6 h-6 rounded shrink-0" loading="lazy" />
                                                            <span className="text-slate-200">{delivery.name}</span>
                                                            <span className="text-[10px] text-eve-muted">P{delivery.tier}</span>
                                                        </span>
                                                    </td>
                                                    <td className="px-2 py-1.5 text-right font-mono text-slate-300">{formatRate(delivery.perHour, 24)}</td>
                                                    <td className="px-2 py-1.5 text-right font-mono text-white">{formatThousands(deliveryAmount)}</td>
                                                    <td className={`px-4 py-1.5 text-right font-mono ${delivery.stock >= deliveryAmount ? 'text-emerald-300' : 'text-rose-300'}`}>
                                                        {formatThousands(delivery.stock)}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        );
                    })}
                </div>
            ))}
        </div>
    );
}

function sourceTooltip(material: Material): string {
    if (material.producers.length === 0) {
        return 'Wird auf keinem deiner Planeten hergestellt';
    }
    const lines = ['Hergestellt auf:'];
    for (const producer of material.producers) {
        lines.push(`${planetLabel(producer)}: ${formatRate(producer.perHour, 24)} pro Tag`);
    }
    return lines.join('\n');
}

interface MaterialBalanceProps {
    materials: Material[];
    flowNodes: FlowNode[];
    getTypeIconUrl: (typeId: number) => string;
}

const TIER_LABELS: Record<number, string> = {
    1: 'Basic Commodities',
    2: 'Refined Commodities',
    3: 'Specialized Commodities',
    4: 'Advanced Commodities',
};

// One tile per processing tier, all tiles share the same column widths
export function MaterialBalance({ materials, flowNodes, getTypeIconUrl }: MaterialBalanceProps) {
    const flowNodesByTypeId: Record<number, FlowNode> = {};
    for (const node of flowNodes) {
        flowNodesByTypeId[node.typeId] = node;
    }

    const materialsByTier: Record<number, Material[]> = {};
    for (const material of materials) {
        (materialsByTier[material.tier] ??= []).push(material);
    }
    const tiers = Object.keys(materialsByTier).map(Number).sort((first, second) => first - second);

    if (tiers.length === 0) {
        return <div className="bg-eve-card border border-eve-border rounded-lg p-6 text-center text-eve-muted">Keine Materialien zwischen Planeten.</div>;
    }

    return (
        <div className="flex flex-col gap-6">
            {tiers.map((tier) => (
                <MaterialTierTile
                    key={tier}
                    tier={tier}
                    materials={materialsByTier[tier]}
                    flowNodesByTypeId={flowNodesByTypeId}
                    getTypeIconUrl={getTypeIconUrl}
                />
            ))}
        </div>
    );
}

interface MaterialTierTileProps {
    tier: number;
    materials: Material[];
    flowNodesByTypeId: Record<number, FlowNode>;
    getTypeIconUrl: (typeId: number) => string;
}

function MaterialTierTile({ tier, materials, flowNodesByTypeId, getTypeIconUrl }: MaterialTierTileProps) {
    let shortCount = 0;
    let surplusCount = 0;
    for (const material of materials) {
        if (material.balancePerHour < -0.001) {
            shortCount++;
        } else if (material.balancePerHour > 0.001) {
            surplusCount++;
        }
    }

    return (
        <div className="bg-eve-card border border-eve-border rounded-lg overflow-hidden">
            <div className="flex flex-wrap justify-between items-center gap-3 px-4 py-3 bg-black/30 border-b border-white/5">
                <h3 className="text-lg font-bold text-white m-0">
                    P{tier} <span className="text-sm font-normal text-eve-muted">{TIER_LABELS[tier] ?? ''}</span>
                </h3>
                <div className="flex gap-2 text-xs">
                    <span className="px-2 py-0.5 rounded bg-white/5 border border-white/10 text-eve-muted">{materials.length} Materialien</span>
                    {shortCount > 0 && <span className="px-2 py-0.5 rounded bg-rose-500/10 border border-rose-500/30 text-rose-300">{shortCount} mit Defizit</span>}
                    {surplusCount > 0 && <span className="px-2 py-0.5 rounded bg-emerald-500/10 border border-emerald-500/30 text-emerald-300">{surplusCount} mit Überschuss</span>}
                </div>
            </div>
            <div className="overflow-x-auto">
                <table className="w-full text-sm min-w-[900px] table-fixed">
                    <colgroup>
                        <col className="w-[13rem]" />
                        <col />
                        <col />
                        <col className="w-[5.5rem]" />
                        <col className="w-[6.5rem]" />
                        <col className="w-[6.5rem]" />
                    </colgroup>
                    <thead>
                        <tr className="text-[11px] text-eve-muted uppercase tracking-wider">
                            <th className="text-left font-normal px-4 py-2" title="Zähler: Planeten und Fabriken, die das Material insgesamt herstellen, auch zur eigenen Weiterverarbeitung">Material</th>
                            <th className="text-left font-normal px-2 py-2" title="Planeten, die mehr herstellen, als sie selbst verarbeiten">Überschuss von</th>
                            <th className="text-left font-normal px-2 py-2" title="Planeten, die das Material von außen brauchen">Bedarf auf</th>
                            <th className="text-right font-normal px-2 py-2">Bilanz/Tag</th>
                            <th className="text-right font-normal px-2 py-2">Lager</th>
                            <th className="text-right font-normal px-4 py-2">Reicht</th>
                        </tr>
                    </thead>
                    <tbody>
                        {materials.map((material) => {
                            const balancePerDay = material.balancePerHour * 24;
                            const daysCovered = balancePerDay < 0 ? material.stock / -balancePerDay : null;
                            const flowNode = flowNodesByTypeId[material.typeId];
                            return (
                                <tr key={material.typeId} className="border-t border-white/10 align-top hover:bg-white/[0.02]">
                                    <td className="px-4 py-2.5">
                                        <span className="flex items-center gap-2 min-w-0">
                                            <img src={getTypeIconUrl(material.typeId)} alt="" className="w-6 h-6 rounded shrink-0" loading="lazy" />
                                            <span className="min-w-0">
                                                <span className="block text-slate-200 truncate">{material.name}</span>
                                                <span className="block text-[11px] text-eve-muted">
                                                    {flowNode ? `${flowNode.planets} Planeten · ${flowNode.factories} Fabriken` : 'wird nicht hergestellt'}
                                                </span>
                                            </span>
                                        </span>
                                    </td>
                                    <td className="px-2 py-2.5 text-xs">
                                        <PlanetRateList entries={material.producers} emptyText="kein Überschuss" />
                                    </td>
                                    <td className="px-2 py-2.5 text-xs">
                                        <PlanetRateList entries={material.consumers} emptyText="kein Bedarf (Endprodukt)" />
                                    </td>
                                    <td className={`px-2 py-2.5 text-right font-mono ${balancePerDay < -0.01 ? 'text-rose-300' : 'text-emerald-300'}`}>
                                        {balancePerDay > 0.01 ? '+' : ''}{formatThousands(Math.round(balancePerDay))}
                                    </td>
                                    <td className="px-2 py-2.5 text-right font-mono text-slate-300">{formatThousands(material.stock)}</td>
                                    <td className={`px-4 py-2.5 text-right font-mono whitespace-nowrap ${daysCovered !== null && daysCovered < 14 ? 'text-amber-300' : 'text-eve-muted'}`}>
                                        {daysCovered === null ? '-' : `${formatThousands(Math.floor(daysCovered))} Tage`}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

function PlanetRateList({ entries, emptyText }: { entries: (Producer | Consumer)[]; emptyText: string }) {
    if (entries.length === 0) {
        return <span className="text-eve-muted">{emptyText}</span>;
    }
    return (
        <span className="flex flex-col gap-0.5">
            {entries.map((entry) => (
                <span key={`${entry.characterId}-${entry.planetId}`} className="flex justify-between gap-3">
                    <span className="text-slate-300 truncate" title={planetLabel(entry)}>{planetLabel(entry)}</span>
                    <span className="font-mono text-eve-muted shrink-0">{formatRate(entry.perHour, 24)}/Tag</span>
                </span>
            ))}
        </span>
    );
}
