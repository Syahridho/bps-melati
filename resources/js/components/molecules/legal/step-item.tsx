import { LegalText } from '@/components/atoms/legal/legal-text';
import { type LegalStepData } from '@/types/legal';

interface StepItemProps {
    step: LegalStepData;
}

export function StepItem({ step }: StepItemProps) {
    return (
        <li className="flex items-start gap-3.5">
            <span
                className="bg-primary text-primary-foreground flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold tabular-nums"
                aria-hidden="true"
            >
                {step.number}
            </span>
            <div className="min-w-0 space-y-1">
                <p className="text-foreground text-sm font-medium sm:text-base">
                    {step.number}. {step.title}
                </p>
                <LegalText>{step.description}</LegalText>
            </div>
        </li>
    );
}
