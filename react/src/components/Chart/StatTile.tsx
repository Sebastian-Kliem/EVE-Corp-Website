import React from 'react';

interface StatTileProps {
    label: string;
    value: string;
    hint: string;
    color: string;
    title?: string;
}

export default function StatTile({ label, value, hint, color, title }: StatTileProps) {
    return (
        <div className="bg-[#0d132099] border border-eve-border rounded-lg p-4" style={{ borderLeft: `4px solid ${color}` }}>
            <div className="text-xs text-eve-muted mb-1 uppercase tracking-wider">{label}</div>
            <div className="text-xl font-bold text-white" title={title}>{value}</div>
            <div className="text-xs text-eve-muted mt-1">{hint}</div>
        </div>
    );
}
