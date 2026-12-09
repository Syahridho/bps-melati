import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { type LegalContactData } from '@/types/legal';
import { Mail } from 'lucide-react';

interface ContactCardProps {
    contact: LegalContactData;
    mailtoSubject?: string;
}

export function ContactCard({ contact, mailtoSubject }: ContactCardProps) {
    const mailtoHref = mailtoSubject
        ? `mailto:${contact.email}?subject=${encodeURIComponent(mailtoSubject)}`
        : `mailto:${contact.email}`;

    return (
        <Card>
            <CardHeader className="pb-3">
                <CardTitle className="text-base">{contact.organization}</CardTitle>
                <CardDescription>Kontak resmi layanan {contact.app_name}</CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-muted-foreground text-sm break-all">{contact.email}</p>
                <Button asChild variant="outline" size="sm" className="shrink-0 gap-1.5">
                    <a href={mailtoHref}>
                        <Mail className="size-4" />
                        Kirim Email
                    </a>
                </Button>
            </CardContent>
        </Card>
    );
}
