import { UserAvatar } from '@/components/molecules/user-avatar';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useState } from 'react';
import { AvatarUploadModal } from './avatar-upload-modal';

interface AvatarCardProps {
    name: string;
    avatarUrl?: string | null;
}

export function AvatarCard({ name, avatarUrl }: AvatarCardProps) {
    const [open, setOpen] = useState(false);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-lg font-semibold">Foto Profil</CardTitle>
                <CardDescription>Perbarui foto profil yang tampil di area internal.</CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col items-center gap-4 sm:flex-row sm:items-center">
                <UserAvatar name={name} avatarUrl={avatarUrl} className="h-24 w-24 text-2xl" />
                <div className="flex flex-col gap-2">
                    <Button onClick={() => setOpen(true)}>Ubah Foto</Button>
                </div>
                <AvatarUploadModal open={open} onOpenChange={setOpen} name={name} avatarUrl={avatarUrl} hasAvatar={Boolean(avatarUrl)} />
            </CardContent>
        </Card>
    );
}
