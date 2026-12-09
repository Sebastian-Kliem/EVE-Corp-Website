import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { formatThousands } from '../../utils/numberFormat';
import PIFlowDiagram, { FlowEdge, FlowNode } from './PIFlowDiagram';
import { Destination, DestinationList, Material, MaterialBalance } from './PILogisticsOverview';
import CollapseAllButtons from './CollapseAllButtons';
import { useCollapsedSections } from '../../utils/collapsedSections';

interface Commodity {
    typeId: number;
    name: string;
    tier: number;
    volume: number;
}

interface Schematic {
    schematicId: number;
    name: string;
    cycleTime: number;
    outputTypeId: number;
    outputQuantity: number;
    inputs: { typeId: number; quantity: number }[];
    planetTypes: string[];
    tier: number;
}

interface Catalog {
    commodities: Commodity[];
    schematics: Schematic[];
    planetResources: Record<string, number[]>;
    characterNames: string[];
}

interface PlanLine {
    typeId: number;
    factories: number;
}

interface PlanPlanet {
    id: string;
    planetId: number | null;
    planetName: string;
    planetType: string;
    solarSystemName: string;
    characterName: string;
    lines: PlanLine[];
}

interface PlanSummary {
    id: number;
    name: string;
    planetCount: number;
    updatedAt: string | null;
}

interface Plan extends PlanSummary {
    planets: PlanPlanet[];
}

interface PlanetCheck {
    rawMaterials: { typeId: number; name: string; perHour: number; available: boolean }[];
    warnings: string[];
}

interface Evaluation {
    materials: Material[];
    destinations: Destination[];
    flow: { nodes: FlowNode[]; edges: FlowEdge[] };
    planets: Record<string, PlanetCheck>;
}

interface SystemResult {
    id: number;
    name: string;
    security: number | string;
    region: string;
}

interface SystemPlanet {
    planetId: number;
    name: string;
    type: string;
}

interface PlannerCharacter {
    name: string;
    accountGroup: string;
    accountName: string;
}

interface CharacterGroup {
    name: string;
    planets: PlanPlanet[];
}

interface AccountGroup {
    key: string;
    accountGroup: string;
    accountName: string;
    isPlanned: boolean;
    characters: CharacterGroup[];
}

interface PIPlannerProps {
    charactersList: PlannerCharacter[];
    plansUrl: string;
    stockUrl: string;
    getTypeIconUrl: (typeId: number) => string;
}

type ResultView = 'flow' | 'materials' | 'deliveries';
type SaveState = 'saved' | 'pending' | 'saving' | 'error';

const SECONDS_PER_HOUR = 3600;
const EVALUATE_DELAY_MS = 400;
const AUTOSAVE_DELAY_MS = 1500;
const SELECTED_PLAN_STORAGE_KEY = 'pi_planner_plan_id';
const TARGET_CHARACTER_STORAGE_KEY = 'pi_planner_target_character';
const PLANNED_ACCOUNT_LABEL = 'Geplante Charaktere';
const NO_CHARACTER_LABEL = 'Ohne Charakter';
const PLANET_TYPE_LABELS: Record<string, string> = {
    barren: 'Barren',
    gas: 'Gas',
    ice: 'Ice',
    lava: 'Lava',
    oceanic: 'Oceanic',
    plasma: 'Plasma',
    storm: 'Storm',
    temperate: 'Temperate',
    shattered: 'Shattered',
};

function readStoredValue(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function writeStoredValue(key: string, value: string): void {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Storage unavailable, the selection just is not remembered
    }
}

async function requestJson<T>(url: string, method = 'GET', body?: unknown): Promise<T> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: body !== undefined ? { 'Content-Type': 'application/json' } : undefined,
        body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    const data = await response.json().catch(() => null);
    if (!response.ok) {
        throw new Error(data?.error || `Anfrage fehlgeschlagen (${response.status}).`);
    }
    return data as T;
}

// Null when cancelled or empty
function askCharacterName(question: string, defaultName: string): string | null {
    const answer = window.prompt(question, defaultName);
    const name = answer?.trim() ?? '';
    return name !== '' ? name.slice(0, 100) : null;
}

function createEntryId(): string {
    return 'e' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
}

function planetTypeLabel(planetType: string): string {
    return PLANET_TYPE_LABELS[planetType] ?? planetType;
}

/**
 * Net hourly rates of one planet entry without P0: positive is shipped out, negative must be delivered.
 */
function computeNetRates(planet: PlanPlanet, schematicsByOutput: Record<number, Schematic>, commoditiesByTypeId: Record<number, Commodity>): Record<number, number> {
    const netRates: Record<number, number> = {};
    for (const line of planet.lines) {
        const schematic = schematicsByOutput[line.typeId];
        if (!schematic) {
            continue;
        }
        const cyclesPerHour = (SECONDS_PER_HOUR / schematic.cycleTime) * line.factories;
        netRates[schematic.outputTypeId] = (netRates[schematic.outputTypeId] ?? 0) + schematic.outputQuantity * cyclesPerHour;
        for (const input of schematic.inputs) {
            if ((commoditiesByTypeId[input.typeId]?.tier ?? 0) === 0) {
                continue;
            }
            netRates[input.typeId] = (netRates[input.typeId] ?? 0) - input.quantity * cyclesPerHour;
        }
    }
    return netRates;
}

