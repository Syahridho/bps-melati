import { LegalHeading } from '@/components/atoms/legal/legal-heading';
import { LegalText } from '@/components/atoms/legal/legal-text';
import { UpdatedAtBadge } from '@/components/atoms/legal/updated-at-badge';
import { ContactCard } from '@/components/molecules/legal/contact-card';
import { LegalSection } from '@/components/molecules/legal/legal-section';
import { TableOfContents } from '@/components/organisms/legal/table-of-contents';
import { Separator } from '@/components/ui/separator';
import { type LegalContactData, type LegalDocumentData } from '@/types/legal';
import { type ReactNode } from 'react';

interface LegalDocumentProps {
    document: LegalDocumentData;
    contact: LegalContactData;
    children?: ReactNode;
}

export function LegalDocument({ document, contact, children }: LegalDocumentProps) {
    return (
        <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_240px] lg:items-start">
            <article className="min-w-0 max-w-3xl space-y-8">
                <header className="space-y-3">
                    <UpdatedAtBadge date={document.updated_at} />
                    <LegalHeading as="h1">{document.title}</LegalHeading>
                    <LegalText>{document.description}</LegalText>
                </header>

                <div className="lg:hidden">
                    <TableOfContents sections={document.sections} />
                </div>

                <Separator />

                <div className="space-y-8">
                    {document.sections.map((section, idx) => (
                        <div key={section.id} className="space-y-8">
                            <LegalSection section={section} />
                            {idx < document.sections.length - 1 && <Separator />}
                        </div>
                    ))}
                </div>

                {children}

                <Separator />

                <ContactCard contact={contact} mailtoSubject={document.mailto_subject} />
            </article>

            <aside className="hidden lg:block">
                <TableOfContents sections={document.sections} />
            </aside>
        </div>
    );
}
