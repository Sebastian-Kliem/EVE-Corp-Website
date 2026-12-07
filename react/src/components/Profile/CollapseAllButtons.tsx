import React from 'react';

interface CollapseAllButtonsProps {
    onCollapseAll: () => void;
    onExpandAll: () => void;
}

export default function CollapseAllButtons({ onCollapseAll, onExpandAll }: CollapseAllButtonsProps) {
    return (
        <div className="flex rounded border border-eve-border overflow-hidden text-sm">
            <button type="button" className="px-3 py-1 text-eve-muted hover:text-slate-200 hover:bg-white/5" onClick={onCollapseAll}>Alle einklappen</button>
            <button type="button" className="px-3 py-1 text-eve-muted hover:text-slate-200 hover:bg-white/5 border-l border-eve-border" onClick={onExpandAll}>Alle ausklappen</button>
        </div>
    );
}
