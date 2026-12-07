import { useCallback, useState } from 'react';

export interface CollapsedSections {
    isCollapsed: (key: string) => boolean;
    toggle: (key: string) => void;
    setAll: (keys: string[], collapsed: boolean) => void;
}

function readCollapsed(storageKey: string): Record<string, boolean> {
    try {
        const stored = window.localStorage.getItem(storageKey);
        const parsed = stored ? JSON.parse(stored) : {};
        return parsed !== null && typeof parsed === 'object' ? parsed : {};
    } catch {
        return {};
    }
}

function writeCollapsed(storageKey: string, collapsed: Record<string, boolean>): void {
    try {
        window.localStorage.setItem(storageKey, JSON.stringify(collapsed));
    } catch {
        // Storage unavailable, sections just open expanded next time
    }
}

/**
 * Collapse state of a list of sections, remembered per browser.
 */
export function useCollapsedSections(storageKey: string): CollapsedSections {
    const [collapsed, setCollapsed] = useState<Record<string, boolean>>(() => readCollapsed(storageKey));

    const update = useCallback((changes: Record<string, boolean>) => {
        setCollapsed((current) => {
            const next = { ...current, ...changes };
            for (const key of Object.keys(next)) {
                if (!next[key]) {
                    delete next[key];
                }
            }
            writeCollapsed(storageKey, next);
            return next;
        });
    }, [storageKey]);

    const isCollapsed = useCallback((key: string) => collapsed[key] === true, [collapsed]);
    const toggle = useCallback((key: string) => update({ [key]: !collapsed[key] }), [collapsed, update]);
    const setAll = useCallback((keys: string[], value: boolean) => {
        const changes: Record<string, boolean> = {};
        for (const key of keys) {
            changes[key] = value;
        }
        update(changes);
    }, [update]);

    return { isCollapsed, toggle, setAll };
}
