<?php

namespace App\Http\Middleware;

use App\Models\AuditFlag;
use App\Services\Social\MetaTokenService;
use App\Services\Social\QueueHealthService;
use App\Support\InboxCounter;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $resolveQuote = function (): array {
            [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

            return ['message' => trim($message), 'author' => trim($author)];
        };

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => $request->routeIs('login', 'register', 'password.*', 'verification.*')
                ? $resolveQuote
                : Inertia::optional($resolveQuote),
            'auth' => [
                'user' => $request->user() === null ? null : [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->role?->value,
                    'avatar_url' => $request->user()->avatar_url,
                ],
            ],
            'inbox_open_count' => fn () => ($request->user()?->isAdmin() || $request->user()?->isOperator())
                ? InboxCounter::getCounts($request->user())['semua']
                : 0,
            'my_reports_open_count' => fn () => InboxCounter::getAssignedActiveCount($request->user()),
            'audit_log_badge' => fn () => ($request->user()?->isAdmin())
                ? (int) Cache::remember('auditflags:new_count:'.AuditFlag::cacheVersion(), 30, function (): int {
                    try {
                        return (int) AuditFlag::where('status', 'baru')
                            ->selectRaw('COUNT(DISTINCT COALESCE(ticket_id, id)) as c')
                            ->value('c');
                    } catch (\Throwable $e) {
                        return 0;
                    }
                })
                : 0,
            'notifications_unread_count' => fn () => InboxCounter::getUnreadCount($request->user()),
            // Banner admin: worker antrean mati, job menumpuk, atau tanggapan macet/gagal.
            'delivery_health' => fn () => $request->user()?->isAdmin()
                ? app(QueueHealthService::class)->banner()
                : null,
            'meta_token_issue' => fn () => $request->user()?->isAdmin()
                ? app(MetaTokenService::class)->issue()
                : null,
            'vapid_public_key' => env('VAPID_PUBLIC_KEY'),
            'flash' => [
                'ticket_number' => fn () => $request->session()->get('ticket_number'),
                'success' => fn () => $request->session()->get('flash.success') ?? $request->session()->get('success'),
                'error' => fn () => $request->session()->get('flash.error') ?? $request->session()->get('error'),
            ],
        ];
    }
}
