import React, { useEffect, useMemo, useState } from 'react';
import { formatThousands } from '../../utils/numberFormat';
import { useCollapsedSections } from '../../utils/collapsedSections';
import CollapseAllButtons from './CollapseAllButtons';

interface StockLocation {
    location: string;
    system: string | null;
    path: string;
    owner: string;
    quantity: number;
}

interface StockItem {
    typeId: number;
    name: string;
    tier: number;
    total: number;
    locations: StockLocation[];
}

interface StockTier {
    tier: number;
    total: number;
    items: StockItem[];
}

interface TierTarget {
    min: number;
    max: number;
}

// PHP serializes the tier map as a list when keys are 0..4
type TierTargets = Record<number, TierTarget>;

interface StockResponse {
    tiers: StockTier[];
    targets: TierTargets | TierTarget[];
}

type StockStatus = 'none' | 'low' | 'ok' | 'high';
type SortMode = 'quantity' | 'name';

interface PIStockOverviewProps {
    stockUrl: string;
    stockTargetsUrl: string;
    getTypeIconUrl: (typeId: number) => string;
}

const TIER_LABELS: Record<number, string> = {
    0: 'Rohstoffe',
    1: 'Basic Commodities',
    2: 'Refined Commodities',
    3: 'Specialized Commodities',
    4: 'Advanced Commodities',
};

const STATUS_STYLES: Record<StockStatus, { text: string; bar: string }> = {
    none: { text: 'text-slate-200', bar: 'bg-slate-500/50' },
    low: { text: 'text-rose-300', bar: 'bg-rose-500/70' },
    ok: { text: 'text-emerald-300', bar: 'bg-emerald-500/70' },
    high: { text: 'text-sky-300', bar: 'bg-sky-500/70' },
};

const POPOVER_WIDTH = 360;
const HIDE_EMPTY_STORAGE_KEY = 'pi_stock_hide_empty';
const SORT_STORAGE_KEY = 'pi_stock_sort';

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

function normalizeTargets(targets: TierTargets | TierTarget[]): TierTargets {
    const normalized: TierTargets = {};
    for (let tier = 0; tier <= 4; tier++) {
        const tierTarget = (targets as Record<number, TierTarget | undefined>)[tier];
        normalized[tier] = { min: tierTarget?.min ?? 0, max: tierTarget?.max ?? 0 };
    }
    return normalized;
}

function getStockStatus(quantity: number, target: TierTarget): StockStatus {
    if (target.min > 0 && quantity < target.min) {
        return 'low';
    }
    if (target.max > 0 && quantity > target.max) {
        return 'high';
    }
    if (target.min > 0 || target.max > 0) {
        return 'ok';
    }
    return 'none';
}

// Bar is scaled to the upper bound, or twice the lower bound when only a minimum is set
function getBarPercent(quantity: number, target: TierTarget, tierMaximum: number): number {
    const scale = target.max > 0 ? target.max : target.min > 0 ? target.min * 2 : tierMaximum;
    if (scale <= 0) {
        return 0;
    }
    return Math.min(100, (quantity / scale) * 100);
}

