import { type ReactNode } from 'react';

export interface InfoFieldRowProps {
    label: string;
    value: ReactNode;
    className?: string;
}

export function InfoFieldRow({ label, value, className }: InfoFieldRowProps) {
    return (
        <div className={`min-w-0 ${className ?? ''}`}>
            <p className="text-muted-foreground text-xs">{label}</p>
            <p className="text-sm font-medium [overflow-wrap:anywhere] break-words">{value}</p>
        </div>
    );
}
