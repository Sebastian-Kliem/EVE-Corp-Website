import React, { useEffect, useMemo, useState } from 'react';
import { formatThousands } from '../../utils/numberFormat';
import PIFlowDiagram, { capacityShortfallPerHour, FlowEdge, FlowNode, utilizationPercent } from './PIFlowDiagram';
import CollapseAllButtons from './CollapseAllButtons';
import { useCollapsedSections } from '../../utils/collapsedSections';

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
    volume: number;
    launchpads: LaunchpadReference[];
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
// PI factories above P1 run hourly cycles
const FIRST_RUN_HOURS = 1;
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

function countLabel(count: number, singular: string, plural: string): string {
    return `${count} ${count === 1 ? singular : plural}`;
}

function deliveryAmount(delivery: Delivery, hours: number): number {
    return Math.floor(delivery.perHour * hours);
}

// Cargo volume of the deliveries for the given hours in m3
function deliveryVolume(deliveries: Delivery[], hours: number): number {
    let volume = 0;
    for (const delivery of deliveries) {
        volume += deliveryAmount(delivery, hours) * delivery.volume;
    }
    return volume;
}

function formatDays(hours: number): string {
    return (hours / 24).toLocaleString('de-DE', { maximumFractionDigits: 1 });
}

function planetLabel(planet: PlanetReference): string {
    return `${planet.planetName} (${planet.characterName})`;
}

interface LaunchpadDelivery extends Delivery {
    sharedWith: string[];
}

// One group per launchpad; a material fed from several pads is split evenly between them
function groupByLaunchpad(deliveries: Delivery[], unassignedLabel = 'Kein Launchpad zugeordnet'): { label: string; deliveries: LaunchpadDelivery[] }[] {
    const groups: { label: string; deliveries: LaunchpadDelivery[] }[] = [];
    for (const delivery of deliveries) {
        const labels = delivery.launchpads.length > 0 ? delivery.launchpads.map((launchpad) => launchpad.label) : [unassignedLabel];
        for (const label of labels) {
            let group = groups.find((entry) => entry.label === label);
            if (!group) {
                group = { label, deliveries: [] };
                groups.push(group);
            }
            group.deliveries.push({
                ...delivery,
                perHour: delivery.perHour / labels.length,
                sharedWith: labels.filter((other) => other !== label),
            });
        }
    }
    groups.sort((first, second) => first.label.localeCompare(second.label));
    return groups;
}

interface LaunchpadPlan {
    label: string;
    deliveries: LaunchpadDelivery[];
    hasCapacityLimit: boolean;
    inputVolumePerHour: number;
    // Products routed into this pad
    outputVolumePerHour: number;
    // Room kept free for the first production run
    reservedVolume: number;
    coveredHours: number;
    volume: number;
}

/**
 * Deliveries per launchpad for the interval, shortened when they would not fit into the pad.
 * The pad is fullest right after the delivery, so only the first run's products need room;
 * when products take up more space than the inputs they use, the pad fills up over time instead.
 */
function planLaunchpads(destination: Destination, intervalHours: number, unassignedLabel?: string): LaunchpadPlan[] {
    const plans: LaunchpadPlan[] = [];
    for (const group of groupByLaunchpad(destination.deliveries, unassignedLabel)) {
        const hasCapacityLimit = group.label.startsWith('Launchpad ');
        let inputVolumePerHour = 0;
        for (const delivery of group.deliveries) {
            inputVolumePerHour += delivery.perHour * delivery.volume;
        }
        let outputVolumePerHour = 0;
        for (const product of destination.products) {
            if (product.launchpads.some((launchpad) => launchpad.label === group.label)) {
                outputVolumePerHour += product.perHour * product.volume / product.launchpads.length;
            }
        }
        const reservedVolume = outputVolumePerHour * FIRST_RUN_HOURS;
        let coveredHours = intervalHours;
        if (hasCapacityLimit && inputVolumePerHour > 0) {
            coveredHours = Math.min(coveredHours, (LAUNCHPAD_CAPACITY - reservedVolume) / inputVolumePerHour);
        }
        if (hasCapacityLimit && outputVolumePerHour > inputVolumePerHour) {
            coveredHours = Math.min(coveredHours, LAUNCHPAD_CAPACITY / outputVolumePerHour);
        }
        plans.push({ ...group, hasCapacityLimit, inputVolumePerHour, outputVolumePerHour, reservedVolume, coveredHours, volume: deliveryVolume(group.deliveries, coveredHours) });
    }
    return plans;
}