export default function PIStockOverview({ stockUrl, stockTargetsUrl, getTypeIconUrl }: PIStockOverviewProps) {
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [tiers, setTiers] = useState<StockTier[]>([]);
    const [targets, setTargets] = useState<TierTargets>(normalizeTargets([]));
    const [draftTargets, setDraftTargets] = useState<TierTargets>(normalizeTargets([]));
    const [showTargetEditor, setShowTargetEditor] = useState(false);
    const [savingTargets, setSavingTargets] = useState(false);
    const [saveMessage, setSaveMessage] = useState<string | null>(null);
    const [hideEmpty, setHideEmpty] = useState(() => readStoredValue(HIDE_EMPTY_STORAGE_KEY, '1') === '1');
    const [sortMode, setSortMode] = useState<SortMode>(() => (readStoredValue(SORT_STORAGE_KEY, 'quantity') === 'name' ? 'name' : 'quantity'));
    const [popover, setPopover] = useState<{ item: StockItem; top: number; left: number } | null>(null);
    const collapsedTiers = useCollapsedSections('pi_stock_collapsed');
    const tierKeys = tiers.map((tier) => String(tier.tier));

    useEffect(() => {
        setLoading(true);
        fetch(stockUrl, { credentials: 'same-origin' })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Fehler beim Laden der Lagerbestände.');
                }
                return response.json();
            })
            .then((data: StockResponse) => {
                const loadedTargets = normalizeTargets(data.targets);
                setTiers(data.tiers);
                setTargets(loadedTargets);
                setDraftTargets(loadedTargets);
                setLoading(false);
            })
            .catch((loadError) => {
                setError(loadError.message || 'Ein unbekannter Fehler ist aufgetreten.');
                setLoading(false);
            });
    }, [stockUrl]);

    const visibleTiers = useMemo(() => {
        return tiers.map((tier) => {
            const items = tier.items.filter((item) => !hideEmpty || item.total > 0);
            const sortedItems = [...items].sort((first, second) => {
                if (sortMode === 'name') {
                    return first.name.localeCompare(second.name);
                }
                return second.total - first.total || first.name.localeCompare(second.name);
            });
            return { ...tier, items: sortedItems };
        });
    }, [tiers, hideEmpty, sortMode]);

    const toggleHideEmpty = () => {
        const nextValue = !hideEmpty;
        setHideEmpty(nextValue);
        writeStoredValue(HIDE_EMPTY_STORAGE_KEY, nextValue ? '1' : '0');
    };

    const changeSortMode = (nextMode: SortMode) => {
        setSortMode(nextMode);
        writeStoredValue(SORT_STORAGE_KEY, nextMode);
    };

    const updateDraftTarget = (tier: number, bound: keyof TierTarget, rawValue: string) => {
        const digits = rawValue.replace(/\D/g, '');
        const value = digits === '' ? 0 : parseInt(digits, 10);
        setDraftTargets((previous) => ({ ...previous, [tier]: { ...previous[tier], [bound]: value } }));
    };

    const saveTargets = async () => {
        setSavingTargets(true);
        setSaveMessage(null);
        try {
            const response = await fetch(stockTargetsUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ targets: draftTargets }),
            });
            const data = await response.json().catch(() => null);
            if (!response.ok) {
                throw new Error(data?.error || 'Sollbestände konnten nicht gespeichert werden.');
            }
            const savedTargets = normalizeTargets(data.targets);
            setTargets(savedTargets);
            setDraftTargets(savedTargets);
            setSaveMessage('Gespeichert.');
        } catch (saveError) {
            setSaveMessage(saveError instanceof Error ? saveError.message : 'Speichern fehlgeschlagen.');
        } finally {
            setSavingTargets(false);
        }
    };

    const showPopover = (event: React.MouseEvent<HTMLDivElement>, item: StockItem) => {
        const rect = event.currentTarget.getBoundingClientRect();
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - POPOVER_WIDTH - 8));
        setPopover({ item, top: rect.bottom + 4, left });
    };

    if (loading) {
        return (
            <div className="flex flex-col items-center justify-center p-16 text-eve-muted gap-4">
                <div className="w-10 h-10 border-4 border-eve-primary/10 border-t-eve-primary rounded-full animate-spin"></div>
                <p>Lade Lagerbestände...</p>
            </div>
        );
    }

    if (error) {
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
                    Abgeholte PI-Materialien aus Hangars, Containern, Schiffsladeräumen und persönlichen Corp-Hangars aller Charaktere.
                    Inhalte von Zollämtern und Planeten zählen nicht mit.
                </p>
                <div className="flex flex-wrap items-center gap-4 text-sm">
                    <label className="flex items-center gap-2 cursor-pointer text-slate-300">
                        <input type="checkbox" checked={hideEmpty} onChange={toggleHideEmpty} />
                        Leere ausblenden
                    </label>
                    <select
                        className="bg-black/40 border border-eve-border rounded px-2 py-1 text-slate-200"
                        value={sortMode}
                        onChange={(event) => changeSortMode(event.target.value as SortMode)}
                    >
                        <option value="quantity">Nach Menge</option>
                        <option value="name">Nach Name</option>
                    </select>
                    <button
                        type="button"
                        className="px-3 py-1 rounded border border-eve-primary/40 text-eve-primary hover:bg-eve-primary/10"
                        onClick={() => setShowTargetEditor(!showTargetEditor)}
                    >
                        Sollbestände {showTargetEditor ? 'ausblenden' : 'bearbeiten'}
                    </button>
                    <CollapseAllButtons onCollapseAll={() => collapsedTiers.setAll(tierKeys, true)} onExpandAll={() => collapsedTiers.setAll(tierKeys, false)} />
                </div>
            </div>

            {showTargetEditor && (
                <div className="bg-eve-card border border-eve-border rounded-lg p-4">
                    <p className="text-xs text-eve-muted mt-0 mb-3">
                        Gilt je Material der Stufe. Unter dem Minimum wird rot markiert, über dem Maximum blau (Überschuss). 0 = keine Grenze.
                    </p>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                        {[0, 1, 2, 3, 4].map((tier) => (
                            <div key={tier} className="bg-black/30 border border-white/5 rounded-md p-3">
                                <div className="text-sm font-bold text-white mb-2">P{tier} <span className="font-normal text-eve-muted">{TIER_LABELS[tier]}</span></div>
                                <label className="block text-xs text-eve-muted mb-1">Minimum</label>
                                <input
                                    type="text"
                                    inputMode="numeric"
                                    className="w-full bg-black/40 border border-eve-border rounded px-2 py-1 text-right font-mono text-slate-200 mb-2"
                                    value={draftTargets[tier].min > 0 ? formatThousands(draftTargets[tier].min) : ''}
                                    placeholder="0"
                                    onChange={(event) => updateDraftTarget(tier, 'min', event.target.value)}
                                />
                                <label className="block text-xs text-eve-muted mb-1">Maximum</label>
                                <input
                                    type="text"
                                    inputMode="numeric"
                                    className="w-full bg-black/40 border border-eve-border rounded px-2 py-1 text-right font-mono text-slate-200"
                                    value={draftTargets[tier].max > 0 ? formatThousands(draftTargets[tier].max) : ''}
                                    placeholder="0"
                                    onChange={(event) => updateDraftTarget(tier, 'max', event.target.value)}
                                />
                            </div>
                        ))}
                    </div>
                    <div className="flex items-center gap-3 mt-3">
                        <button
                            type="button"
                            className="px-4 py-1.5 rounded bg-eve-primary/20 border border-eve-primary/50 text-eve-primary hover:bg-eve-primary/30 disabled:opacity-50"
                            disabled={savingTargets}
                            onClick={saveTargets}
                        >
                            {savingTargets ? 'Speichere...' : 'Speichern'}
                        </button>
                        {saveMessage && <span className="text-xs text-eve-muted">{saveMessage}</span>}
                    </div>
                </div>
            )}

            <div className="flex flex-col gap-4">
                {visibleTiers.map((tier) => (
                    <TierCard
                        key={tier.tier}
                        tier={tier}
                        isCollapsed={collapsedTiers.isCollapsed(String(tier.tier))}
                        onToggle={() => collapsedTiers.toggle(String(tier.tier))}
                        target={targets[tier.tier]}
                        getTypeIconUrl={getTypeIconUrl}
                        onItemEnter={showPopover}
                        onItemLeave={() => setPopover(null)}
                    />
                ))}
            </div>

            {popover && <LocationPopover item={popover.item} top={popover.top} left={popover.left} />}
        </div>
    );
}

