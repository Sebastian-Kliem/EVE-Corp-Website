/**
 * Types and helpers shared by the PvP overview and the killmail detail view.
 */
export interface Participant {
    characterId: number | null;
    characterName: string | null;
    corporationId: number | null;
    corporationName: string | null;
    allianceId: number | null;
    allianceName: string | null;
    factionName: string | null;
    shipName?: string | null;
}

export interface KillmailRow {
    killmailId: string;
    time: string;
    type: 'kill' | 'loss';
    value: number | null;
    solarSystem: { id: number; name: string; security: number | null; region: string | null };
    ship: { typeId: number; name: string };
    victim: Participant;
    finalBlow: Participant | null;
    attackerCount: number;
    ownCharacters: string[];
    zkillboardUrl: string;
}

export interface ImagePaths {
    types: string;
    renders: string;
}

export function securityColor(security: number | null): string {
    if (security === null) {
        return 'var(--theme-text-muted)';
    }
    if (security >= 0.45) {
        return '#3ab0ff';
    }
    if (security > 0) {
        return '#ffb020';
    }
    return '#ff4444';
}

export function participantLabel(participant: Participant | null): string {
    if (!participant) {
        return '-';
    }
    return participant.characterName ?? participant.corporationName ?? participant.factionName ?? 'Unbekannt';
}
