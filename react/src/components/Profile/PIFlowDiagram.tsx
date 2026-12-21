import React, { useMemo, useState } from 'react';
import { formatThousands } from '../../utils/numberFormat';

export interface FlowNode {
    typeId: number;
    name: string;
    tier: number;
    producedPerHour: number;
    consumedPerHour: number;
    producedAtCapacityPerHour: number;
    consumedAtCapacityPerHour: number;
    stock: number;
    planets: number;
    factories: number;
}

export interface FlowEdge {
    fromTypeId: number;
    toTypeId: number;
    perHour: number;
}

interface PIFlowDiagramProps {
    nodes: FlowNode[];
    edges: FlowEdge[];
    getTypeIconUrl: (typeId: number) => string;
}

interface PositionedNode extends FlowNode {
    x: number;
    y: number;
}

const NODE_WIDTH = 200;
const NODE_HEIGHT = 62;
const NODE_GAP = 10;
const COLUMN_GAP = 90;
const HEADER_HEIGHT = 28;
const MAX_EDGE_WIDTH = 7;

// Share of the producing factories' capacity that is actually used
export function utilizationPercent(node: FlowNode): number | null {
    return node.producedAtCapacityPerHour > 0 ? Math.round(100 * node.producedPerHour / node.producedAtCapacityPerHour) : null;
}

// What consumers would need on top to run at full capacity, only when this material is what holds them back
export function capacityShortfallPerHour(node: FlowNode): number {
    // Not produced at all: taken from stock, never the limit
    if (node.producedPerHour <= 0) {
        return 0;
    }
    const hasSurplus = node.producedPerHour - node.consumedPerHour > node.consumedPerHour * 0.01;
    const shortfall = node.consumedAtCapacityPerHour - node.consumedPerHour;
    return !hasSurplus && shortfall > node.consumedAtCapacityPerHour * 0.01 ? shortfall : 0;
}

// Status colors: taken from stock, bottleneck, end product (not used further), balanced or surplus
function nodeColor(node: FlowNode): string {
    if (node.producedPerHour + 0.001 < node.consumedPerHour) {
        return '#fb7185';
    }
    if (capacityShortfallPerHour(node) > 0) {
        return '#fbbf24';
    }
    if (node.consumedPerHour === 0) {
        return '#38bdf8';
    }
    return '#34d399';
}

function nodeTooltip(node: FlowNode): string {
    const lines = [`Lager: ${formatThousands(node.stock)}`];
    const utilization = utilizationPercent(node);
    if (utilization !== null) {
        lines.push(`Fabriken ausgelastet zu ${utilization} %`);
    }
    const shortfall = capacityShortfallPerHour(node);
    if (shortfall > 0) {
        lines.push(`Engpass: für volle Auslastung der Verbraucher fehlen ${perDay(shortfall)} pro Tag`);
    }
    return lines.join('\n');
}

function perDay(perHour: number): string {
    return formatThousands(Math.round(perHour * 24));
}

/**
 * Orders each tier column so inputs sit near the products they feed: the highest tier by name,
 * lower tiers by the average position of their consumers.
 */
function layoutNodes(nodes: FlowNode[], edges: FlowEdge[]): { positioned: PositionedNode[]; width: number; height: number; tiers: number[] } {
    const tiers = Array.from(new Set(nodes.map((node) => node.tier))).sort((first, second) => first - second);
    const nodesByTier: Record<number, FlowNode[]> = {};
    for (const node of nodes) {
        (nodesByTier[node.tier] ??= []).push(node);
    }

    const rowByTypeId: Record<number, number> = {};
    for (let tierIndex = tiers.length - 1; tierIndex >= 0; tierIndex--) {
        const tierNodes = nodesByTier[tiers[tierIndex]];
        const sortKeys: Record<number, number> = {};
        for (const node of tierNodes) {
            const targetRows: number[] = [];
            for (const edge of edges) {
                if (edge.fromTypeId === node.typeId && rowByTypeId[edge.toTypeId] !== undefined) {
                    targetRows.push(rowByTypeId[edge.toTypeId]);
                }
            }
            sortKeys[node.typeId] = targetRows.length > 0 ? targetRows.reduce((sum, row) => sum + row, 0) / targetRows.length : Number.MAX_SAFE_INTEGER;
        }
        tierNodes.sort((first, second) => sortKeys[first.typeId] - sortKeys[second.typeId] || first.name.localeCompare(second.name));
        tierNodes.forEach((node, index) => {
            rowByTypeId[node.typeId] = index;
        });
    }

    let maxRows = 0;
    for (const tier of tiers) {
        maxRows = Math.max(maxRows, nodesByTier[tier].length);
    }
    const height = HEADER_HEIGHT + maxRows * (NODE_HEIGHT + NODE_GAP);

    const positioned: PositionedNode[] = [];
    tiers.forEach((tier, columnIndex) => {
        const columnNodes = nodesByTier[tier];
        const columnHeight = columnNodes.length * (NODE_HEIGHT + NODE_GAP);
        const offsetY = HEADER_HEIGHT + (height - HEADER_HEIGHT - columnHeight) / 2;
        columnNodes.forEach((node, rowIndex) => {
            positioned.push({ ...node, x: columnIndex * (NODE_WIDTH + COLUMN_GAP), y: offsetY + rowIndex * (NODE_HEIGHT + NODE_GAP) });
        });
    });

    return { positioned, width: tiers.length * NODE_WIDTH + (tiers.length - 1) * COLUMN_GAP, height, tiers };
}

