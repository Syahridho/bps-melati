<?php

namespace App\Console\Commands;

use App\Services\Social\MetaTokenService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class DiagnoseInstagramDmCommand extends Command
{
    protected $signature = 'instagram:dm-diagnose';

    protected $description = 'Periksa konfigurasi token, izin DM Instagram, subscribe webhook, dan akses endpoint conversations.';

    public function handle(MetaTokenService $metaTokens): int
    {
        $pageId = trim((string) config('services.meta.page_id', ''));
        $igUserId = trim((string) config('services.meta.ig_user_id', ''));
        $appSecret = trim((string) config('services.meta.app_secret', ''));
        $verifyToken = trim((string) config('services.meta.webhook_verify_token', ''));
        $rawToken = trim((string) config('services.meta.page_token', ''));
        $version = trim((string) config('services.meta.graph_version', 'v19.0'));
        $appMode = trim((string) config('services.meta.app_mode', 'development'));

        $this->info('=== Diagnostik Instagram DM Melati ===');
        $this->line('Mode Aplikasi : '.$appMode);
        $this->line('Graph Version : '.$version);
        $this->line('META_PAGE_ID  : '.($pageId !== '' ? $pageId : '[KOSONG]'));
        $this->line('META_IG_USER_ID: '.($igUserId !== '' ? $igUserId : '[KOSONG]'));
        $this->line('META_APP_SECRET: '.($appSecret !== '' ? 'terisi' : '[KOSONG - webhook POST akan menolak 403]'));
        $this->line('META_WEBHOOK_VERIFY_TOKEN: '.($verifyToken !== '' ? 'terisi' : '[KOSONG - webhook GET akan menolak 403]'));
        $this->line('META_PAGE_TOKEN: '.($rawToken !== '' ? 'terisi (****'.mb_substr($rawToken, -4).')' : '[KOSONG]'));

        if ($rawToken === '' || $pageId === '') {
            $this->warn('Lengkapi META_PAGE_ID dan META_PAGE_TOKEN di .env terlebih dahulu.');

            return self::FAILURE;
        }

        $pageToken = $metaTokens->resolvePageToken($pageId);
        if ($pageToken === null) {
            $this->error('Gagal me-resolve Page Access Token. Pastikan token valid dan punya akses ke Page.');

            return self::FAILURE;
        }

        $dmPerm = $metaTokens->dmPermissionFor('instagram');
        $this->line('Izin DM Instagram: '.($dmPerm['granted'] ? 'TERPENUHI ('.implode(', ', $dmPerm['matched'] ?? []).')' : 'BELUM TERDETEKSI / KURANG (butuh instagram_manage_messages atau instagram_business_manage_messages)'));

        try {
            $subRes = Http::withToken($pageToken)->timeout(10)->get("https://graph.facebook.com/{$version}/{$pageId}/subscribed_apps");
            if ($subRes->successful()) {
                $apps = $subRes->json('data', []);
                $this->line('Subscribed Apps pada Page: '.(is_array($apps) ? count($apps).' app terdaftar' : 'tidak diketahui'));
            } else {
                $this->warn('Gagal cek subscribed_apps: '.($subRes->json('error.message') ?? $subRes->status()));
            }
        } catch (\Throwable $e) {
            $this->warn('Error cek subscribed_apps: '.$e->getMessage());
        }

        try {
            $convRes = Http::withToken($pageToken)->timeout(10)->get("https://graph.facebook.com/{$version}/{$pageId}/conversations", [
                'platform' => 'instagram',
                'limit' => 1,
            ]);
            if ($convRes->successful()) {
                $count = count((array) $convRes->json('data', []));
                $this->info("Akses endpoint /conversations: OK ({$count} percakapan sampel diambil).");
            } else {
                $err = $convRes->json('error', []);
                $this->error('Akses endpoint /conversations gagal (kode '.($err['code'] ?? $convRes->status()).'): '.($err['message'] ?? 'Unknown error'));
            }
        } catch (\Throwable $e) {
            $this->error('Error cek /conversations: '.$e->getMessage());
        }

        if (strtolower($appMode) !== 'live') {
            $this->comment('Catatan Mode Development: DM hanya masuk ke webhook/conversations jika akun pengirim terdaftar sebagai Instagram Tester di Meta App Dashboard dan sudah menerima undangan di aplikasi Instagram.');
        }

        return self::SUCCESS;
    }
}
