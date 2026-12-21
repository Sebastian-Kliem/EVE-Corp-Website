import React, { useEffect, useMemo, useState } from 'react';
import { formatThousands } from '../../utils/numberFormat';

interface Commodity {
    typeId: number;
    name: string;
    tier: number;
}

interface Schematic {
    schematicId: number;
    cycleTime: number;
    outputTypeId: number;
    outputQuantity: number;
    inputs: { typeId: number; quantity: number }[];
    planetTypes: string[];
}

interface RelationsCatalog {
    commodities: Commodity[];
    schematics: Schematic[];
    planetResources: Record<string, number[]>;
}

interface PIRelationsProps {
    catalogUrl: string;
    getTypeIconUrl: (typeId: number) => string;
}

interface PositionedCommodity extends Commodity {
    x: number;
    y: number;
}

const TIERS = [0, 1, 2, 3, 4];
const TIER_LABELS = ['Rohstoffe', 'Basic', 'Refined', 'Specialized', 'Advanced'];
const ALL_PLANET_TYPE_COUNT = 8;
const NODE_WIDTH = 184;
const NODE_HEIGHT = 28;
const NODE_GAP = 5;
const COLUMN_GAP = 54;
const HEADER_HEIGHT = 26;

// All materials reachable by following the given links, without the start itself
function collectChain(startTypeId: number, linksByTypeId: Record<number, number[]>): Set<number> {
    const reached = new Set<number>();
    const pending = [...(linksByTypeId[startTypeId] ?? [])];
    while (pending.length > 0) {
        const typeId = pending.pop() as number;
        if (reached.has(typeId)) {
            continue;
        }
        reached.add(typeId);
        pending.push(...(linksByTypeId[typeId] ?? []));
    }
    return reached;
}

// Total input amounts of all tiers for the given amount of a material
function addRequirements(typeId: number, amount: number, schematicsByOutput: Record<number, Schematic>, totals: Record<number, number>): void {
    const schematic = schematicsByOutput[typeId];
    if (!schematic) {
        return;
    }
    const cycles = amount / schematic.outputQuantity;
    for (const input of schematic.inputs) {
        const inputAmount = cycles * input.quantity;
        totals[input.typeId] = (totals[input.typeId] ?? 0) + inputAmount;
        addRequirements(input.typeId, inputAmount, schematicsByOutput, totals);
    }
}

function planetTypeList(planetTypes: string[]): string {
    return planetTypes.map((planetType) => planetType.charAt(0).toUpperCase() + planetType.slice(1)).join(', ');
}

/**
 * Which material is made from what and used for what, across all tiers.
 */