// Shows how materials move from P1 up to the end products, edge width follows the hourly amount
export default function PIFlowDiagram({ nodes, edges, getTypeIconUrl }: PIFlowDiagramProps) {
    const [hoveredTypeId, setHoveredTypeId] = useState<number | null>(null);
    const { positioned, width, height, tiers } = useMemo(() => layoutNodes(nodes, edges), [nodes, edges]);

    const nodesByTypeId = useMemo(() => {
        const map: Record<number, PositionedNode> = {};
        for (const node of positioned) {
            map[node.typeId] = node;
        }
        return map;
    }, [positioned]);

    // Widths are relative within each source tier, P1 amounts would otherwise dwarf everything else
    const maxRateByTier = useMemo(() => {
        const map: Record<number, number> = {};
        for (const edge of edges) {
            const source = nodesByTypeId[edge.fromTypeId];
            if (source) {
                map[source.tier] = Math.max(map[source.tier] ?? 0, edge.perHour);
            }
        }
        return map;
    }, [edges, nodesByTypeId]);

    if (positioned.length === 0) {
        return <div className="bg-eve-card border border-eve-border rounded-lg p-6 text-center text-eve-muted">Keine Produktion vorhanden.</div>;
    }

    const isConnected = (edge: FlowEdge) => hoveredTypeId === null || edge.fromTypeId === hoveredTypeId || edge.toTypeId === hoveredTypeId;

    return (
        <div className="bg-eve-card border border-eve-border rounded-lg p-4 overflow-x-auto">
            <div className="flex flex-wrap gap-4 text-[11px] text-eve-muted mb-3">
                <span><span className="inline-block w-2.5 h-2.5 rounded-sm mr-1 align-middle" style={{ background: '#fb7185' }}></span>aus Lager oder Zukauf (nicht hergestellt)</span>
                <span><span className="inline-block w-2.5 h-2.5 rounded-sm mr-1 align-middle" style={{ background: '#fbbf24' }}></span>Engpass, Verbraucher nicht voll ausgelastet</span>
                <span><span className="inline-block w-2.5 h-2.5 rounded-sm mr-1 align-middle" style={{ background: '#34d399' }}></span>gedeckt</span>
                <span><span className="inline-block w-2.5 h-2.5 rounded-sm mr-1 align-middle" style={{ background: '#38bdf8' }}></span>Endprodukt</span>
                <span>Linienstärke = Menge pro Stunde (relativ je Stufe)</span>
            </div>
            <svg width={width} height={height} className="block" role="img" aria-label="PI-Materialfluss">
                {tiers.map((tier, columnIndex) => (
                    <text key={tier} x={columnIndex * (NODE_WIDTH + COLUMN_GAP)} y={16} fill="#94a3b8" fontSize={12} fontWeight={700}>
                        P{tier}
                    </text>
                ))}
                {edges.map((edge) => {
                    const source = nodesByTypeId[edge.fromTypeId];
                    const target = nodesByTypeId[edge.toTypeId];
                    if (!source || !target) {
                        return null;
                    }
                    const startX = source.x + NODE_WIDTH;
                    const startY = source.y + NODE_HEIGHT / 2;
                    const endX = target.x;
                    const endY = target.y + NODE_HEIGHT / 2;
                    const middleX = (startX + endX) / 2;
                    const strokeWidth = 1 + (MAX_EDGE_WIDTH - 1) * Math.sqrt(edge.perHour / (maxRateByTier[source.tier] || 1));
                    const isShort = source.producedPerHour + 0.001 < source.consumedPerHour;
                    return (
                        <path
                            key={`${edge.fromTypeId}-${edge.toTypeId}`}
                            d={`M ${startX} ${startY} C ${middleX} ${startY}, ${middleX} ${endY}, ${endX} ${endY}`}
                            fill="none"
                            stroke={isShort ? '#fb7185' : '#64748b'}
                            strokeWidth={strokeWidth}
                            strokeOpacity={isConnected(edge) ? (hoveredTypeId === null ? 0.45 : 0.9) : 0.06}
                        >
                            <title>{`${source.name} → ${target.name}: ${perDay(edge.perHour)} pro Tag`}</title>
                        </path>
                    );
                })}
                {positioned.map((node) => (
                    <foreignObject key={node.typeId} x={node.x} y={node.y} width={NODE_WIDTH} height={NODE_HEIGHT}>
                        <div
                            className="h-full flex gap-2 items-center rounded-md border border-white/10 bg-[#0a0f1d] pl-0 pr-2 overflow-hidden cursor-default"
                            style={{ opacity: hoveredTypeId === null || hoveredTypeId === node.typeId || edges.some((edge) => isConnected(edge) && (edge.fromTypeId === node.typeId || edge.toTypeId === node.typeId)) ? 1 : 0.35 }}
                            onMouseEnter={() => setHoveredTypeId(node.typeId)}
                            onMouseLeave={() => setHoveredTypeId(null)}
                            title={nodeTooltip(node)}
                        >
                            <span className="self-stretch w-1 shrink-0" style={{ background: nodeColor(node) }}></span>
                            <img src={getTypeIconUrl(node.typeId)} alt="" className="w-6 h-6 rounded shrink-0" loading="lazy" />
                            <span className="min-w-0 leading-tight">
                                <span className="block text-[12px] text-slate-100 truncate">{node.name}</span>
                                <span className="block text-[10px] font-mono text-slate-400">
                                    <span className="text-emerald-300">+{perDay(node.producedPerHour)}</span>{' '}
                                    <span className="text-rose-300">-{perDay(node.consumedPerHour)}</span> /Tag
                                </span>
                                <span className="block text-[10px] text-eve-muted">
                                    {node.planets} Planeten · {node.factories} Fabriken{utilizationPercent(node) !== null && ` · ${utilizationPercent(node)} %`}
                                </span>
                            </span>
                        </div>
                    </foreignObject>
                ))}
            </svg>
        </div>
    );
}
