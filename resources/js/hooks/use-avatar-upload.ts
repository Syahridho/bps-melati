import { router } from '@inertiajs/react';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';

const MAX_SIZE = 2 * 1024 * 1024;
const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

export function useAvatarUpload(onSuccess?: () => void) {
    const [file, setFile] = useState<File | null>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);

    const reset = useCallback(() => {
        if (preview) {
            URL.revokeObjectURL(preview);
        }
        setFile(null);
        setPreview(null);
        setError(null);
    }, [preview]);

    const selectFile = useCallback(
        (candidate: File) => {
            setError(null);

            if (!ALLOWED_TYPES.includes(candidate.type)) {
                setError('Format gambar harus JPG, PNG, atau WEBP.');
                return;
            }

            if (candidate.size > MAX_SIZE) {
                setError('Ukuran gambar maksimal 2 MB.');
                return;
            }

            const objectUrl = URL.createObjectURL(candidate);
            const img = new Image();
            img.onload = () => {
                if (img.width < 128 || img.height < 128) {
                    URL.revokeObjectURL(objectUrl);
                    setError('Dimensi gambar minimal 128x128 piksel.');
                    return;
                }

                if (preview) {
                    URL.revokeObjectURL(preview);
                }
                setFile(candidate);
                setPreview(objectUrl);
            };
            img.onerror = () => {
                URL.revokeObjectURL(objectUrl);
                setError('File bukan gambar valid.');
            };
            img.src = objectUrl;
        },
        [preview],
    );

    const submit = useCallback(() => {
        if (!file) {
            setError('Pilih foto terlebih dahulu.');
            return;
        }

        const formData = new FormData();
        formData.append('avatar', file);

        setProcessing(true);
        setError(null);

        router.post(route('settings.profile.avatar.store'), formData, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                toast.success('Foto profil berhasil diperbarui.');
                reset();
                onSuccess?.();
                router.reload({ only: ['auth'] });
            },
            onError: (errors) => {
                setError(errors.avatar ?? 'Gagal mengunggah foto.');
            },
            onFinish: () => {
                setProcessing(false);
            },
        });
    }, [file, onSuccess, reset]);

    const remove = useCallback(() => {
        router.delete(route('settings.profile.avatar.destroy'), {
            preserveScroll: true,
            onSuccess: () => {
                toast.success('Foto profil berhasil dihapus.');
                reset();
                onSuccess?.();
                router.reload({ only: ['auth'] });
            },
            onError: () => {
                setError('Gagal menghapus foto.');
            },
        });
    }, [onSuccess, reset]);

    return {
        file,
        preview,
        error,
        processing,
        selectFile,
        reset,
        submit,
        remove,
        setError,
    };
}
