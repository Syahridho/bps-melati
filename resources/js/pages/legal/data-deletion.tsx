import { DeletionSteps } from '@/components/organisms/legal/deletion-steps';
import { LegalDocument } from '@/components/organisms/legal/legal-document';
import { PublicLegalLayout } from '@/components/templates/layout/public-legal-layout';
import { type LegalPageProps } from '@/types/legal';

export default function DataDeletionPage({ document, contact, canonicalUrl }: LegalPageProps) {
    return (
        <PublicLegalLayout title={document.title} description={document.description} canonicalUrl={canonicalUrl} organization={contact.organization}>
            <LegalDocument document={document} contact={contact}>
                <DeletionSteps steps={document.steps ?? []} />
            </LegalDocument>
        </PublicLegalLayout>
    );
}
