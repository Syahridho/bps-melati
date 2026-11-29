<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class UpdateAvatarAction
{
    /**
     * Proses gambar, simpan, hapus file lama. Kembalikan path baru.
     *
     * @throws \RuntimeException
     */
    public function handle(User $user, UploadedFile $file): string
    {
        $newPath = null;

        try {
            $newPath = $this->processAndStore($file);

            DB::transaction(function () use ($user, $newPath): void {
                $oldPath = $user->avatar_path;

                $user->forceFill(['avatar_path' => $newPath])->save();

                if (filled($oldPath) && $oldPath !== $newPath) {
                    Storage::disk('public')->delete($oldPath);
                }
            });

            return $newPath;
        } catch (Throwable $e) {
            if ($newPath !== null) {
                Storage::disk('public')->delete($newPath);
            }

            throw $e;
        }
    }

    private function processAndStore(UploadedFile $file): string
    {
        $sourcePath = $file->getRealPath();
        if ($sourcePath === false) {
            throw new \RuntimeException('File tidak dapat dibaca.');
        }

        $info = @getimagesize($sourcePath);
        if ($info === false) {
            throw new \RuntimeException('File bukan gambar valid.');
        }

        [$width, $height] = $info;

        $source = $this->createImageResource($sourcePath, (int) $info[2]);
        if ($source === null) {
            throw new \RuntimeException('Gagal memproses gambar.');
        }

        // Crop persegi tengah
        $side = min($width, $height);
        $srcX = (int) floor(($width - $side) / 2);
        $srcY = (int) floor(($height - $side) / 2);

        $canvas = imagecreatetruecolor(256, 256);
        if ($canvas === false) {
            imagedestroy($source);
            throw new \RuntimeException('Gagal membuat canvas.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);

        imagecopyresampled(
            $canvas,
            $source,
            0, 0, $srcX, $srcY,
            256, 256, $side, $side
        );

        imagedestroy($source);

        $filename = 'avatars/'.Str::uuid()->toString().'.webp';
        $absolutePath = Storage::disk('public')->path($filename);

        $dir = dirname($absolutePath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $ok = imagewebp($canvas, $absolutePath, 85);
        imagedestroy($canvas);

        if (! $ok) {
            throw new \RuntimeException('Gagal menyimpan gambar.');
        }

        return $filename;
    }

    private function createImageResource(string $path, int $type): ?\GdImage
    {
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path) ?: null,
            IMAGETYPE_PNG => @imagecreatefrompng($path) ?: null,
            IMAGETYPE_WEBP => @imagecreatefromwebp($path) ?: null,
            IMAGETYPE_GIF => @imagecreatefromgif($path) ?: null,
            default => null,
        };
    }
}
