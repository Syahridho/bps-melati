import { LegalHeading } from '@/components/atoms/legal/legal-heading';
import { LegalList } from '@/components/atoms/legal/legal-list';
import { LegalText } from '@/components/atoms/legal/legal-text';
import { LegalCallout } from '@/components/molecules/legal/legal-callout';
import { type LegalSectionData } from '@/types/legal';

interface LegalSectionProps {
    section: LegalSectionData;
}

export function LegalSection({ section }: LegalSectionProps) {
    return (
        <section aria-labelledby={section.id} className="space-y-3">
            <LegalHeading as="h2" id={section.id}>
                {section.heading}
            </LegalHeading>

            {section.paragraphs?.map((paragraph, idx) => (
                <LegalText key={idx}>{paragraph}</LegalText>
            ))}

            {section.list && section.list.length > 0 && <LegalList items={section.list} />}

            {section.callout && <LegalCallout callout={section.callout} />}
        </section>
    );
}
