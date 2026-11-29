<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DeleteAvatarAction
{
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $oldPath = $user->avatar_path;

            $user->forceFill(['avatar_path' => null])->save();

            if (filled($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        });
    }
}