export default function PIRelations({ catalogUrl, getTypeIconUrl }: PIRelationsProps) {
    const [catalog, setCatalog] = useState<RelationsCatalog | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [hoveredTypeId, setHoveredTypeId] = useState<number | null>(null);
    const [selectedTypeId, setSelectedTypeId] = useState<number | null>(null);

    useEffect(() => {
        fetch(catalogUrl, { credentials: 'same-origin' })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Fehler beim Laden der Rezepte.');
                }
                return response.json();
            })
            .then((loaded: RelationsCatalog) => setCatalog(loaded))
            .catch((loadError) => setError(loadError.message || 'Ein unbekannter Fehler ist aufgetreten.'));
    }, [catalogUrl]);

    const relations = useMemo(() => {
        const commoditiesByTypeId: Record<number, Commodity> = {};
        const schematicsByOutput: Record<number, Schematic> = {};
        const inputsByTypeId: Record<number, number[]> = {};
        const usesByTypeId: Record<number, number[]> = {};
        const planetTypesByResource: Record<number, string[]> = {};
        for (const commodity of catalog?.commodities ?? []) {
            commoditiesByTypeId[commodity.typeId] = commodity;
        }
        for (const schematic of catalog?.schematics ?? []) {
            schematicsByOutput[schematic.outputTypeId] = schematic;
            for (const input of schematic.inputs) {
                (inputsByTypeId[schematic.outputTypeId] ??= []).push(input.typeId);
                (usesByTypeId[input.typeId] ??= []).push(schematic.outputTypeId);
            }
        }
        for (const [planetType, resourceTypeIds] of Object.entries(catalog?.planetResources ?? {})) {
            for (const resourceTypeId of resourceTypeIds) {
                (planetTypesByResource[resourceTypeId] ??= []).push(planetType);
            }
        }
        return { commoditiesByTypeId, schematicsByOutput, inputsByTypeId, usesByTypeId, planetTypesByResource };
    }, [catalog]);

    const layout = useMemo(() => {
        const columns: Commodity[][] = TIERS.map(() => []);
        for (const commodity of catalog?.commodities ?? []) {
            columns[commodity.tier]?.push(commodity);
        }
        let tallestColumn = 0;
        for (const column of columns) {
            column.sort((first, second) => first.name.localeCompare(second.name));
            tallestColumn = Math.max(tallestColumn, column.length);
        }
        const columnHeight = tallestColumn * (NODE_HEIGHT + NODE_GAP);
        const positionedByTypeId: Record<number, PositionedCommodity> = {};
        columns.forEach((column, tier) => {
            // Shorter columns are centered vertically
            const offsetY = HEADER_HEIGHT + (columnHeight - column.length * (NODE_HEIGHT + NODE_GAP)) / 2;
            column.forEach((commodity, index) => {
                positionedByTypeId[commodity.typeId] = { ...commodity, x: tier * (NODE_WIDTH + COLUMN_GAP), y: offsetY + index * (NODE_HEIGHT + NODE_GAP) };
            });
        });
        return {
            positionedByTypeId,
            width: TIERS.length * NODE_WIDTH + (TIERS.length - 1) * COLUMN_GAP,
            height: HEADER_HEIGHT + columnHeight,
        };
    }, [catalog]);

    const activeTypeId = hoveredTypeId ?? selectedTypeId;
    const chain = useMemo(() => {
        if (activeTypeId === null) {
            return null;
        }
        return {
            upstream: collectChain(activeTypeId, relations.inputsByTypeId),
            downstream: collectChain(activeTypeId, relations.usesByTypeId),
        };
    }, [activeTypeId, relations]);

    if (error) {
        return (
            <div className="p-4 rounded-md mb-8 bg-rose-500/10 border border-rose-500/30 text-rose-400">
                <strong>Fehler:</strong> {error}
            </div>
        );
    }

    if (!catalog) {
        return (
            <div className="flex flex-col items-center justify-center p-16 text-eve-muted gap-4">
                <div className="w-10 h-10 border-4 border-eve-primary/10 border-t-eve-primary rounded-full animate-spin"></div>
                <p>Lade Rezepte...</p>
            </div>
        );
    }

    const isInChain = (typeId: number) => chain === null || typeId === activeTypeId || chain.upstream.has(typeId) || chain.downstream.has(typeId);
    const isEdgeInChain = (inputTypeId: number, outputTypeId: number) => {
        if (chain === null) {
            return false;
        }
        const feedsActive = chain.upstream.has(inputTypeId) && (outputTypeId === activeTypeId || chain.upstream.has(outputTypeId));
        const usesActive = (inputTypeId === activeTypeId || chain.downstream.has(inputTypeId)) && chain.downstream.has(outputTypeId);
        return feedsActive || usesActive;
    };

    const toggleSelection = (typeId: number) => setSelectedTypeId((current) => (current === typeId ? null : typeId));

    return (
        <div className="flex flex-col gap-4">
            <RelationDetails
                selectedTypeId={selectedTypeId}
                relations={relations}
                getTypeIconUrl={getTypeIconUrl}
                onSelect={setSelectedTypeId}
            />
            <div className="bg-eve-card border border-eve-border rounded-lg p-4 overflow-x-auto">
                <div className="flex flex-wrap gap-4 text-[11px] text-eve-muted mb-3">
                    <span>Maus über ein Material: ganze Kette hervorheben</span>
                    <span>Klick: Auswahl festhalten und Rezept anzeigen</span>
                    <span><span className="inline-block w-2.5 h-2.5 rounded-sm mr-1 align-middle bg-amber-400"></span>wird daraus hergestellt</span>
                    <span><span className="inline-block w-2.5 h-2.5 rounded-sm mr-1 align-middle bg-sky-400"></span>wird dafür verwendet</span>
                </div>
                <svg width={layout.width} height={layout.height} className="block mx-auto" role="img" aria-label="PI-Rezepte">
                    {TIERS.map((tier) => (
                        <text key={tier} x={tier * (NODE_WIDTH + COLUMN_GAP)} y={14} fill="#94a3b8" fontSize={12} fontWeight={700}>
                            P{tier} <tspan fontWeight={400}>{TIER_LABELS[tier]}</tspan>
                        </text>
                    ))}
                    {catalog.schematics.map((schematic) => schematic.inputs.map((input) => {
                        const source = layout.positionedByTypeId[input.typeId];
                        const target = layout.positionedByTypeId[schematic.outputTypeId];
                        if (!source || !target) {
                            return null;
                        }
                        const highlighted = isEdgeInChain(input.typeId, schematic.outputTypeId);
                        const isUpstream = highlighted && chain !== null && chain.upstream.has(input.typeId);
                        const startX = source.x + NODE_WIDTH;
                        const startY = source.y + NODE_HEIGHT / 2;
                        const endX = target.x;
                        const endY = target.y + NODE_HEIGHT / 2;
                        const middleX = (startX + endX) / 2;
                        return (
                            <path
                                key={`${input.typeId}-${schematic.outputTypeId}`}
                                d={`M ${startX} ${startY} C ${middleX} ${startY}, ${middleX} ${endY}, ${endX} ${endY}`}
                                fill="none"
                                stroke={highlighted ? (isUpstream ? '#fbbf24' : '#38bdf8') : '#64748b'}
                                strokeWidth={highlighted ? 2 : 1}
                                strokeOpacity={highlighted ? 0.9 : chain === null ? 0.25 : 0.05}
                            />
                        );
                    }))}
                    {Object.values(layout.positionedByTypeId).map((commodity) => {
                        const inChain = isInChain(commodity.typeId);
                        const isActive = commodity.typeId === activeTypeId;
                        const isSelected = commodity.typeId === selectedTypeId;
                        let accent = 'transparent';
                        if (chain !== null && chain.upstream.has(commodity.typeId)) {
                            accent = '#fbbf24';
                        } else if (chain !== null && chain.downstream.has(commodity.typeId)) {
                            accent = '#38bdf8';
                        } else if (isActive) {
                            accent = '#2dd4bf';
                        }
                        return (
                            <foreignObject key={commodity.typeId} x={commodity.x} y={commodity.y} width={NODE_WIDTH} height={NODE_HEIGHT}>
                                <button
                                    type="button"
                                    className={`w-full h-full flex items-center gap-2 rounded border pr-2 text-left overflow-hidden bg-[#0a0f1d] ${
                                        isSelected ? 'border-eve-primary' : 'border-white/10 hover:border-white/30'
                                    }`}
                                    style={{ opacity: inChain ? 1 : 0.3 }}
                                    onMouseEnter={() => setHoveredTypeId(commodity.typeId)}
                                    onMouseLeave={() => setHoveredTypeId(null)}
                                    onClick={() => toggleSelection(commodity.typeId)}
                                    title={commodity.tier === 0 ? `Abbaubar auf: ${planetTypeList(relations.planetTypesByResource[commodity.typeId] ?? [])}` : commodity.name}
                                >
                                    <span className="self-stretch w-1 shrink-0" style={{ background: accent }}></span>
                                    <img src={getTypeIconUrl(commodity.typeId)} alt="" className="w-5 h-5 rounded shrink-0" loading="lazy" />
                                    <span className={`text-[12px] truncate ${isActive ? 'text-white font-semibold' : 'text-slate-200'}`}>{commodity.name}</span>
                                </button>
                            </foreignObject>
                        );
                    })}
                </svg>
            </div>
        </div>
    );
}