interface TierCardProps {
    tier: StockTier;
    isCollapsed: boolean;
    onToggle: () => void;
    target: TierTarget;
    getTypeIconUrl: (typeId: number) => string;
    onItemEnter: (event: React.MouseEvent<HTMLDivElement>, item: StockItem) => void;
    onItemLeave: () => void;
}

function TierCard({ tier, isCollapsed, onToggle, target, getTypeIconUrl, onItemEnter, onItemLeave }: TierCardProps) {
    let lowCount = 0;
    let highCount = 0;
    let tierMaximum = 0;
    for (const item of tier.items) {
        const status = getStockStatus(item.total, target);
        if (status === 'low') {
            lowCount++;
        } else if (status === 'high') {
            highCount++;
        }
        tierMaximum = Math.max(tierMaximum, item.total);
    }

    return (
        <div className="bg-eve-card border border-eve-border rounded-lg overflow-hidden">
            <button
                type="button"
                className={`w-full flex justify-between items-center gap-3 p-4 bg-black/30 text-left ${isCollapsed ? '' : 'border-b border-white/5'}`}
                onClick={onToggle}
                aria-expanded={!isCollapsed}
            >
                <div>
                    <h3 className="text-lg font-bold text-white m-0">
                        P{tier.tier} <span className="text-sm font-normal text-eve-muted">{TIER_LABELS[tier.tier]}</span>
                    </h3>
                    <div className="text-xs text-eve-muted mt-1">
                        {target.min > 0 || target.max > 0
                            ? `Soll: ${target.min > 0 ? formatThousands(target.min) : '0'} bis ${target.max > 0 ? formatThousands(target.max) : 'unbegrenzt'}`
                            : 'Kein Sollbestand definiert'}
                    </div>
                </div>
                <div className="flex items-center gap-4">
                    <div className="text-right">
                        <div className="font-mono text-white">{formatThousands(tier.total)}</div>
                        <div className="text-xs">
                            {lowCount > 0 && <span className="text-rose-300 mr-2">{lowCount} unter Soll</span>}
                            {highCount > 0 && <span className="text-sky-300">{highCount} Überschuss</span>}
                        </div>
                    </div>
                    <span className="text-eve-muted">{isCollapsed ? '▶' : '▼'}</span>
                </div>
            </button>

            {isCollapsed ? null : tier.items.length === 0 ? (
                <div className="p-4 text-sm text-eve-muted">Keine Materialien auf Lager.</div>
            ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-x-6 px-2 py-2">
                    {tier.items.map((item) => {
                        const status = getStockStatus(item.total, target);
                        const styles = STATUS_STYLES[status];
                        return (
                            <div
                                key={item.typeId}
                                className="flex items-center gap-3 px-3 py-2.5 rounded hover:bg-white/5 cursor-help"
                                onMouseEnter={(event) => onItemEnter(event, item)}
                                onMouseLeave={onItemLeave}
                            >
                                <img src={getTypeIconUrl(item.typeId)} alt="" className="w-7 h-7 rounded shrink-0" loading="lazy" />
                                <div className="min-w-0 flex-grow">
                                    <div className="flex justify-between gap-2">
                                        <span className="text-sm text-slate-200 truncate">{item.name}</span>
                                        <span className={`font-mono text-sm shrink-0 ${styles.text}`}>{formatThousands(item.total)}</span>
                                    </div>
                                    <div className="h-1 mt-1 rounded bg-white/5 overflow-hidden">
                                        <div className={`h-full ${styles.bar}`} style={{ width: `${getBarPercent(item.total, target, tierMaximum)}%` }}></div>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

interface LocationPopoverProps {
    item: StockItem;
    top: number;
    left: number;
}

function LocationPopover({ item, top, left }: LocationPopoverProps) {
    return (
        <div
            className="fixed z-50 rounded-lg border border-eve-border bg-[#0a0f1d] p-3 text-left shadow-eve pointer-events-none"
            style={{ top, left, width: POPOVER_WIDTH }}
        >
            <div className="mb-2 text-xs font-semibold text-white">
                {item.name}: {formatThousands(item.total)} Stück eingelagert
            </div>
            {item.locations.length === 0 && <div className="text-[11px] text-eve-muted">Nichts eingelagert.</div>}
            {item.locations.map((location, index) => (
                <div key={index} className="flex justify-between gap-3 py-1 border-t border-white/5 text-[11px]">
                    <div className="min-w-0">
                        <div className="text-slate-200 break-words">{location.location}</div>
                        {location.path !== '' && <div className="text-eve-muted break-words">{location.path}</div>}
                        <div className="text-eve-muted">{location.owner}</div>
                    </div>
                    <div className="shrink-0 font-mono text-emerald-300">{formatThousands(location.quantity)}</div>
                </div>
            ))}
        </div>
    );
}