/**
 * Groups plan entries like the planet overview: account, then character, then planet.
 * Characters that are not linked yet end up in one group at the end.
 */
function groupByAccount(planets: PlanPlanet[], charactersList: PlannerCharacter[]): AccountGroup[] {
    const accountByCharacter: Record<string, PlannerCharacter> = {};
    for (const character of charactersList) {
        accountByCharacter[character.name.toLowerCase()] = character;
    }

    const groups: Record<string, AccountGroup> = {};
    for (const planet of planets) {
        const characterName = planet.characterName.trim() || NO_CHARACTER_LABEL;
        const account = accountByCharacter[characterName.toLowerCase()];
        const key = account ? `${account.accountGroup}:::${account.accountName}` : PLANNED_ACCOUNT_LABEL;
        if (!groups[key]) {
            groups[key] = {
                key,
                accountGroup: account?.accountGroup ?? '',
                accountName: account?.accountName ?? PLANNED_ACCOUNT_LABEL,
                isPlanned: !account,
                characters: [],
            };
        }
        let characterGroup = groups[key].characters.find((entry) => entry.name.toLowerCase() === characterName.toLowerCase());
        if (!characterGroup) {
            characterGroup = { name: account?.name ?? characterName, planets: [] };
            groups[key].characters.push(characterGroup);
        }
        characterGroup.planets.push(planet);
    }

    const sortedGroups = Object.values(groups).sort((first, second) =>
        Number(first.isPlanned) - Number(second.isPlanned)
        || first.accountGroup.localeCompare(second.accountGroup)
        || first.accountName.localeCompare(second.accountName));
    for (const group of sortedGroups) {
        group.characters.sort((first, second) => first.name.localeCompare(second.name));
        for (const character of group.characters) {
            character.planets.sort((first, second) => first.planetName.localeCompare(second.planetName, undefined, { numeric: true }));
        }
    }

    return sortedGroups;
}

