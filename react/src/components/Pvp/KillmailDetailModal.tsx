import React, { useEffect, useMemo, useState } from 'react';
import { formatIsk, formatIskShort } from '../../utils/iskFormat';
import { ImagePaths, KillmailRow, Participant, participantLabel, securityColor } from './pvpShared';

interface KillmailItem {
    typeId: number;
    name: string;
    slot: string;
    destroyed: number;
    dropped: number;
    unitPrice: number;
    totalValue: number;
}

interface Attacker extends Participant {
    shipTypeId: number | null;
    shipName: string | null;
    weaponName: string | null;
    damageDone: number;
    finalBlow: boolean;
    isOwn: boolean;
}

interface KillmailDetail extends KillmailRow {
    items: KillmailItem[];
    attackers: Attacker[];
    damageTaken: number;
}

interface KillmailDetailModalProps {
    killmailUrl: string;
    imagePaths: ImagePaths;
    onClose: () => void;
}

const SLOT_LABELS: Array<[string, string]> = [
    ['high', 'High-Slots'],
    ['mid', 'Mid-Slots'],
    ['low', 'Low-Slots'],
    ['rig', 'Rigs'],
    ['subsystem', 'Subsysteme'],
    ['drone', 'Drohnenhangar'],
    ['fighter', 'Fighter'],
    ['implant', 'Implantate'],
    ['cargo', 'Frachtraum'],
    ['other', 'Sonstiges'],
];

