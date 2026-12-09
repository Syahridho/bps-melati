import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { type LegalCalloutData } from '@/types/legal';
import { AlertTriangle, Info } from 'lucide-react';

interface LegalCalloutProps {
    callout: LegalCalloutData;
}

export function LegalCallout({ callout }: LegalCalloutProps) {
    const isWarning = callout.variant === 'warning';

    return (
        <Alert variant={isWarning ? 'destructive' : 'default'}>
            {isWarning ? <AlertTriangle className="size-4" /> : <Info className="size-4" />}
            <AlertTitle>{callout.title}</AlertTitle>
            <AlertDescription>{callout.body}</AlertDescription>
        </Alert>
    );
}
