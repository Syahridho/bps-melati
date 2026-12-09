<?php

namespace App\Console\Commands;

use App\Services\Social\MetaTokenService;
use Illuminate\Console\Command;

class CheckMetaToken extends Command
{
    protected $signature = 'meta:check-token';

    protected $description = 'Periksa validitas dan masa berlaku token Meta, lalu beri tahu admin bila bermasalah.';

    public function handle(MetaTokenService $service): int
    {
        $result = $service->check(notify: true);

        $this->info('Status token Meta: '.($result['token_status'] ?? 'unknown'));

        return self::SUCCESS;
    }
}
