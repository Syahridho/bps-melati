<?php

namespace App\Http\Controllers\Settings;

use App\Actions\DeleteAvatarAction;
use App\Actions\UpdateAvatarAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAvatarRequest;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;

class ProfileAvatarController extends Controller
{
    public function store(UpdateAvatarRequest $request, UpdateAvatarAction $action): RedirectResponse
    {
        $user = $request->user();

        $action->handle($user, $request->file('avatar'));

        AuditLogger::log(
            eventType: 'user.avatar.updated',
            category: 'user',
            actor: $user,
            request: $request,
            severity: 'notice',
        );

        return back()->with('flash', [
            'success' => 'Foto profil berhasil diperbarui.',
        ]);
    }

    public function destroy(DeleteAvatarAction $action): RedirectResponse
    {
        $user = request()->user();

        $action->handle($user);

        AuditLogger::log(
            eventType: 'user.avatar.deleted',
            category: 'user',
            actor: $user,
            request: request(),
            severity: 'notice',
        );

        return back()->with('flash', [
            'success' => 'Foto profil berhasil dihapus.',
        ]);
    }
}
