import { type InstagramThread, type InstagramThreadBubble } from '@/types/incoming-reports';
import { Button } from '@/components/ui/button';
import { MessageCircle, ShieldCheck } from 'lucide-react';

interface InstagramThreadProps {
    thread: InstagramThread;
    canReply: boolean;
    onReply: (bubble: InstagramThreadBubble) => void;
}

function formatTime(value: string | null): string {
    if (!value) {
        return '';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return `${date.toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', dateStyle: 'medium', timeStyle: 'short' })} WIB`;
}

export function InstagramThreadView({ thread, canReply, onReply }: InstagramThreadProps) {
    if (thread.bubbles.length === 0) {
        return null;
    }

    return (
        <section className="bg-card rounded-lg border p-4 sm:p-6" aria-label="Thread komentar Instagram">
            <div className="mb-4 flex items-center justify-between gap-2">
                <div>
                    <h3 className="font-semibold">Thread Instagram</h3>
                    <p className="text-muted-foreground text-xs">
                        Setiap komentar adalah bubble. Balas bubble tertentu agar tag dan tujuan thread tepat.
                    </p>
                </div>
                <span className="text-muted-foreground text-xs">{thread.bubbles.length} komentar</span>
            </div>

            <ol className="space-y-3">
                {thread.bubbles.map((bubble) => (
                    <li
                        key={bubble.id}
                        className={`rounded-lg border p-3 ${bubble.is_current ? 'border-pink-500/40 bg-pink-500/5' : 'bg-muted/20'}`}
                    >
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2 text-xs">
                                    <span className="font-medium">@{bubble.username ?? 'tanpa-username'}</span>
                                    {bubble.is_own && (
                                        <span className="inline-flex items-center gap-1 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0.5 text-[10px] text-emerald-700 dark:text-emerald-400">
                                            <ShieldCheck className="size-3" /> akun sendiri
                                        </span>
                                    )}
                                    {bubble.is_current && <span className="text-muted-foreground">(dibuka)</span>}
                                    <span className="text-muted-foreground">{formatTime(bubble.created_at)}</span>
                                </div>
                                <p className="mt-1 text-sm whitespace-pre-wrap">{bubble.content}</p>
                            </div>

                            {canReply && (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={bubble.is_current ? 'default' : 'outline'}
                                    className="shrink-0 gap-1.5 text-xs"
                                    onClick={() => onReply(bubble)}
                                >
                                    <MessageCircle className="size-3.5" />
                                    Balas bubble ini
                                </Button>
                            )}
                        </div>
                    </li>
                ))}
            </ol>
        </section>
    );
}