interface RelationDetailsProps {
    selectedTypeId: number | null;
    relations: {
        commoditiesByTypeId: Record<number, Commodity>;
        schematicsByOutput: Record<number, Schematic>;
        usesByTypeId: Record<number, number[]>;
        planetTypesByResource: Record<number, string[]>;
    };
    getTypeIconUrl: (typeId: number) => string;
    onSelect: (typeId: number) => void;
}

// Recipe, total needs per cycle and uses of the selected material
function RelationDetails({ selectedTypeId, relations, getTypeIconUrl, onSelect }: RelationDetailsProps) {
    const selected = selectedTypeId !== null ? relations.commoditiesByTypeId[selectedTypeId] : undefined;
    if (!selected) {
        return (
            <div className="bg-eve-card border border-eve-border rounded-lg p-4 text-sm text-eve-muted">
                Klicke ein Material an, um sein Rezept, den Gesamtbedarf über alle Stufen und die nötigen Planetentypen zu sehen.
            </div>
        );
    }

    const schematic = relations.schematicsByOutput[selected.typeId];
    const totals: Record<number, number> = {};
    if (schematic) {
        addRequirements(selected.typeId, schematic.outputQuantity, relations.schematicsByOutput, totals);
    }
    const totalsByTier: Record<number, { typeId: number; amount: number }[]> = {};
    for (const [typeId, amount] of Object.entries(totals)) {
        const commodity = relations.commoditiesByTypeId[Number(typeId)];
        if (commodity) {
            (totalsByTier[commodity.tier] ??= []).push({ typeId: commodity.typeId, amount });
        }
    }
    const uses = [...new Set(relations.usesByTypeId[selected.typeId] ?? [])]
        .map((typeId) => relations.commoditiesByTypeId[typeId])
        .filter((commodity): commodity is Commodity => commodity !== undefined)
        .sort((first, second) => first.name.localeCompare(second.name));

    // Needed raw resources, or the material itself when it is one
    const neededResources = totalsByTier[0] ?? (selected.tier === 0 ? [{ typeId: selected.typeId, amount: 0 }] : []);

    const materialButton = (typeId: number, suffix?: React.ReactNode) => {
        const commodity = relations.commoditiesByTypeId[typeId];
        return (
            <button type="button" className="flex items-center gap-2 min-w-0 text-left hover:text-white" onClick={() => onSelect(typeId)}>
                <img src={getTypeIconUrl(typeId)} alt="" className="w-5 h-5 rounded shrink-0" loading="lazy" />
                <span className="text-slate-200 truncate">{commodity?.name ?? typeId}</span>
                <span className="text-[10px] text-eve-muted shrink-0">P{commodity?.tier}</span>
                {suffix}
            </button>
        );
    };

    return (
        <div className="bg-eve-card border border-eve-border rounded-lg overflow-hidden">
            <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 bg-black/30 border-b border-white/5">
                <span className="flex items-center gap-3">
                    <img src={getTypeIconUrl(selected.typeId)} alt="" className="w-8 h-8 rounded" />
                    <span>
                        <span className="block text-lg font-bold text-white">{selected.name} <span className="text-sm font-normal text-eve-muted">P{selected.tier}</span></span>
                        {schematic && (
                            <span className="block text-xs text-eve-muted">
                                Zyklus {Math.round(schematic.cycleTime / 60)} min, ergibt {schematic.outputQuantity} Stück
                                {schematic.planetTypes.length > 0 && schematic.planetTypes.length < ALL_PLANET_TYPE_COUNT && ` · Fabrik nur auf ${planetTypeList(schematic.planetTypes)}`}
                            </span>
                        )}
                    </span>
                </span>
            </div>
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 p-4 text-sm">
                <div>
                    <div className="text-[11px] text-eve-muted uppercase tracking-wider mb-2">Direkte Eingänge pro Zyklus</div>
                    {schematic ? (
                        <ul className="flex flex-col gap-1.5">
                            {schematic.inputs.map((input) => (
                                <li key={input.typeId} className="flex justify-between gap-3">
                                    {materialButton(input.typeId)}
                                    <span className="font-mono text-slate-300 shrink-0">{formatThousands(input.quantity)}</span>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <div className="text-eve-muted">
                            Rohstoff, abbaubar auf {planetTypeList(relations.planetTypesByResource[selected.typeId] ?? [])}.
                        </div>
                    )}
                </div>
                <div>
                    <div className="text-[11px] text-eve-muted uppercase tracking-wider mb-2" title="Alle Vorprodukte bis zum Rohstoff für einen Zyklus">Gesamtbedarf pro Zyklus</div>
                    {Object.keys(totalsByTier).length === 0 ? (
                        <div className="text-eve-muted">-</div>
                    ) : (
                        <div className="flex flex-col gap-3">
                            {Object.keys(totalsByTier).map(Number).sort((first, second) => second - first).map((tier) => (
                                <ul key={tier} className="flex flex-col gap-1.5">
                                    {totalsByTier[tier].sort((first, second) => second.amount - first.amount).map((entry) => (
                                        <li key={entry.typeId} className="flex justify-between gap-3">
                                            {materialButton(entry.typeId)}
                                            <span className="font-mono text-slate-300 shrink-0">{formatThousands(Math.round(entry.amount))}</span>
                                        </li>
                                    ))}
                                </ul>
                            ))}
                        </div>
                    )}
                </div>
                <div className="flex flex-col gap-4">
                    <div>
                        <div className="text-[11px] text-eve-muted uppercase tracking-wider mb-2">Rohstoffe und Planetentypen</div>
                        {neededResources.length === 0 ? (
                            <div className="text-eve-muted">-</div>
                        ) : (
                            <ul className="flex flex-col gap-1.5">
                                {neededResources.map((entry) => (
                                    <li key={entry.typeId} className="flex flex-col">
                                        {materialButton(entry.typeId)}
                                        <span className="text-[11px] text-eve-muted pl-7">{planetTypeList(relations.planetTypesByResource[entry.typeId] ?? [])}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div>
                        <div className="text-[11px] text-eve-muted uppercase tracking-wider mb-2">Wird verwendet für</div>
                        {uses.length === 0 ? (
                            <div className="text-eve-muted">Endprodukt</div>
                        ) : (
                            <ul className="flex flex-col gap-1.5">
                                {uses.map((commodity) => <li key={commodity.typeId}>{materialButton(commodity.typeId)}</li>)}
                            </ul>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
