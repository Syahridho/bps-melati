import { StepItem } from '@/components/molecules/legal/step-item';
import { Card, CardContent } from '@/components/ui/card';
import { type LegalStepData } from '@/types/legal';

interface DeletionStepsProps {
    steps: LegalStepData[];
}

export function DeletionSteps({ steps }: DeletionStepsProps) {
    if (steps.length === 0) {
        return null;
    }

    return (
        <Card>
            <CardContent className="pt-6">
                <ol className="space-y-5">
                    {steps.map((step) => (
                        <StepItem key={step.number} step={step} />
                    ))}
                </ol>
            </CardContent>
        </Card>
    );
}
