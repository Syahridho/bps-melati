/**
 * Sanitasi nama pelapor Facebook agar aman dipakai sebagai awalan @Nama
 * tanpa karakter yang merusak format tag @[id].
 */
export function sanitizeFacebookDisplayName(name?: string | null): string | null {
    if (!name) {
        return null;
    }

    const cleaned = name
        .replace(/[[\]@\r\n\t]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 80);

    return cleaned !== '' ? cleaned : null;
}

/**
 * Bangun pratinjau pesan balasan komentar Facebook dengan awalan @Nama pelapor,
 * tanpa men-tag dua kali jika operator sudah mengetik @Nama di pesan.
 */
export function buildFacebookTagPreview(message: string, reporterName?: string | null, tagRequested = true): string {
    const body = message.trim();
    if (!tagRequested) {
        return body;
    }

    const cleanName = sanitizeFacebookDisplayName(reporterName);
    if (!cleanName) {
        return body;
    }

    const escaped = cleanName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const alreadyTagged = new RegExp(`(?<!\\w)@${escaped}(?!\\w)`, 'iu').test(body);
    if (alreadyTagged) {
        return body;
    }

    return body !== '' ? `@${cleanName} ${body}` : `@${cleanName}`;
}

/**
 * Pecah teks menjadi segmen biasa dan token @mention untuk dirender aman
 * sebagai React elements tanpa innerHTML/XSS.
 */
export function splitTextWithMentions(text: string): Array<{ text: string; isMention: boolean }> {
    if (!text) {
        return [];
    }

    const parts = text.split(/(@[A-Za-z0-9_.]+)/g);

    return parts
        .filter((part) => part.length > 0)
        .map((part) => ({
            text: part,
            isMention: /^@[A-Za-z0-9_.]+$/.test(part),
        }));
}