export default function PIPlanner({ charactersList, plansUrl, stockUrl, getTypeIconUrl }: PIPlannerProps) {
    const [catalog, setCatalog] = useState<Catalog | null>(null);
    const [plans, setPlans] = useState<PlanSummary[]>([]);
    const [plan, setPlan] = useState<Plan | null>(null);
    const [isDirty, setIsDirty] = useState(false);
    const [saveState, setSaveState] = useState<SaveState>('saved');
    const [evaluation, setEvaluation] = useState<Evaluation | null>(null);
    const [stockByTypeId, setStockByTypeId] = useState<Record<number, number>>({});
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [resultView, setResultView] = useState<ResultView>('flow');
    const [intervalDays, setIntervalDays] = useState(7);
    const [targetCharacter, setTargetCharacter] = useState(() => readStoredValue(TARGET_CHARACTER_STORAGE_KEY) ?? '');
    const collapsedSections = useCollapsedSections('pi_planner_collapsed');
    const evaluateTimer = useRef<number | null>(null);
    const autosaveTimer = useRef<number | null>(null);
    // Bumped on every edit, a save only marks the plan clean if nothing changed meanwhile
    const revision = useRef(0);
    const latestPlan = useRef<Plan | null>(null);
    const hasUnsavedChanges = useRef(false);

    const schematicsByOutput = useMemo(() => {
        const map: Record<number, Schematic> = {};
        for (const schematic of catalog?.schematics ?? []) {
            map[schematic.outputTypeId] = schematic;
        }
        return map;
    }, [catalog]);

    const commoditiesByTypeId = useMemo(() => {
        const map: Record<number, Commodity> = {};
        for (const commodity of catalog?.commodities ?? []) {
            map[commodity.typeId] = commodity;
        }
        return map;
    }, [catalog]);

    const loadPlan = useCallback(async (planId: number) => {
        try {
            const loaded = await requestJson<Plan>(`${plansUrl}/${planId}`);
            setPlan(loaded);
            setIsDirty(false);
            setSaveState('saved');
            writeStoredValue(SELECTED_PLAN_STORAGE_KEY, String(planId));
        } catch (loadError) {
            setError(loadError instanceof Error ? loadError.message : 'Plan konnte nicht geladen werden.');
        }
    }, [plansUrl]);

    useEffect(() => {
        Promise.all([
            requestJson<Catalog>(`${plansUrl}/catalog`),
            requestJson<PlanSummary[]>(plansUrl),
            requestJson<{ tiers: { items: { typeId: number; total: number }[] }[] }>(stockUrl),
        ])
            .then(([loadedCatalog, loadedPlans, stock]) => {
                setCatalog(loadedCatalog);
                setPlans(loadedPlans);
                const stockMap: Record<number, number> = {};
                for (const tier of stock.tiers) {
                    for (const item of tier.items) {
                        stockMap[item.typeId] = item.total;
                    }
                }
                setStockByTypeId(stockMap);
                const storedPlanId = parseInt(readStoredValue(SELECTED_PLAN_STORAGE_KEY) ?? '', 10);
                const initialPlan = loadedPlans.find((entry) => entry.id === storedPlanId) ?? loadedPlans[0];
                if (initialPlan) {
                    loadPlan(initialPlan.id);
                }
            })
            .catch((loadError) => setError(loadError instanceof Error ? loadError.message : 'Planung konnte nicht geladen werden.'));
    }, [plansUrl, stockUrl, loadPlan]);

    // Re-evaluate shortly after each change, unsaved edits included
    useEffect(() => {
        if (!plan) {
            setEvaluation(null);
            return;
        }
        if (evaluateTimer.current !== null) {
            window.clearTimeout(evaluateTimer.current);
        }
        evaluateTimer.current = window.setTimeout(() => {
            requestJson<Evaluation>(`${plansUrl}/evaluate`, 'POST', { planets: plan.planets })
                .then(setEvaluation)
                .catch((evaluateError) => setError(evaluateError instanceof Error ? evaluateError.message : 'Auswertung fehlgeschlagen.'));
        }, EVALUATE_DELAY_MS);
        return () => {
            if (evaluateTimer.current !== null) {
                window.clearTimeout(evaluateTimer.current);
            }
        };
    }, [plan?.planets, plansUrl]);

    useEffect(() => {
        latestPlan.current = plan;
        hasUnsavedChanges.current = isDirty;
    }, [plan, isDirty]);

    const savePlanNow = useCallback(async (planToSave: Plan): Promise<boolean> => {
        if (autosaveTimer.current !== null) {
            window.clearTimeout(autosaveTimer.current);
            autosaveTimer.current = null;
        }
        const savedRevision = revision.current;
        setSaveState('saving');
        try {
            const saved = await requestJson<Plan>(`${plansUrl}/${planToSave.id}`, 'PUT', { name: planToSave.name, planets: planToSave.planets });
            setPlans((current) => current.map((entry) => (entry.id === saved.id ? { ...entry, name: saved.name, planetCount: saved.planetCount, updatedAt: saved.updatedAt } : entry)));
            if (revision.current === savedRevision) {
                setIsDirty(false);
                setSaveState('saved');
            } else {
                setSaveState('pending');
            }
            return true;
        } catch {
            setSaveState('error');
            return false;
        }
    }, [plansUrl]);

    // Save shortly after the last edit
    useEffect(() => {
        if (!plan || !isDirty) {
            return;
        }
        if (autosaveTimer.current !== null) {
            window.clearTimeout(autosaveTimer.current);
        }
        autosaveTimer.current = window.setTimeout(() => {
            autosaveTimer.current = null;
            savePlanNow(plan);
        }, AUTOSAVE_DELAY_MS);
    }, [plan, isDirty, savePlanNow]);

    // Leaving the page or the planner tab must not lose the last edits
    useEffect(() => {
        const saveOnLeave = () => {
            const planToSave = latestPlan.current;
            if (!planToSave || !hasUnsavedChanges.current) {
                return;
            }
            hasUnsavedChanges.current = false;
            fetch(`${plansUrl}/${planToSave.id}`, {
                method: 'PUT',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ name: planToSave.name, planets: planToSave.planets }),
            }).catch(() => undefined);
        };
        window.addEventListener('pagehide', saveOnLeave);
        return () => {
            window.removeEventListener('pagehide', saveOnLeave);
            if (autosaveTimer.current !== null) {
                window.clearTimeout(autosaveTimer.current);
            }
            saveOnLeave();
        };
    }, [plansUrl]);

    // Saves pending edits before another plan is opened, created or deleted
    const flushPendingSave = async (): Promise<boolean> => {
        if (!plan || !isDirty) {
            return true;
        }
        const saved = await savePlanNow(plan);
        if (!saved) {
            setError('Änderungen konnten nicht gespeichert werden.');
        }
        return saved;
    };

    const markChanged = () => {
        revision.current++;
        setIsDirty(true);
        setSaveState('pending');
    };

    const evaluationWithStock = useMemo(() => {
        if (!evaluation) {
            return null;
        }
        return {
            ...evaluation,
            materials: evaluation.materials.map((material) => ({ ...material, stock: stockByTypeId[material.typeId] ?? 0 })),
            destinations: evaluation.destinations.map((destination) => ({
                ...destination,
                deliveries: destination.deliveries.map((delivery) => ({ ...delivery, stock: stockByTypeId[delivery.typeId] ?? 0 })),
            })),
            flow: { ...evaluation.flow, nodes: evaluation.flow.nodes.map((node) => ({ ...node, stock: stockByTypeId[node.typeId] ?? 0 })) },
        };
    }, [evaluation, stockByTypeId]);

    const materialsByTypeId = useMemo(() => {
        const map: Record<number, Material> = {};
        for (const material of evaluationWithStock?.materials ?? []) {
            map[material.typeId] = material;
        }
        return map;
    }, [evaluationWithStock]);

    const updatePlanets = (updater: (planets: PlanPlanet[]) => PlanPlanet[]) => {
        setPlan((current) => (current ? { ...current, planets: updater(current.planets) } : current));
        markChanged();
    };

    const updatePlanet = (entryId: string, changes: Partial<PlanPlanet>) => {
        updatePlanets((planets) => planets.map((planet) => (planet.id === entryId ? { ...planet, ...changes } : planet)));
    };

    const runAction = async (action: () => Promise<void>) => {
        setBusy(true);
        setError(null);
        try {
            await action();
        } catch (actionError) {
            setError(actionError instanceof Error ? actionError.message : 'Aktion fehlgeschlagen.');
        } finally {
            setBusy(false);
        }
    };

    const createPlan = (fromCurrent: boolean) => {
        const name = window.prompt('Name des Plans', fromCurrent ? 'Aktueller Stand' : 'Neuer Plan');
        if (name === null) {
            return;
        }
        runAction(async () => {
            if (!(await flushPendingSave())) {
                return;
            }
            const created = await requestJson<Plan>(plansUrl, 'POST', { name, fromCurrent });
            setPlans((current) => [...current, created].sort((first, second) => first.name.localeCompare(second.name)));
            setPlan(created);
            setIsDirty(false);
            setSaveState('saved');
            writeStoredValue(SELECTED_PLAN_STORAGE_KEY, String(created.id));
        });
    };

    const deletePlan = () => {
        if (!plan || !window.confirm(`Plan "${plan.name}" löschen?`)) {
            return;
        }
        runAction(async () => {
            if (autosaveTimer.current !== null) {
                window.clearTimeout(autosaveTimer.current);
                autosaveTimer.current = null;
            }
            await requestJson(`${plansUrl}/${plan.id}`, 'DELETE');
            const remaining = plans.filter((entry) => entry.id !== plan.id);
            setPlans(remaining);
            setPlan(null);
            setIsDirty(false);
            setSaveState('saved');
            if (remaining[0]) {
                await loadPlan(remaining[0].id);
            }
        });
    };

    const selectPlan = (planId: number) => {
        runAction(async () => {
            if (await flushPendingSave()) {
                await loadPlan(planId);
            }
        });
    };

    const addPlanet = (systemName: string, systemPlanet: SystemPlanet) => {
        updatePlanets((planets) => [
            ...planets,
            {
                id: createEntryId(),
                planetId: systemPlanet.planetId,
                planetName: systemPlanet.name,
                planetType: systemPlanet.type,
                solarSystemName: systemName,
                characterName: targetCharacter.trim(),
                lines: [],
            },
        ]);
    };

    if (error && !catalog) {
        return <div className="p-4 rounded-md bg-rose-500/10 border border-rose-500/30 text-rose-400"><strong>Fehler:</strong> {error}</div>;
    }

    if (!catalog) {
        return (
            <div className="flex flex-col items-center justify-center p-16 text-eve-muted gap-4">
                <div className="w-10 h-10 border-4 border-eve-primary/10 border-t-eve-primary rounded-full animate-spin"></div>
                <p>Lade Planung...</p>
            </div>
        );
    }

    const accountGroups = plan ? groupByAccount(plan.planets, charactersList) : [];
    const planetCount = plan?.planets.length ?? 0;

    const changeTargetCharacter = (name: string) => {
        setTargetCharacter(name);
        writeStoredValue(TARGET_CHARACTER_STORAGE_KEY, name);
    };

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-center gap-3 bg-eve-card border border-eve-border rounded-lg p-4 text-sm">
                <select
                    className="bg-black/40 border border-eve-border rounded px-2 py-1 text-slate-200 min-w-[200px]"
                    value={plan?.id ?? ''}
                    onChange={(event) => selectPlan(parseInt(event.target.value, 10))}
                    disabled={plans.length === 0}
                >
                    {plans.length === 0 && <option value="">Noch kein Plan</option>}
                    {plans.map((entry) => (
                        <option key={entry.id} value={entry.id}>{entry.name} ({entry.planetCount} Planeten)</option>
                    ))}
                </select>
                {plan && (
                    <input
                        type="text"
                        className="bg-black/40 border border-eve-border rounded px-2 py-1 text-slate-200"
                        value={plan.name}
                        maxLength={100}
                        onChange={(event) => {
                            setPlan({ ...plan, name: event.target.value });
                            markChanged();
                        }}
                        aria-label="Name des Plans"
                    />
                )}
                <button type="button" className="px-3 py-1 rounded border border-eve-primary/40 text-eve-primary hover:bg-eve-primary/10 disabled:opacity-50" disabled={busy} onClick={() => createPlan(false)}>
                    Neuer Plan
                </button>
                <button type="button" className="px-3 py-1 rounded border border-eve-primary/40 text-eve-primary hover:bg-eve-primary/10 disabled:opacity-50" disabled={busy} onClick={() => createPlan(true)} title="Übernimmt die Fabriken aller deiner Planeten als Startpunkt">
                    Aus aktuellem Stand
                </button>
                {plan && (
                    <>
                        <SaveStatus state={saveState} onRetry={() => savePlanNow(plan)} />
                        <button type="button" className="px-3 py-1 rounded border border-rose-500/40 text-rose-300 hover:bg-rose-500/10 disabled:opacity-50" disabled={busy} onClick={deletePlan}>
                            Löschen
                        </button>
                    </>
                )}
                {error && <span className="text-rose-300 text-xs">{error}</span>}
            </div>

            {!plan ? (
                <div className="bg-eve-card border border-eve-border rounded-lg p-6 text-center text-eve-muted">
                    Lege einen neuen Plan an oder übernimm deinen aktuellen Stand als Startpunkt.
                </div>
            ) : (
                <>
                    <PlanetPicker plansUrl={plansUrl} targetCharacter={targetCharacter} onTargetCharacterChange={changeTargetCharacter} onAdd={addPlanet} />

                    <datalist id="pi-planner-characters">
                        {catalog.characterNames.map((name) => <option key={name} value={name} />)}
                    </datalist>

                    {planetCount === 0 ? (
                        <div className="bg-eve-card border border-eve-border rounded-lg p-6 text-center text-eve-muted">Noch keine Planeten im Plan. Wähle oben ein System und füge Planeten hinzu.</div>
                    ) : (
                        <div className="flex flex-col gap-4">
                            <div className="flex justify-end">
                                <CollapseAllButtons
                                    onCollapseAll={() => collapsedSections.setAll(accountGroups.map((account) => 'account:' + account.key), true)}
                                    onExpandAll={() => {
                                        const keys: string[] = [];
                                        for (const account of accountGroups) {
                                            keys.push('account:' + account.key);
                                            for (const character of account.characters) {
                                                keys.push('character:' + character.name);
                                            }
                                        }
                                        collapsedSections.setAll(keys, false);
                                    }}
                                />
                            </div>
                            {accountGroups.map((account) => {
                                const isCollapsed = collapsedSections.isCollapsed('account:' + account.key);
                                let accountPlanets = 0;
                                for (const character of account.characters) {
                                    accountPlanets += character.planets.length;
                                }
                                return (
                                    <div key={account.key} className="bg-eve-card border border-eve-border rounded-lg overflow-hidden">
                                        <button
                                            type="button"
                                            className={`w-full flex justify-between items-center gap-3 px-4 py-3 bg-black/30 text-left ${isCollapsed ? '' : 'border-b border-white/5'}`}
                                            onClick={() => collapsedSections.toggle('account:' + account.key)}
                                            aria-expanded={!isCollapsed}
                                        >
                                            <span className="flex items-center gap-2.5 flex-wrap">
                                                <span className="text-xs text-eve-primary font-bold uppercase tracking-wider font-mono">{account.isPlanned ? 'Geplant:' : 'Account:'}</span>
                                                <span className="text-lg font-bold text-white">{account.accountName}</span>
                                                {account.accountGroup && account.accountGroup !== 'Ungruppiert' && (
                                                    <span className="px-2 py-0.5 text-xs font-semibold rounded bg-white/5 border border-white/10 text-eve-muted">{account.accountGroup}</span>
                                                )}
                                                <span className="px-2 py-0.5 text-xs font-semibold rounded bg-eve-primary/10 text-eve-primary border border-eve-primary/20">
                                                    {account.characters.length} Charakter(e) · {accountPlanets} Planeten
                                                </span>
                                            </span>
                                            <span className="text-eve-muted">{isCollapsed ? '▶' : '▼'}</span>
                                        </button>
                                        {!isCollapsed && account.characters.map((character) => {
                                            const isCharacterCollapsed = collapsedSections.isCollapsed('character:' + character.name);
                                            return (
                                            <div key={character.name} className="border-b border-white/5 last:border-b-0">
                                                <button
                                                    type="button"
                                                    className="w-full px-4 py-2.5 flex items-baseline gap-2 text-left hover:bg-white/[0.02]"
                                                    onClick={() => collapsedSections.toggle('character:' + character.name)}
                                                    aria-expanded={!isCharacterCollapsed}
                                                >
                                                    <span className="text-eve-muted text-xs w-3">{isCharacterCollapsed ? '▶' : '▼'}</span>
                                                    <span className="font-bold text-slate-100">{character.name}</span>
                                                    <span className="text-xs text-eve-muted">{character.planets.length} Planeten</span>
                                                </button>
                                                {!isCharacterCollapsed && character.planets.map((planet) => (
                                                    <PlanetRow
                                                        key={planet.id}
                                                        planet={planet}
                                                        catalog={catalog}
                                                        schematicsByOutput={schematicsByOutput}
                                                        commoditiesByTypeId={commoditiesByTypeId}
                                                        check={evaluation?.planets[planet.id]}
                                                        getTypeIconUrl={getTypeIconUrl}
                                                        onChange={(changes) => updatePlanet(planet.id, changes)}
                                                        onRemove={() => {
                                                            if (window.confirm(`${planet.planetName} mit allen Produkten aus dem Plan entfernen?`)) {
                                                                updatePlanets((planets) => planets.filter((entry) => entry.id !== planet.id));
                                                            }
                                                        }}
                                                        onDuplicate={() => {
                                                            const characterName = askCharacterName(`${planet.planetName} für welchen Charakter duplizieren?`, '');
                                                            if (characterName !== null) {
                                                                updatePlanets((planets) => [...planets, { ...planet, id: createEntryId(), characterName }]);
                                                            }
                                                        }}
                                                        onChangeCharacter={() => {
                                                            const characterName = askCharacterName(`Neuer Charakter für ${planet.planetName}:`, planet.characterName);
                                                            if (characterName !== null) {
                                                                updatePlanet(planet.id, { characterName });
                                                            }
                                                        }}
                                                    />
                                                ))}
                                            </div>
                                            );
                                        })}
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    {evaluationWithStock && planetCount > 0 && (
                        <div className="flex flex-col gap-4">
                            <div className="flex flex-wrap items-center gap-4">
                                <h3 className="text-lg font-bold text-white m-0">Auswertung des Plans</h3>
                                <div className="flex rounded border border-eve-border overflow-hidden text-sm">
                                    {([['flow', 'Fluss'], ['materials', 'Materialbilanz'], ['deliveries', 'Lieferungen']] as [ResultView, string][]).map(([option, label]) => (
                                        <button
                                            key={option}
                                            type="button"
                                            className={`px-3 py-1 ${resultView === option ? 'bg-eve-primary/20 text-eve-primary' : 'text-eve-muted hover:text-slate-200'}`}
                                            onClick={() => setResultView(option)}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>
                                {resultView === 'deliveries' && (
                                    <label className="flex items-center gap-2 text-sm text-slate-300">
                                        Lieferung alle
                                        <input
                                            type="text"
                                            inputMode="numeric"
                                            className="w-14 bg-black/40 border border-eve-border rounded px-2 py-1 text-right font-mono text-slate-200"
                                            value={intervalDays}
                                            onChange={(event) => setIntervalDays(Math.min(90, Math.max(1, parseInt(event.target.value.replace(/\D/g, ''), 10) || 1)))}
                                        />
                                        Tage
                                    </label>
                                )}
                            </div>
                            {resultView === 'flow' && <PIFlowDiagram nodes={evaluationWithStock.flow.nodes} edges={evaluationWithStock.flow.edges} getTypeIconUrl={getTypeIconUrl} />}
                            {resultView === 'materials' && <MaterialBalance materials={evaluationWithStock.materials} flowNodes={evaluationWithStock.flow.nodes} getTypeIconUrl={getTypeIconUrl} collapseStorageKey="pi_planner_materials_collapsed" />}
                            {resultView === 'deliveries' && (
                                <DestinationList
                                    collapseStorageKey="pi_planner_destinations_collapsed"
                                    destinations={evaluationWithStock.destinations}
                                    materialsByTypeId={materialsByTypeId}
                                    intervalHours={intervalDays * 24}
                                    getTypeIconUrl={getTypeIconUrl}
                                    unassignedLabel="Lieferung"
                                />
                            )}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

function SaveStatus({ state, onRetry }: { state: SaveState; onRetry: () => void }) {
    if (state === 'error') {
        return (
            <span className="flex items-center gap-2 text-xs text-rose-300">
                Speichern fehlgeschlagen
                <button type="button" className="px-2 py-0.5 rounded border border-rose-500/40 hover:bg-rose-500/10" onClick={onRetry}>Erneut versuchen</button>
            </span>
        );
    }
    const labels: Record<Exclude<SaveState, 'error'>, string> = {
        saved: 'Alle Änderungen gespeichert',
        pending: 'Änderungen werden gespeichert...',
        saving: 'Speichert...',
    };
    return <span className={`text-xs ${state === 'saved' ? 'text-emerald-300' : 'text-eve-muted'}`}>{labels[state]}</span>;
}

interface PlanetPickerProps {
    plansUrl: string;
    targetCharacter: string;
    onTargetCharacterChange: (name: string) => void;
    onAdd: (systemName: string, planet: SystemPlanet) => void;
}

function PlanetPicker({ plansUrl, targetCharacter, onTargetCharacterChange, onAdd }: PlanetPickerProps) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<SystemResult[]>([]);
    const [system, setSystem] = useState<SystemResult | null>(null);
    const [planets, setPlanets] = useState<SystemPlanet[]>([]);

    useEffect(() => {
        if (query.trim().length < 2 || (system && system.name === query)) {
            setResults([]);
            return;
        }
        const timer = window.setTimeout(() => {
            requestJson<SystemResult[]>(`${plansUrl}/systems?q=${encodeURIComponent(query.trim())}`).then(setResults).catch(() => setResults([]));
        }, 250);
        return () => window.clearTimeout(timer);
    }, [query, plansUrl, system]);

    const selectSystem = (selected: SystemResult) => {
        setSystem(selected);
        setQuery(selected.name);
        setResults([]);
        requestJson<SystemPlanet[]>(`${plansUrl}/systems/${selected.id}/planets`).then(setPlanets).catch(() => setPlanets([]));
    };

    return (
        <div className="bg-eve-card border border-eve-border rounded-lg p-4">
            <div className="flex flex-wrap items-start gap-4">
                <div className="relative">
                    <label className="block text-xs text-eve-muted mb-1">System</label>
                    <input
                        type="text"
                        className="bg-black/40 border border-eve-border rounded px-2 py-1 text-slate-200 w-56"
                        placeholder="z. B. J162819"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                    />
                    {results.length > 0 && (
                        <div className="absolute z-20 mt-1 w-72 rounded border border-eve-border bg-[#0a0f1d] shadow-eve">
                            {results.map((result) => (
                                <button key={result.id} type="button" className="block w-full text-left px-3 py-1.5 text-sm hover:bg-white/5" onClick={() => selectSystem(result)}>
                                    <span className="text-slate-200">{result.name}</span> <span className="text-xs text-eve-muted">{result.region} ({result.security})</span>
                                </button>
                            ))}
                        </div>
                    )}
                </div>
                <div>
                    <label className="block text-xs text-eve-muted mb-1">Hinzufügen für Charakter</label>
                    <input
                        type="text"
                        list="pi-planner-characters"
                        className="bg-black/40 border border-eve-border rounded px-2 py-1 text-slate-200 w-56"
                        placeholder="Charakter oder neuer Alt"
                        value={targetCharacter}
                        maxLength={100}
                        onChange={(event) => onTargetCharacterChange(event.target.value)}
                    />
                </div>
                <div className="flex-grow">
                    <div className="text-xs text-eve-muted mb-1">{system ? `Planeten in ${system.name} (Klick fügt den Planeten für den gewählten Charakter hinzu)` : 'Wähle ein System, um seine Planeten zu sehen.'}</div>
                    <div className="flex flex-wrap gap-2">
                        {planets.map((planet) => (
                            <button
                                key={planet.planetId}
                                type="button"
                                disabled={planet.type === 'shattered'}
                                className="px-2 py-1 rounded border border-white/10 bg-black/30 text-sm text-slate-200 hover:border-eve-primary/50 disabled:opacity-40"
                                onClick={() => system && onAdd(system.name, planet)}
                            >
                                + {planet.name} <span className="text-xs text-eve-muted">{planetTypeLabel(planet.type)}</span>
                            </button>
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}

interface PlanetRowProps {
    planet: PlanPlanet;
    catalog: Catalog;
    schematicsByOutput: Record<number, Schematic>;
    commoditiesByTypeId: Record<number, Commodity>;
    check: PlanetCheck | undefined;
    getTypeIconUrl: (typeId: number) => string;
    onChange: (changes: Partial<PlanPlanet>) => void;
    onRemove: () => void;
    onDuplicate: () => void;
    onChangeCharacter: () => void;
}

// One planet per row: planet, production lines, material flow, actions
function PlanetRow({ planet, catalog, schematicsByOutput, commoditiesByTypeId, check, getTypeIconUrl, onChange, onRemove, onDuplicate, onChangeCharacter }: PlanetRowProps) {
    const netRates = computeNetRates(planet, schematicsByOutput, commoditiesByTypeId);
    const exports: [number, number][] = [];
    const imports: [number, number][] = [];
    for (const [typeId, rate] of Object.entries(netRates)) {
        if (rate > 0.001) {
            exports.push([Number(typeId), rate]);
        } else if (rate < -0.001) {
            imports.push([Number(typeId), -rate]);
        }
    }

    // Products this planet type can build, grouped by tier for the select
    const buildableByTier: Record<number, Schematic[]> = {};
    for (const schematic of catalog.schematics) {
        if (schematic.planetTypes.includes(planet.planetType)) {
            (buildableByTier[schematic.tier] ??= []).push(schematic);
        }
    }
    for (const schematics of Object.values(buildableByTier)) {
        schematics.sort((first, second) => first.name.localeCompare(second.name));
    }

    const updateLine = (index: number, changes: Partial<PlanLine>) => {
        onChange({ lines: planet.lines.map((line, lineIndex) => (lineIndex === index ? { ...line, ...changes } : line)) });
    };

    const addLine = (typeId: number) => {
        if (!typeId || planet.lines.some((line) => line.typeId === typeId)) {
            return;
        }
        onChange({ lines: [...planet.lines, { typeId, factories: 1 }] });
    };

    return (
        <div className="grid grid-cols-1 lg:grid-cols-[7.5rem_minmax(0,1fr)_minmax(0,21rem)_8rem] gap-x-4 gap-y-2 px-4 py-3 border-t border-white/5 hover:bg-white/[0.02]">
            <div className="min-w-0 font-bold text-white">
                {planet.planetName} <span className="block text-xs font-normal text-eve-muted">{planetTypeLabel(planet.planetType)}</span>
            </div>

            <div className="flex flex-col gap-1 min-w-0">
                {planet.lines.map((line, index) => {
                    const schematic = schematicsByOutput[line.typeId];
                    const perDay = schematic ? (schematic.outputQuantity * line.factories * SECONDS_PER_HOUR * 24) / schematic.cycleTime : 0;
                    return (
                        <div key={line.typeId} className="grid grid-cols-[1.25rem_1.25rem_minmax(0,1fr)_3.5rem_5.5rem_auto] items-center gap-2 text-sm">
                            <img src={getTypeIconUrl(line.typeId)} alt="" className="w-5 h-5 rounded" loading="lazy" />
                            <span className="text-[10px] text-eve-muted">P{schematic?.tier ?? '?'}</span>
                            <span className="truncate text-slate-200" title={schematic?.name}>{schematic?.name ?? line.typeId}</span>
                            <input
                                type="number"
                                min={1}
                                max={200}
                                className="w-full bg-black/40 border border-eve-border rounded px-1 py-0.5 text-right font-mono text-slate-200"
                                value={line.factories}
                                onChange={(event) => updateLine(index, { factories: Math.max(1, Math.min(200, parseInt(event.target.value, 10) || 1)) })}
                                title="Anzahl Fabriken"
                            />
                            <span className="text-right text-xs font-mono text-emerald-300" title="Ausstoß pro Tag">{formatThousands(Math.round(perDay))}/Tag</span>
                            <button
                                type="button"
                                className="px-1.5 py-0.5 rounded border border-white/10 text-[11px] text-eve-muted hover:text-rose-300 hover:border-rose-500/40"
                                onClick={() => onChange({ lines: planet.lines.filter((_, lineIndex) => lineIndex !== index) })}
                                title={`${schematic?.name ?? 'Produkt'} von diesem Planeten entfernen`}
                            >
                                Entfernen
                            </button>
                        </div>
                    );
                })}
                <select className="self-start bg-black/40 border border-eve-border rounded px-2 py-0.5 text-xs text-slate-300" value="" onChange={(event) => addLine(parseInt(event.target.value, 10))}>
                    <option value="">+ Produkt</option>
                    {Object.keys(buildableByTier).map(Number).sort().map((tier) => (
                        <optgroup key={tier} label={`P${tier}`}>
                            {buildableByTier[tier].map((schematic) => (
                                <option key={schematic.outputTypeId} value={schematic.outputTypeId} disabled={planet.lines.some((line) => line.typeId === schematic.outputTypeId)}>
                                    {schematic.name}
                                </option>
                            ))}
                        </optgroup>
                    ))}
                </select>
            </div>

            <div className="flex flex-col gap-1 text-xs min-w-0">
                {check && check.rawMaterials.length > 0 && (
                    <RateChips label="Abbau" entries={check.rawMaterials.map((raw) => [raw.typeId, raw.perHour] as [number, number])} commoditiesByTypeId={commoditiesByTypeId} tone="slate" unavailable={check.rawMaterials.filter((raw) => !raw.available).map((raw) => raw.typeId)} />
                )}
                {imports.length > 0 && <RateChips label="Braucht" entries={imports} commoditiesByTypeId={commoditiesByTypeId} tone="amber" />}
                {exports.length > 0 && <RateChips label="Liefert" entries={exports} commoditiesByTypeId={commoditiesByTypeId} tone="emerald" />}
                {check?.warnings.map((warning) => <div key={warning} className="text-rose-300">{warning}</div>)}
            </div>

            <div className="flex flex-wrap lg:flex-col gap-2 lg:items-end text-xs">
                <button type="button" className="text-eve-muted hover:text-slate-200" onClick={onChangeCharacter} title="Planet einem anderen Charakter zuordnen">Charakter ändern</button>
                <button type="button" className="text-eve-muted hover:text-slate-200" onClick={onDuplicate} title="Gleichen Planeten für einen weiteren Charakter anlegen">Duplizieren</button>
                <button type="button" className="text-rose-300 hover:text-rose-200" onClick={onRemove} title="Entfernt den Planeten mit allen Produkten aus dem Plan">Planet entfernen</button>
            </div>
        </div>
    );
}

interface RateChipsProps {
    label: string;
    entries: [number, number][];
    commoditiesByTypeId: Record<number, Commodity>;
    tone: 'slate' | 'amber' | 'emerald';
    unavailable?: number[];
}

const TONE_CLASSES: Record<RateChipsProps['tone'], string> = {
    slate: 'bg-slate-500/10 border-slate-500/30 text-slate-300',
    amber: 'bg-amber-500/10 border-amber-500/30 text-amber-300',
    emerald: 'bg-emerald-500/10 border-emerald-500/30 text-emerald-300',
};

function RateChips({ label, entries, commoditiesByTypeId, tone, unavailable = [] }: RateChipsProps) {
    return (
        <div className="flex flex-wrap items-center gap-1">
            <span className="text-eve-muted w-14 shrink-0">{label}</span>
            {entries.map(([typeId, perHour]) => (
                <span
                    key={typeId}
                    className={`px-1.5 py-0.5 rounded border ${unavailable.includes(typeId) ? 'bg-rose-500/10 border-rose-500/40 text-rose-300' : TONE_CLASSES[tone]}`}
                >
                    {commoditiesByTypeId[typeId]?.name ?? typeId} {formatThousands(Math.round(perHour * 24))}/Tag
                </span>
            ))}
        </div>
    );
}