function plannedVolume(plans: LaunchpadPlan[]): number {
    let volume = 0;
    for (const plan of plans) {
        volume += plan.volume;
    }
    return volume;
}

function isShortened(plan: LaunchpadPlan, intervalHours: number): boolean {
    return plan.coveredHours < intervalHours - 0.01;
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
                    Abgeleitet aus den Fabriken und Routen deiner Planeten. Als Lieferung zählt, was ein Launchpad an Fabriken weitergibt und der Planet nicht selbst herstellt; diese Fabriken laufen voll. Alle anderen Fabriken laufen nur so weit, wie Extraktoren und eigene Fabriken sie versorgen. Rohstoffe (P0) werden auf dem Planeten verarbeitet und fehlen hier. Die Lieferung wird so begrenzt, dass sie samt dem ersten Produktionslauf in ein Launchpad (10.000 m³) passt.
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
    collapseStorageKey?: string;
}

function destinationKey(destination: Destination): string {
    return `${destination.planetId}-${destination.characterId}`;
}

interface CharacterDestinations {
    key: string;
    characterName: string;
    destinations: Destination[];
}

// Destinations arrive sorted by character, so consecutive entries form a group
function groupByCharacter(destinations: Destination[]): CharacterDestinations[] {
    const groups: CharacterDestinations[] = [];
    for (const destination of destinations) {
        const key = `character:${destination.characterId}`;
        let group = groups.find((entry) => entry.key === key);
        if (!group) {
            group = { key, characterName: destination.characterName, destinations: [] };
            groups.push(group);
        }
        group.destinations.push(destination);
    }
    return groups;
}

