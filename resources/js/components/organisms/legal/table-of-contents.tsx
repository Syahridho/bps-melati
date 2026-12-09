import { TocItem } from '@/components/molecules/legal/toc-item';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ScrollArea } from '@/components/ui/scroll-area';
import { type LegalSectionData } from '@/types/legal';

interface TableOfContentsProps {
    sections: LegalSectionData[];
}

export function TableOfContents({ sections }: TableOfContentsProps) {
    if (sections.length === 0) {
        return null;
    }

    return (
        <nav aria-label="Daftar isi dokumen">
            {/* Mobile: Accordion ringkas */}
            <div className="lg:hidden">
                <Accordion type="single" collapsible className="bg-card rounded-lg border px-4">
                    <AccordionItem value="toc" className="border-b-0">
                        <AccordionTrigger className="py-3 text-sm font-medium">Daftar Isi</AccordionTrigger>
                        <AccordionContent>
                            <ul className="space-y-1 pb-2">
                                {sections.map((section) => (
                                    <TocItem key={section.id} id={section.id} label={section.heading} />
                                ))}
                            </ul>
                        </AccordionContent>
                    </AccordionItem>
                </Accordion>
            </div>

            {/* Desktop: Sticky card */}
            <div className="hidden lg:block lg:sticky lg:top-20">
                <Card>
                    <CardHeader className="pb-2">
                        <CardTitle className="text-sm font-semibold">Daftar Isi</CardTitle>
                    </CardHeader>
                    <CardContent className="pt-0">
                        <ScrollArea className="max-h-[calc(100vh-12rem)]">
                            <ul className="space-y-1 pr-3">
                                {sections.map((section) => (
                                    <TocItem key={section.id} id={section.id} label={section.heading} />
                                ))}
                            </ul>
                        </ScrollArea>
                    </CardContent>
                </Card>
            </div>
        </nav>
    );
}
