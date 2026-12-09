import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveNavContext } from './resolve-nav-context.ts';

test('resolves my-reports origin with preserved query params for operator', () => {
    const ctx = resolveNavContext({
        url: '/dashboard/operator/incoming-reports/A-1400/122026/DY40?from=semua&origin=my-reports&page=2&per_page=20&q=palas',
        role: 'operator',
        from: 'my-reports',
        ticket: { status: 'baru', assigned_to: 10 },
        currentUserId: 10,
    });

    assert.equal(ctx.origin, 'my-reports');
    assert.equal(ctx.activeMenuPath, '/dashboard/operator/my-reports');
    assert.equal(ctx.backLabel, 'Laporan Saya');
    assert.equal(ctx.parentLabel, 'Laporan Saya');
    assert.equal(ctx.backHref, '/dashboard/operator/my-reports?from=semua&page=2&per_page=20&q=palas');
    assert.equal(ctx.parentHref, '/dashboard/operator/my-reports?from=semua&page=2&per_page=20&q=palas');
});

test('resolves incoming origin when opened from Laporan Masuk', () => {
    const ctx = resolveNavContext({
        url: '/dashboard/operator/incoming-reports/A-1400/122026/DY40?tab=pengaduan&page=3',
        role: 'operator',
        from: 'incoming-reports',
        ticket: { status: 'baru', assigned_to: 99 },
        currentUserId: 10,
    });

    assert.equal(ctx.origin, 'incoming');
    assert.equal(ctx.activeMenuPath, '/dashboard/operator/incoming-reports');
    assert.equal(ctx.backLabel, 'Laporan Masuk');
    assert.equal(ctx.backHref, '/dashboard/operator/incoming-reports?tab=pengaduan&page=3');
});

test('resolves completed origin on completed-reports show route', () => {
    const ctx = resolveNavContext({
        url: '/dashboard/operator/completed-reports/A-1400/122026/DY40?page=2&per_page=15',
        role: 'operator',
        ticket: { status: 'selesai', assigned_to: 10 },
        currentUserId: 10,
    });

    assert.equal(ctx.origin, 'completed');
    assert.equal(ctx.activeMenuPath, '/dashboard/operator/completed-reports');
    assert.equal(ctx.backLabel, 'Laporan Selesai');
    assert.equal(ctx.backHref, '/dashboard/operator/completed-reports?page=2&per_page=15');
});

test('ignores invalid origin and falls back to my-reports for active PIC or incoming otherwise', () => {
    const ownActive = resolveNavContext({
        url: '/dashboard/operator/incoming-reports/A-1400/122026/DY40?origin=bogus',
        role: 'operator',
        from: null,
        ticket: { status: 'baru', assigned_to: 10 },
        currentUserId: 10,
    });
    assert.equal(ownActive.origin, 'my-reports');
    assert.equal(ownActive.activeMenuPath, '/dashboard/operator/my-reports');

    const otherActive = resolveNavContext({
        url: '/dashboard/operator/incoming-reports/A-1400/122026/DY40?origin=bogus',
        role: 'operator',
        from: null,
        ticket: { status: 'baru', assigned_to: 99 },
        currentUserId: 10,
    });
    assert.equal(otherActive.origin, 'incoming');
    assert.equal(otherActive.activeMenuPath, '/dashboard/operator/incoming-reports');

    const ownCompleted = resolveNavContext({
        url: '/dashboard/operator/incoming-reports/A-1400/122026/DY40',
        role: 'operator',
        from: null,
        ticket: { status: 'selesai', assigned_to: 10 },
        currentUserId: 10,
    });
    assert.equal(ownCompleted.origin, 'incoming');
});

test('admin never resolves to my-reports even with origin=my-reports', () => {
    const ctx = resolveNavContext({
        url: '/dashboard/admin/incoming-reports/A-1400/122026/DY40?origin=my-reports&page=2',
        role: 'admin',
        from: 'my-reports',
        ticket: { status: 'baru', assigned_to: 1 },
        currentUserId: 1,
    });

    assert.equal(ctx.origin, 'incoming');
    assert.equal(ctx.activeMenuPath, '/dashboard/admin/incoming-reports');
    assert.equal(ctx.backLabel, 'Laporan Masuk');
    assert.equal(ctx.backHref, '/dashboard/admin/incoming-reports?page=2');
});
