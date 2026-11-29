<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\UserRole;
use App\Http\Controllers\Concerns\RendersRolePage;
use App\Http\Controllers\Controller;
use App\Http\Requests\OperatorPerformanceRequest;
use App\Models\User;
use App\Services\OperatorPerformanceService;
use App\Services\SessionTerminator;
use App\Services\TicketAssignmentService;
use App\Services\TicketCacheInvalidator;
use App\Support\IpMasker;
use App\Support\UserAgentParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Response;

class OperatorController extends Controller
{
    use RendersRolePage;

    /**
     * Tampilkan daftar pengguna (admin & operator) dengan paginasi, pencarian,
     * dan status online.
     *
     * Sengaja TIDAK di-cache: status online berubah setiap detik, dan cache
     * akan membuat badge "Online" berbohong.
     */
    public function index(Request $request): Response
    {
        $search = $request->query('search');
        $perPage = (int) $request->query('per_page', 10);

        if (! in_array($perPage, [10, 20, 50, 100], true)) {
            $perPage = 10;
        }

        $requestedRoles = $request->query('roles', []);
        if (! is_array($requestedRoles)) {
            $requestedRoles = [$requestedRoles];
        }

        // Whitelist nilai role dari sumber yang sudah ada (UserRole enum).
        $availableRoles = UserRole::values();
        $roles = array_values(array_intersect($requestedRoles, $availableRoles));

        $operators = User::query()
            ->when($search, function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when(! empty($roles), function ($query) use ($roles) {
                $query->whereIn('role', $roles);
            })
            ->latest()
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'is_active' => $user->is_active,
                'is_available' => $user->is_available,
                'created_at' => $user->created_at->toIso8601String(),
                ...self::presenceFor($user),
            ]);