export function DestinationList({ destinations, materialsByTypeId, intervalHours, getTypeIconUrl, unassignedLabel, collapseStorageKey = 'pi_logistics_destinations_collapsed' }: DestinationListProps) {
    const collapsed = useCollapsedSections(collapseStorageKey);

    if (destinations.length === 0) {
        return <div className="bg-eve-card border border-eve-border rounded-lg p-6 text-center text-eve-muted">Keine Planeten benötigen Lieferungen.</div>;
    }

    const characterGroups = groupByCharacter(destinations);
    const characterKeys = characterGroups.map((group) => group.key);
    const allKeys = [...characterKeys, ...destinations.map(destinationKey)];

    // One card per character, inside one planet per row with its launchpads stacked below
    return (
        <div className="flex flex-col gap-4">
            <div className="flex justify-end">
                <CollapseAllButtons onCollapseAll={() => collapsed.setAll(characterKeys, true)} onExpandAll={() => collapsed.setAll(allKeys, false)} />
            </div>
            {characterGroups.map((group) => {
                const isCollapsed = collapsed.isCollapsed(group.key);
                let volume = 0;
                for (const destination of group.destinations) {
                    volume += plannedVolume(planLaunchpads(destination, intervalHours, unassignedLabel));
                }
                return (
                    <div key={group.key} className="bg-eve-card border border-eve-border rounded-lg overflow-hidden">
                        <button
                            type="button"
                            className={`w-full flex flex-wrap items-center justify-between gap-3 px-4 py-3 bg-black/30 text-left ${isCollapsed ? '' : 'border-b border-white/5'}`}
                            onClick={() => collapsed.toggle(group.key)}
                            aria-expanded={!isCollapsed}
                        >
                            <span className="text-lg font-bold text-white">{group.characterName}</span>
                            <span className="flex items-center gap-4 text-xs text-eve-muted">
                                <span>{countLabel(group.destinations.length, 'Planet', 'Planeten')}</span>
                                <span className="font-mono text-slate-200" title="Frachtvolumen aller Lieferungen für das gewählte Intervall">{formatThousands(Math.round(volume))} m³</span>
                                <span>{isCollapsed ? '▶' : '▼'}</span>
                            </span>
                        </button>
                        {!isCollapsed && (
                            <div className="p-3 flex flex-col gap-3">
                                {group.destinations.map((destination) => (
                                    <DestinationPlanet
                                        key={destinationKey(destination)}
                                        destination={destination}
                                        isCollapsed={collapsed.isCollapsed(destinationKey(destination))}
                                        onToggle={() => collapsed.toggle(destinationKey(destination))}
                                        materialsByTypeId={materialsByTypeId}
                                        intervalHours={intervalHours}
                                        getTypeIconUrl={getTypeIconUrl}
                                        unassignedLabel={unassignedLabel}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

interface DestinationPlanetProps {
    destination: Destination;
    isCollapsed: boolean;
    onToggle: () => void;
    materialsByTypeId: Record<number, Material>;
    intervalHours: number;
    getTypeIconUrl: (typeId: number) => string;
    unassignedLabel?: string;
}

function DestinationPlanet({ destination, isCollapsed, onToggle, materialsByTypeId, intervalHours, getTypeIconUrl, unassignedLabel }: DestinationPlanetProps) {
    const launchpadPlans = planLaunchpads(destination, intervalHours, unassignedLabel);
    let shortestHours = intervalHours;
    for (const plan of launchpadPlans) {
        shortestHours = Math.min(shortestHours, plan.coveredHours);
    }
    return (
        <div className="rounded-md border border-white/10 bg-black/20 overflow-hidden">
            <button
                type="button"
                className={`w-full flex flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-2.5 text-left hover:bg-white/[0.02] ${isCollapsed ? '' : 'border-b border-white/5'}`}
                onClick={onToggle}
                aria-expanded={!isCollapsed}
            >
                <span className="min-w-[12rem] font-bold text-white">
                    {destination.planetName} <span className="text-sm font-normal text-eve-muted capitalize">{destination.planetType}</span>
                </span>
                <span className="flex flex-wrap gap-1 flex-grow">
                    {destination.products.map((product) => (
                        <span key={product.typeId} className="text-[11px] px-1.5 py-0.5 rounded bg-emerald-500/10 border border-emerald-500/30 text-emerald-300">
                            P{product.tier} {product.name}
                        </span>
                    ))}
                </span>
                <span className="flex items-center gap-4 text-xs text-eve-muted">
                    <span>{countLabel(launchpadPlans.length, 'Launchpad', 'Launchpads')} · {countLabel(destination.deliveries.length, 'Material', 'Materialien')}</span>
                    {shortestHours < intervalHours - 0.01 && (
                        <span className="text-amber-300" title="Mindestens ein Launchpad fasst nicht genug für das gewählte Intervall">reicht {formatDays(shortestHours)} Tage</span>
                    )}
                    <span className="font-mono text-slate-200" title="Frachtvolumen, begrenzt auf den Platz in den Launchpads">{formatThousands(Math.round(plannedVolume(launchpadPlans)))} m³</span>
                    <span>{isCollapsed ? '▶' : '▼'}</span>
                </span>
            </button>
            {!isCollapsed && (
                <div className="p-3 flex flex-col gap-3">
                    {launchpadPlans.map((plan) => (
                        <LaunchpadTile
                            key={plan.label}
                            plan={plan}
                            materialsByTypeId={materialsByTypeId}
                            intervalHours={intervalHours}
                            getTypeIconUrl={getTypeIconUrl}
                        />
                    ))}
                </div>
            )}
        </div>
    );
}

interface LaunchpadTileProps {
    plan: LaunchpadPlan;
    materialsByTypeId: Record<number, Material>;
    intervalHours: number;
    getTypeIconUrl: (typeId: number) => string;
}

function LaunchpadTile({ plan, materialsByTypeId, intervalHours, getTypeIconUrl }: LaunchpadTileProps) {
    const shortened = isShortened(plan, intervalHours);
    const productsFillPad = plan.outputVolumePerHour > plan.inputVolumePerHour;
    const capacityHint = [
        `Launchpad fasst ${formatThousands(LAUNCHPAD_CAPACITY)} m³.`,
        plan.reservedVolume > 0 && !productsFillPad ? `${formatThousands(Math.round(plan.reservedVolume))} m³ bleiben frei für den ersten Produktionslauf, danach leert sich das Pad schneller, als Produkte nachkommen.` : '',
        productsFillPad ? 'Die Produkte brauchen mehr Platz als die verbrauchten Materialien, das Pad läuft mit der Zeit voll.' : '',
        shortened ? `Für ${formatDays(intervalHours)} Tage reicht der Platz nicht, die Lieferung deckt ${formatDays(plan.coveredHours)} Tage.` : '',
    ].filter(Boolean).join('\n');

    return (
        <div className="rounded-md border border-white/10 bg-black/20 overflow-hidden min-w-0">
            <div className="flex justify-between items-center gap-3 px-3 py-2 border-b border-white/5">
                <span className="font-mono text-sm text-eve-primary min-w-0">{plan.label}</span>
                <span className="flex items-center gap-3 text-xs whitespace-nowrap">
                    {shortened && <span className="text-amber-300" title={capacityHint}>reicht {formatDays(plan.coveredHours)} Tage</span>}
                    <span className="font-mono text-eve-muted" title={plan.hasCapacityLimit ? capacityHint : 'Volumen der Lieferung für das gewählte Intervall'}>
                        {formatThousands(Math.round(plan.volume))}{plan.hasCapacityLimit && ` / ${formatThousands(LAUNCHPAD_CAPACITY)}`} m³
                    </span>
                </span>
            </div>
            <table className="w-full text-sm table-fixed">
                <colgroup>
                    <col />
                    <col className="w-[3.75rem]" />
                    <col className="w-[4.75rem]" />
                    <col className="w-[5.75rem]" />
                </colgroup>
                <thead>
                    <tr className="text-[10px] text-eve-muted uppercase tracking-wider">
                        <th className="text-left font-normal px-3 py-1">Material</th>
                        <th className="text-right font-normal px-1 py-1">pro Tag</th>
                        <th className="text-right font-normal px-1 py-1">Lieferung</th>
                        <th className="text-right font-normal px-3 py-1">Lager</th>
                    </tr>
                </thead>
                <tbody>
                    {plan.deliveries.map((delivery) => {
                        const amount = deliveryAmount(delivery, plan.coveredHours);
                        const material = materialsByTypeId[delivery.typeId];
                        return (
                            <tr key={delivery.typeId} className="border-t border-white/5" title={material ? sourceTooltip(material) : ''}>
                                <td className="px-3 py-1.5">
                                    <span className="flex items-center gap-2 min-w-0">
                                        <img src={getTypeIconUrl(delivery.typeId)} alt="" className="w-5 h-5 rounded shrink-0" loading="lazy" />
                                        <span className="text-slate-200 truncate" title={delivery.name}>{delivery.name}</span>
                                        <span className="text-[10px] text-eve-muted shrink-0">P{delivery.tier}</span>
                                        {delivery.sharedWith.length > 0 && (
                                            <span className="text-[10px] text-amber-300/80 shrink-0" title={`Menge geteilt mit ${delivery.sharedWith.join(', ')}`}>
                                                geteilt
                                            </span>
                                        )}
                                    </span>
                                </td>
                                <td className="px-1 py-1.5 text-right font-mono text-slate-300">{formatRate(delivery.perHour, 24)}</td>
                                <td className="px-1 py-1.5 text-right font-mono text-white">{formatThousands(amount)}</td>
                                <td className={`px-3 py-1.5 text-right font-mono ${delivery.stock >= amount ? 'text-emerald-300' : 'text-rose-300'}`}>
                                    {formatThousands(delivery.stock)}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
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
    collapseStorageKey?: string;
}

const TIER_LABELS: Record<number, string> = {
    1: 'Basic Commodities',
    2: 'Refined Commodities',
    3: 'Specialized Commodities',
    4: 'Advanced Commodities',
};

// One tile per processing tier, all tiles share the same column widths
export function MaterialBalance({ materials, flowNodes, getTypeIconUrl, collapseStorageKey = 'pi_logistics_materials_collapsed' }: MaterialBalanceProps) {
    const collapsed = useCollapsedSections(collapseStorageKey);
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

    const tierKeys = tiers.map(String);

    return (
        <div className="flex flex-col gap-4">
            <div className="flex justify-end">
                <CollapseAllButtons onCollapseAll={() => collapsed.setAll(tierKeys, true)} onExpandAll={() => collapsed.setAll(tierKeys, false)} />
            </div>
            {tiers.map((tier) => (
                <MaterialTierTile
                    key={tier}
                    tier={tier}
                    isCollapsed={collapsed.isCollapsed(String(tier))}
                    onToggle={() => collapsed.toggle(String(tier))}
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
    isCollapsed: boolean;
    onToggle: () => void;
    materials: Material[];
    flowNodesByTypeId: Record<number, FlowNode>;
    getTypeIconUrl: (typeId: number) => string;
}

function MaterialTierTile({ tier, isCollapsed, onToggle, materials, flowNodesByTypeId, getTypeIconUrl }: MaterialTierTileProps) {
    let shortCount = 0;
    let surplusCount = 0;
    let bottleneckCount = 0;
    for (const material of materials) {
        const flowNode = flowNodesByTypeId[material.typeId];
        if (flowNode && capacityShortfallPerHour(flowNode) > 0) {
            bottleneckCount++;
        }
        if (material.balancePerHour < -0.001) {
            shortCount++;
        } else if (material.balancePerHour > 0.001) {
            surplusCount++;
        }
    }

    return (
        <div className="bg-eve-card border border-eve-border rounded-lg overflow-hidden">
            <button
                type="button"
                className={`w-full flex flex-wrap justify-between items-center gap-3 px-4 py-3 bg-black/30 text-left ${isCollapsed ? '' : 'border-b border-white/5'}`}
                onClick={onToggle}
                aria-expanded={!isCollapsed}
            >
                <span className="text-lg font-bold text-white">
                    P{tier} <span className="text-sm font-normal text-eve-muted">{TIER_LABELS[tier] ?? ''}</span>
                </span>
                <span className="flex items-center gap-2 text-xs">
                    <span className="px-2 py-0.5 rounded bg-white/5 border border-white/10 text-eve-muted">{materials.length} Materialien</span>
                    {shortCount > 0 && <span className="px-2 py-0.5 rounded bg-rose-500/10 border border-rose-500/30 text-rose-300">{shortCount} aus Lager</span>}
                    {bottleneckCount > 0 && <span className="px-2 py-0.5 rounded bg-amber-500/10 border border-amber-500/30 text-amber-300">{bottleneckCount} Engpässe</span>}
                    {surplusCount > 0 && <span className="px-2 py-0.5 rounded bg-emerald-500/10 border border-emerald-500/30 text-emerald-300">{surplusCount} mit Überschuss</span>}
                    <span className="ml-2 text-eve-muted">{isCollapsed ? '▶' : '▼'}</span>
                </span>
            </button>
            {!isCollapsed && <div className="overflow-x-auto">
                <table className="w-full text-sm min-w-[900px] table-fixed">
                    <colgroup>
                        <col className="w-[15rem]" />
                        <col />
                        <col />
                        <col className="w-[7rem]" />
                        <col className="w-[6.5rem]" />
                        <col className="w-[6.5rem]" />
                    </colgroup>
                    <thead>
                        <tr className="text-[11px] text-eve-muted uppercase tracking-wider">
                            <th className="text-left font-normal px-4 py-2" title="Zähler: Planeten und Fabriken, die das Material insgesamt herstellen, auch zur eigenen Weiterverarbeitung, und deren Auslastung">Material</th>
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
                            const shortfallPerHour = flowNode ? capacityShortfallPerHour(flowNode) : 0;
                            return (
                                <tr key={material.typeId} className="border-t border-white/10 align-top hover:bg-white/[0.02]">
                                    <td className="px-4 py-2.5">
                                        <span className="flex items-center gap-2 min-w-0">
                                            <img src={getTypeIconUrl(material.typeId)} alt="" className="w-6 h-6 rounded shrink-0" loading="lazy" />
                                            <span className="min-w-0">
                                                <span className="block text-slate-200 truncate">{material.name}</span>
                                                <span className="block text-[11px] text-eve-muted">
                                                    {flowNode && flowNode.planets > 0 ? `${flowNode.planets} Planeten · ${flowNode.factories} Fabriken · ${utilizationPercent(flowNode)} %` : 'wird nicht hergestellt'}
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
                                        {shortfallPerHour > 0 && (
                                            <span className="block text-[11px] text-amber-300 whitespace-nowrap" title="Fehlt den Verbrauchern zur vollen Auslastung">
                                                Engpass -{formatThousands(Math.round(shortfallPerHour * 24))}
                                            </span>
                                        )}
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
            </div>}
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
