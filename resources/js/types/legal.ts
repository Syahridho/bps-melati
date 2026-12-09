export interface LegalCalloutData {
    variant?: 'info' | 'warning';
    title: string;
    body: string;
}

export interface LegalSectionData {
    id: string;
    heading: string;
    paragraphs?: string[];
    list?: string[];
    callout?: LegalCalloutData;
}

export interface LegalStepData {
    number: number;
    title: string;
    description: string;
}

export interface LegalDocumentData {
    slug: string;
    route_name: string;
    title: string;
    description: string;
    updated_at: string;
    sections: LegalSectionData[];
    steps?: LegalStepData[];
    mailto_subject?: string;
}

export interface LegalContactData {
    organization: string;
    email: string;
    app_name: string;
}

export interface LegalPageProps {
    document: LegalDocumentData;
    contact: LegalContactData;
    canonicalUrl: string;
}
