import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Skeleton } from '@/components/ui/skeleton';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';
import { useEffect, useState } from 'react';

interface UserAvatarProps {
    name: string;
    avatarUrl?: string | null;
    className?: string;
}

export function UserAvatar({ name, avatarUrl, className }: UserAvatarProps) {
    const getInitials = useInitials();
    const [loaded, setLoaded] = useState(false);
    const [errored, setErrored] = useState(false);

    useEffect(() => {
        setLoaded(false);
        setErrored(false);
    }, [avatarUrl]);

    const showImage = Boolean(avatarUrl) && !errored;

    return (
        <Avatar className={cn('relative overflow-hidden rounded-full', className)}>
            {showImage && (
                <>
                    {!loaded && <Skeleton className="absolute inset-0 h-full w-full rounded-full" />}
                    <AvatarImage
                        src={avatarUrl ?? undefined}
                        alt={name}
                        loading="lazy"
                        decoding="async"
                        className={cn('transition-opacity duration-200', loaded ? 'opacity-100' : 'opacity-0')}
                        onLoad={() => setLoaded(true)}
                        onError={() => setErrored(true)}
                    />
                </>
            )}
            <AvatarFallback className="rounded-full bg-neutral-200 text-black dark:bg-neutral-700 dark:text-white">
                {getInitials(name)}
            </AvatarFallback>
        </Avatar>
    );
}

export default UserAvatar;