        return $this->renderPage($request, 'operator-management/index', [
            'operators' => $operators,
            'filters' => [
                'search' => $search ?? '',
                'per_page' => $perPage,
                'roles' => $roles,
                'available_roles' => $availableRoles,
            ],
        ]);
    }

    /**
     * Tambah pengguna baru (Admin atau Operator).
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', 'in:admin,operator,operator_tim'],
            'is_available' => ['nullable', 'boolean'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->whereNull('deleted_at')],
            'password' => ['required', 'string', 'min:8'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'role.required' => 'Role wajib dipilih.',
            'role.in' => 'Role tidak valid.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email sudah terdaftar.',
            'password.required' => 'Password wajib diisi.',
            'password.min' => 'Password minimal 8 karakter.',
        ]);

        User::create([
            'name' => $validated['name'],
            'role' => $validated['role'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'is_available' => $request->has('is_available') ? $request->boolean('is_available') : true,
        ]);

        self::clearCache();

        $roleLabel = str_replace('_', ' ', ucfirst($validated['role']));

        return redirect()->back()->with('flash', [
            'success' => "{$roleLabel} {$validated['name']} berhasil ditambahkan!",
        ]);
    }

    /**
     * Perbarui data pengguna (Admin atau Operator).
     *
     * Menonaktifkan akun atau mengganti password ikut mengakhiri sesi aktif.
     */
    public function update(Request $request, User $operator): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', 'in:admin,operator,operator_tim'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->whereNull('deleted_at')->ignore($operator->id)],
            'is_active' => ['nullable', 'boolean'],
            'is_available' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:8'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'role.required' => 'Role wajib dipilih.',
            'role.in' => 'Role tidak valid.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email sudah digunakan oleh akun lain.',
            'password.min' => 'Password minimal 8 karakter.',
        ]);

        if ($operator->id === auth()->id() && $validated['role'] !== 'admin') {
            return redirect()->back()->withErrors([
                'role' => 'Anda tidak dapat mengubah role Anda sendiri dari Admin.',
            ]);
        }

        $wasActive = $operator->is_active;
        $wasAvailable = $operator->is_available;
        $willBeActive = $request->has('is_active') ? $request->boolean('is_active') : true;
        $willBeAvailable = $request->has('is_available') ? $request->boolean('is_available') : true;

        $updateData = [
            'name' => $validated['name'],
            'role' => $validated['role'],
            'email' => $validated['email'],
            'is_active' => $willBeActive,
            'is_available' => $willBeAvailable,
        ];

        $passwordChanged = ! empty($validated['password']);

        if ($passwordChanged) {
            $updateData['password'] = Hash::make($validated['password']);
        }

        $operator->update($updateData);

        self::clearCache();

        // Akun dinonaktifkan atau password diganti → putuskan sesi & cabut token.
        $reason = match (true) {
            $wasActive && ! $willBeActive => SessionTerminator::REASON_DEACTIVATED,
            $passwordChanged => SessionTerminator::REASON_PASSWORD_CHANGED,
            default => null,
        };

        if ($reason !== null) {
            // SessionTerminator sudah mencatat audit log (reason + forced_by).
            app(SessionTerminator::class)->terminate($operator, $reason, actor: auth()->user(), request: $request);
        }

        // Tiket tidak dipindahkan otomatis; admin hanya diberi tahu agar bisa reassign.
        if (($wasActive && ! $willBeActive) || ($wasAvailable && ! $willBeAvailable)) {
            app(TicketAssignmentService::class)->notifyOrphanedTickets($operator->fresh() ?? $operator);
        }

        // PIC aktif berubah -> invalidasi cache daftar/badge "Tanpa PIC Aktif".
        app(TicketCacheInvalidator::class)->invalidateTicket();

        return redirect()->back()->with('flash', [
            'success' => $reason === SessionTerminator::REASON_DEACTIVATED
                ? "Akun {$operator->name} dinonaktifkan dan sesi aktifnya telah diakhiri."
                : "Data pengguna {$operator->name} berhasil diperbarui!",
        ]);
    }

    /**
     * Hapus pengguna.
     */
    public function destroy(Request $request, User $operator): RedirectResponse
    {
        if ($operator->id === auth()->id()) {
            return redirect()->back()->withErrors([
                'error' => 'Anda tidak dapat menghapus akun Anda sendiri.',
            ]);
        }

        if ($operator->isAdmin() && User::where('role', 'admin')->count() <= 1) {
            return redirect()->back()->withErrors([
                'error' => 'Sistem harus menyisakan setidaknya satu akun admin.',
            ]);
        }

        $name = $operator->name;

        // Akun yang dihapus tetap boleh memutus sesinya sebelum baris hilang.
        app(SessionTerminator::class)->terminate($operator, SessionTerminator::REASON_FORCED_LOGOUT, actor: auth()->user(), request: $request);

        $operator->delete();

        app(TicketAssignmentService::class)->notifyOrphanedTickets($operator);

        app(TicketCacheInvalidator::class)->invalidateTicket();

        self::clearCache();

        return redirect()->back()->with('flash', [
            'success' => "Pengguna {$name} berhasil dihapus!",
        ]);
    }

    /**
     * Paksa logout operator lain. Hanya admin, hanya akun lain.
     */
    public function forceLogout(Request $request, User $operator): RedirectResponse
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->isAdmin(), 403);

        if ($operator->id === $actor->id) {
            return redirect()->back()->withErrors([
                'error' => 'Anda tidak dapat memaksa logout akun Anda sendiri.',
            ]);
        }

        $hadSession = filled($operator->current_session_id);

        // SessionTerminator sudah mencatat audit log (reason + forced_by),
        // jadi jangan tulis ulang di sini atau akan dobel.
        app(SessionTerminator::class)->terminate($operator, SessionTerminator::REASON_FORCED_LOGOUT, actor: $actor, request: $request);

        self::clearCache();

        return redirect()->back()->with('flash', [
            'success' => $hadSession
                ? "Sesi {$operator->name} telah diakhiri. Pengguna harus login kembali."
                : "{$operator->name} sedang tidak aktif. Tidak ada sesi untuk diakhiri.",
        ]);
    }

    /**
     * Invalidate operator Redis cache.
     */
    /**
     * Endpoint JSON performa operator (hanya admin).
     */
    public function performance(OperatorPerformanceRequest $request, OperatorPerformanceService $service): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $params = $request->validatedParams();
        $cacheKey = 'operator:performance:'.md5(json_encode($params));

        if ($params['refresh']) {
            Cache::forget($cacheKey);
        }

        $data = Cache::remember($cacheKey, now()->addSeconds(60), function () use ($service, $params) {
            return $service->compute($params);
        });

        return response()->json($data);
    }

    public static function clearCache(): void
    {
        if (Cache::has('operators:version')) {
            Cache::increment('operators:version');
        } else {
            Cache::put('operators:version', 2, now()->addDays(30));
        }
    }

    /**
     * Ringkasan status online untuk UI admin.
     *
     * @return array<string, mixed>
     */
    public static function presenceFor(User $user): array
    {
        return [
            'is_online' => $user->isOnline(),
            'last_active_at' => $user->last_activity_at?->toIso8601String(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'last_login_device' => UserAgentParser::label($user->last_login_agent),
            'last_login_ip' => IpMasker::mask($user->last_login_ip),
            'has_session' => filled($user->current_session_id),
        ];
    }
}
