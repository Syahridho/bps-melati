import { UserAvatar } from '@/components/molecules/user-avatar';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useAvatarUpload } from '@/hooks/use-avatar-upload';
import { cn } from '@/lib/utils';
import { LoaderCircle, Upload } from 'lucide-react';
import { useCallback, useRef, useState } from 'react';

interface AvatarUploadModalProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    name: string;
    avatarUrl?: string | null;
    hasAvatar: boolean;
}

export function AvatarUploadModal({ open, onOpenChange, name, avatarUrl, hasAvatar }: AvatarUploadModalProps) {
    const inputRef = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);
    const upload = useAvatarUpload(() => onOpenChange(false));

    const handleFiles = useCallback(
        (files: FileList | null) => {
            if (!files || files.length === 0) return;
            upload.selectFile(files[0]);
        },
        [upload],
    );

    const handleClose = useCallback(() => {
        upload.reset();
        onOpenChange(false);
    }, [upload, onOpenChange]);

    const handleDrop = useCallback(
        (e: React.DragEvent<HTMLDivElement>) => {
            e.preventDefault();
            setDragging(false);
            handleFiles(e.dataTransfer.files);
        },
        [handleFiles],
    );

    return (
        <Dialog open={open} onOpenChange={(value) => (value ? onOpenChange(true) : handleClose())}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Ubah Foto Profil</DialogTitle>
                    <DialogDescription>Pilih foto baru untuk profil Anda.</DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div
                        className={cn(
                            'flex cursor-pointer flex-col items-center justify-center gap-3 rounded-lg border-2 border-dashed p-6 transition-colors',
                            dragging ? 'border-primary bg-primary/5' : 'border-muted-foreground/25',
                        )}
                        onClick={() => inputRef.current?.click()}
                        onDragOver={(e) => {
                            e.preventDefault();
                            setDragging(true);
                        }}
                        onDragLeave={() => setDragging(false)}
                        onDrop={handleDrop}
                    >
                        <input
                            ref={inputRef}
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="hidden"
                            onChange={(e) => handleFiles(e.target.files)}
                        />

                        <div className="relative">
                            {upload.preview ? (
                                <UserAvatar name={name} avatarUrl={upload.preview} className="h-24 w-24" />
                            ) : (
                                <UserAvatar name={name} avatarUrl={avatarUrl} className="h-24 w-24" />
                            )}
                        </div>

                        <div className="text-center text-sm">
                            <p className="font-medium">Klik atau seret file ke sini</p>
                            <p className="text-muted-foreground text-xs">JPG, PNG, WEBP. Maks 2 MB. Min 128x128 px.</p>
                        </div>
                        <Upload className="text-muted-foreground h-5 w-5" />
                    </div>

                    {upload.error && <p className="text-destructive text-sm">{upload.error}</p>}
                </div>

                <DialogFooter className="flex-col gap-2 sm:flex-row">
                    {hasAvatar && (
                        <Button type="button" variant="destructive" onClick={upload.remove} disabled={upload.processing} className="sm:mr-auto">
                            {upload.processing ? <LoaderCircle className="mr-1.5 h-4 w-4 animate-spin" /> : null}
                            Hapus Foto
                        </Button>
                    )}
                    <Button type="button" variant="outline" onClick={handleClose} disabled={upload.processing}>
                        Batal
                    </Button>
                    <Button type="button" onClick={upload.submit} disabled={upload.processing || !upload.file}>
                        {upload.processing ? <LoaderCircle className="mr-1.5 h-4 w-4 animate-spin" /> : null}
                        Simpan
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
