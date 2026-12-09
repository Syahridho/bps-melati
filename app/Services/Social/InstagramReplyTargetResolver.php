<?php

namespace App\Services\Social;

use App\Models\Ticket;

/**
 * Menentukan tujuan kirim dan username tag dari bubble yang dibalas.
 *
 * - Top-level: tujuan = komentar itu sendiri, tag = penulis komentar.
 * - Balasan: tujuan = komentar induk (thread), tag = penulis bubble yang dibalas.
 * - Akun sendiri tidak pernah di-tag.
 */
class InstagramReplyTargetResolver
{
    public function __construct(private readonly InstagramCommentFetcher $fetcher) {}

    /**
     * @return array{target_id: string|null, tag_username: string|null, is_own: bool, thread_usernames: list<string>}
     */
    public function resolve(Ticket $bubble): array
    {
        if ($bubble->socialPlatform() !== 'instagram') {
            return [
                'target_id' => filled($bubble->external_id) ? (string) $bubble->external_id : null,
                'tag_username' => null,
                'is_own' => false,
                'thread_usernames' => [],
            ];
        }

        // Metadata lama mungkin belum memiliki username/parent_id. Ambil sekali
        // dari Graph API dan simpan agar retry tidak memanggil Graph terus.
        if (blank($bubble->ig_comment_id) || blank($bubble->ig_username)) {
            $this->hydrate($bubble);
        }

        $username = $bubble->instagramUsername();
        $isOwn = $username !== null && $this->isOwnAccount($username);

        return [
            'target_id' => $bubble->instagramTargetCommentId(),
            'tag_username' => $isOwn ? null : $username,
            'is_own' => $isOwn,
            'thread_usernames' => $this->threadUsernames($bubble),
        ];
    }

    public function isOwnAccount(string $username): bool
    {
        $normalized = ltrim(mb_strtolower(trim($username)), '@');
        if ($normalized === '') {
            return false;
        }

        $ownUsername = ltrim(mb_strtolower(trim((string) config('services.meta.ig_username', ''))), '@');
        if ($ownUsername !== '' && $normalized === $ownUsername) {
            return true;
        }

        return $normalized === mb_strtolower(trim((string) config('services.meta.ig_user_id', '')));
    }

    /**
     * Username yang benar-benar ada di thread/media yang sama.
     *
     * @return list<string>
     */
    public function threadUsernames(Ticket $bubble): array
    {
        $rootId = (string) ($bubble->instagramRootId() ?? '');
        $mediaId = (string) ($bubble->instagramMediaId() ?? '');

        if ($rootId === '') {
            return $bubble->instagramUsername() !== null ? [$bubble->instagramUsername()] : [];
        }

        $usernames = Ticket::query()
            ->where('source_app', 'social_instagram')
            ->when($mediaId !== '', fn ($q) => $q->where('external_parent_id', $mediaId))
            ->whereNotNull('ig_username')
            ->get()
            ->filter(fn (Ticket $ticket): bool => (string) ($ticket->instagramRootId() ?? '') === $rootId)
            ->pluck('ig_username')
            ->map(fn ($value): string => ltrim(mb_strtolower(trim((string) $value)), '@'))
            ->filter(fn (string $value): bool => $value !== '' && ! $this->isOwnAccount($value))
            ->unique()
            ->values()
            ->all();

        return array_values($usernames);
    }

    /**
     * @param  list<string>  $extra
     * @return list<string>
     */
    public function normalizeExtraTags(Ticket $bubble, array $extra): array
    {
        $max = max(0, (int) config('social_reply.instagram.max_extra_tags', 3));
        $allowed = $this->threadUsernames($bubble);

        $normalized = [];
        foreach ($extra as $tag) {
            $tag = ltrim(mb_strtolower(trim((string) $tag)), '@');
            if ($tag === '' || $this->isOwnAccount($tag) || ! in_array($tag, $allowed, true)) {
                continue;
            }

            $normalized[$tag] = $tag;
        }

        return array_slice(array_values($normalized), 0, $max);
    }

    private function hydrate(Ticket $bubble): void
    {
        $commentId = trim((string) ($bubble->ig_comment_id ?? $bubble->external_id ?? ''));
        if ($commentId === '') {
            return;
        }

        $data = $this->fetcher->fetchComment($commentId);
        if ($data === null) {
            return;
        }

        $username = isset($data['username']) ? ltrim(trim((string) $data['username']), '@') : null;
        $parent = isset($data['parent_id']) && trim((string) $data['parent_id']) !== ''
            ? trim((string) $data['parent_id'])
            : null;

        $updates = ['ig_comment_id' => $commentId];
        if ($username !== null && $username !== '') {
            $updates['ig_username'] = $username;
        }
        if ($parent !== null) {
            $updates['ig_parent_id'] = $parent;
        }

        $bubble->forceFill($updates)->saveQuietly();
    }
}
