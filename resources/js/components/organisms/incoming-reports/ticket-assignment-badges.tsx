import { UserRoundCog } from 'lucide-react';

import { Badge } from '@/components/ui/badge';

import { assignmentModeLabel } from '@/lib/incoming-reports-utils';

type AssignmentMode = Parameters<typeof assignmentModeLabel>[0];

interface TicketAssignmentBadgesProps {
    assignedToName?: string | null;
    /** Mode yang berlaku (mode aktif) — dipakai untuk keputusan klaim. */
    assignmentMode?: AssignmentMode;
    /** Mode yang tercatat saat laporan dibuat (bila berbeda = laporan lama). */
    recordedAssignmentMode?: AssignmentMode;
    activeAssignmentMode?: AssignmentMode;
    isOrphaned?: boolean;
    showUnassigned?: boolean;
    alwaysShowMode?: boolean;
}

export function TicketAssignmentBadges({
    assignedToName,
    assignmentMode,
    recordedAssignmentMode,
    activeAssignmentMode,
    showUnassigned = false,
    alwaysShowMode = false,
}: TicketAssignmentBadgesProps) {
    return (
        <>
            {assignedToName ? (
                <Badge variant="outline" className="gap-1">
                    <UserRoundCog className="size-3" />
                    PIC: {assignedToName}
                </Badge>
            ) : (
                showUnassigned && (
                    <Badge variant="outline" className="text-muted-foreground gap-1">
                        <UserRoundCog className="size-3" />
                        Tanpa PIC
                    </Badge>
                )
            )}
            {assignmentMode && (alwaysShowMode || assignmentMode !== activeAssignmentMode) && (
                <Badge variant="secondary">Mode: {assignmentModeLabel(assignmentMode)}</Badge>
            )}
            {recordedAssignmentMode && recordedAssignmentMode !== assignmentMode && (
                <Badge
                    variant="outline"
                    className="text-muted-foreground text-[10px]"
                    title="Mode laporan saat dibuat. Keputusan klaim mengikuti mode aktif saat ini."
                >
                    Dibuat saat: {assignmentModeLabel(recordedAssignmentMode)}
                </Badge>
            )}
            {/* {isOrphaned && (
                <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-400">
                    Tanpa PIC aktif
                </Badge>
            )} */}
        </>
    );
}
