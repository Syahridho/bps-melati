import { useEcho } from '@laravel/echo-react';

/**
 * Berlangganan kanal privat `duty.schedule` dan memicu reload parsial saat
 * jadwal, cuti, atau hari libur berubah. Hanya dipasang untuk admin/operator.
 */
export function useDutyRealtimeSubscriber(onChanged: () => void): void {
    useEcho('duty.schedule', '.duty.schedule.changed', () => {
        onChanged();
    });
}