export default function KillmailDetailModal({ killmailUrl, imagePaths, onClose }: KillmailDetailModalProps) {
    const [detail, setDetail] = useState<KillmailDetail | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        fetch(killmailUrl)
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                return response.json();
            })
            .then(setDetail)
            .catch(fetchError => setError(`Killmail konnte nicht geladen werden (${fetchError.message}).`));
    }, [killmailUrl]);

    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [onClose]);

    const itemGroups = useMemo(() => {
        if (!detail) {
            return [];
        }
        const groups: Array<{ label: string; items: KillmailItem[] }> = [];
        for (const [slot, label] of SLOT_LABELS) {
            const items = detail.items.filter(item => item.slot === slot);
            if (items.length > 0) {
                groups.push({ label, items });
            }
        }
        return groups;
    }, [detail]);

    const valueSplit = useMemo(() => {
        if (!detail) {
            return { destroyed: 0, dropped: 0 };
        }
        let destroyed = 0;
        let dropped = 0;
        for (const item of detail.items) {
            destroyed += item.destroyed * item.unitPrice;
            dropped += item.dropped * item.unitPrice;
        }
        return { destroyed, dropped };
    }, [detail]);

    return (
        <div className="fixed inset-0 z-50 flex items-start justify-center bg-black/75 backdrop-blur-sm p-4 overflow-y-auto" onClick={onClose}>
            <div className="bg-[#0f1523] border border-eve-border rounded-xl shadow-[0_10px_30px_rgba(0,0,0,0.8)] w-full max-w-5xl my-8" onClick={event => event.stopPropagation()}>
                <div className="flex justify-between items-center p-4 border-b border-eve-border">
                    <h2 className="text-lg font-semibold text-white">Killmail-Details</h2>
                    <button type="button" onClick={onClose} className="text-eve-muted hover:text-white text-sm">Schließen</button>
                </div>

                {error && <div className="p-4 text-red-300 text-sm">{error}</div>}
                {!error && !detail && <div className="p-6 text-center text-eve-muted text-sm">Lade Killmail...</div>}

                {detail && (
                    <div className="p-4 space-y-6">
                        <div className="flex flex-wrap gap-6">
                            <img src={imagePaths.renders.replace('12345', String(detail.ship.typeId))} alt={detail.ship.name} className="w-32 h-32 rounded border border-eve-border" />
                            <div className="flex-1 min-w-[240px] space-y-1 text-sm">
                                <div className="text-xl font-bold text-white">{detail.ship.name}</div>
                                <div><span className="text-eve-muted">Opfer:</span> <span className="text-white">{participantLabel(detail.victim)}</span></div>
                                <div className="text-eve-muted">{detail.victim.corporationName ?? ''}{detail.victim.allianceName ? ` / ${detail.victim.allianceName}` : ''}</div>
                                <div>
                                    <span className="text-eve-muted">System:</span>{' '}
                                    <span className="font-mono" style={{ color: securityColor(detail.solarSystem.security) }}>{detail.solarSystem.security?.toFixed(1) ?? ''}</span>{' '}
                                    <span className="text-white">{detail.solarSystem.name}</span>
                                    <span className="text-eve-muted"> ({detail.solarSystem.region ?? '-'})</span>
                                </div>
                                <div><span className="text-eve-muted">Zeit:</span> <span className="text-white">{new Date(detail.time).toLocaleString('de-DE')}</span></div>
                                <div><span className="text-eve-muted">Schaden erhalten:</span> <span className="text-white">{detail.damageTaken.toLocaleString('de-DE')}</span></div>
                                <a href={detail.zkillboardUrl} target="_blank" rel="noopener noreferrer" className="inline-block text-eve-primary hover:underline">Auf zKillboard öffnen</a>
                            </div>
                            <div className="min-w-[200px] text-sm space-y-1">
                                <div className="text-xs uppercase text-eve-muted">Gesamtwert</div>
                                <div className="text-2xl font-bold" style={{ color: detail.type === 'kill' ? '#00ffaa' : '#ff6b8b' }} title={detail.value === null ? '' : formatIsk(detail.value)}>
                                    {detail.value === null ? 'Nicht bewertet' : formatIskShort(detail.value)}
                                </div>
                                <div className="text-xs text-eve-muted">Zerstört: <span className="text-[#ff6b8b]">{formatIskShort(valueSplit.destroyed)}</span></div>
                                <div className="text-xs text-eve-muted">Gedroppt: <span className="text-[#00ffaa]">{formatIskShort(valueSplit.dropped)}</span></div>
                                <div className="text-xs text-eve-muted">Hülle: {formatIskShort(Math.max((detail.value ?? 0) - valueSplit.destroyed - valueSplit.dropped, 0))}</div>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                            <section>
                                <h3 className="text-sm font-semibold text-eve-muted mb-2">Fitting und Ladung</h3>
                                {itemGroups.length === 0 && <p className="text-xs text-eve-muted">Keine Items an Bord.</p>}
                                {itemGroups.map(group => (
                                    <div key={group.label} className="mb-3">
                                        <div className="text-xs uppercase text-eve-muted border-b border-eve-border/60 pb-1 mb-1">{group.label}</div>
                                        {group.items.map((item, index) => (
                                            <div key={`${item.typeId}-${index}`} className="flex items-center gap-2 py-0.5 text-xs">
                                                <img src={imagePaths.types.replace('12345', String(item.typeId))} alt="" className="w-6 h-6 rounded" loading="lazy" />
                                                <span className="flex-1 text-white truncate" title={item.name}>{item.name}</span>
                                                {item.destroyed > 0 && <span className="text-[#ff6b8b] font-mono">{item.destroyed}x</span>}
                                                {item.dropped > 0 && <span className="text-[#00ffaa] font-mono">{item.dropped}x</span>}
                                                <span className="w-20 text-right font-mono text-eve-muted" title={formatIsk(item.totalValue)}>{formatIskShort(item.totalValue)}</span>
                                            </div>
                                        ))}
                                    </div>
                                ))}
                                <p className="text-[11px] text-eve-muted mt-2">Rot: zerstört, grün: gedroppt.</p>
                            </section>

                            <section>
                                <h3 className="text-sm font-semibold text-eve-muted mb-2">Angreifer ({detail.attackers.length})</h3>
                                <div className="space-y-1">
                                    {detail.attackers.map((attacker, index) => (
                                        <div
                                            key={index}
                                            className={`flex items-center gap-2 p-1.5 rounded text-xs ${attacker.isOwn ? 'bg-eve-primary/10 border border-eve-primary/30' : ''}`}
                                        >
                                            {attacker.shipTypeId
                                                ? <img src={imagePaths.types.replace('12345', String(attacker.shipTypeId))} alt="" className="w-7 h-7 rounded" loading="lazy" />
                                                : <span className="w-7 h-7"></span>}
                                            <div className="flex-1 min-w-0">
                                                <div className="text-white truncate">
                                                    {participantLabel(attacker)}
                                                    {attacker.finalBlow && <span className="ml-2 px-1.5 rounded text-[10px] bg-[#ffb02033] text-[#ffb020]">Final Blow</span>}
                                                </div>
                                                <div className="text-eve-muted truncate">
                                                    {attacker.shipName ?? '-'}{attacker.weaponName && attacker.weaponName !== attacker.shipName ? ` / ${attacker.weaponName}` : ''}
                                                    {attacker.corporationName ? ` - ${attacker.corporationName}` : ''}
                                                </div>
                                            </div>
                                            <div className="text-right font-mono text-eve-muted whitespace-nowrap">
                                                {attacker.damageDone.toLocaleString('de-DE')}
                                                <div className="text-[10px]">
                                                    {detail.damageTaken > 0 ? `${((attacker.damageDone / detail.damageTaken) * 100).toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} %` : ''}
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </section>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
