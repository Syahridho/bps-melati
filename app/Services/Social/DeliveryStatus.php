<?php

namespace App\Services\Social;

use App\Enums\SocialReplyStatus;
use App\Models\SocialReplyDelivery;

/**
 * Status tampilan pengiriman tanggapan:
 * pending -> "Menunggu", sending -> "Mengirim", sent -> "Terkirim",
 * failed -> "Gagal", skipped -> "Dilewati", dan stuck -> "Macet".
 *
 * `stuck` tidak disimpan di database; nilainya diturunkan dari waktu masuk
 * antrean/percobaan terakhir agar data lama tidak perlu diubah massal.
 */
final class DeliveryStatus
{
    public static function thresholdMinutes(): int
    {
        return max(1, (int) config('services.social_import.reply.stuck_after_minutes', 2));
    }

    public static function value(?SocialReplyDelivery $delivery): ?string
    {
        if ($delivery === null) {
            return null;
        }

        $raw = $delivery->status instanceof SocialReplyStatus
            ? $delivery->status->value
            : (string) $delivery->status;

        if (in_array($raw, [
            SocialReplyStatus::Sent->value,
            SocialReplyStatus::Failed->value,
            SocialReplyStatus::Skipped->value,
        ], true)) {
            return $raw;
        }

        $reference = $raw === SocialReplyStatus::Sending->value
            ? ($delivery->last_attempt_at ?? $delivery->updated_at)
            : ($delivery->queued_at ?? $delivery->created_at);

        if ($reference !== null && $reference->lt(now()->subMinutes(self::thresholdMinutes()))) {
            return 'stuck';
        }

        return $raw;
    }

    public static function isStuck(?SocialReplyDelivery $delivery): bool
    {
        return self::value($delivery) === 'stuck';
    }

    public static function isResendable(?SocialReplyDelivery $delivery): bool
    {
        return in_array(self::value($delivery), ['failed', 'stuck'], true);
    }
}
