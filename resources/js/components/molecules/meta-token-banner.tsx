import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import { AlertTriangle, ArrowRight } from 'lucide-react';

export function MetaTokenBanner({ issue }: { issue?: { message: string; url: string } | null }) {
    if (!issue) {
        return null;
    }

    return (
        <div
            role="alert"
            className="mx-4 mt-3 flex flex-col gap-3 rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive sm:flex-row sm:items-center sm:justify-between lg:mx-6"
        >
            <div className="flex items-start gap-2">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                <p className="font-medium">{issue.message}</p>
            </div>
            <Button asChild size="sm" variant="outline" className="bg-background w-full shrink-0 gap-1.5 text-xs sm:w-auto">
                <Link href={issue.url}>
                    Perbarui token
                    <ArrowRight className="size-3" />
                </Link>
            </Button>
        </div>
    );
}
