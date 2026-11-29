<?php

namespace App\Actions;

use App\Models\Ticket;
use App\Models\TicketAssignmentLog;
use App\Models\User;
use App\Notifications\LaporanNotification;
use App\Services\AuditLogger;
use App\Services\TicketCacheInvalidator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Membagi seluruh laporan aktif yang belum punya PIC ke operator terpilih
 * secara merata (round robin) dalam potongan kecil, tanpa memuat semua baris
 * ke memori.
 *
 * Aturan yang dipakai konsisten dengan penugasan normal:
 *  - Hanya operator individu aktif & tersedia (`User::assignable()`).
 *  - Tiket selesai dan tiket Input Data tidak ikut dibagi.
 *  - `assigned_at` diisi, riwayat masuk `ticket_assignment_logs`, satu audit
 *    log untuk keseluruhan aksi, dan satu notifikasi ringkasan per operator.
 *  - Mode penugasan tiket lama tidak diubah agar perilaku balas/klaim tetap.
 */
class RedistributeUnassignedReports
{
    public const CHUNK_SIZE = 500;

    private const LOG_NOTE = 'Dibagi massal oleh admin (laporan tanpa PIC).';

    public function __construct(private readonly TicketCacheInvalidator $cacheInvalidator) {}

    public function eligibleCount(): int
    {
        return Ticket::query()->eligibleForRedistribution()->count();
    }

    /**
     * @param  list<int|string>  $operatorIds  Urutan menentukan urutan giliran.
     * @param  callable(int, int):void|null  $onProgress  Dipanggil tiap chunk (processed, total).
     * @return array{total: int, assigned: int, per_operator: list<array{id: int, name: string, count: int}>}
     */
    public function handle(array $operatorIds, User $actor, ?callable $onProgress = null): array
    {
        $operators = $this->resolveOperators($operatorIds);

        if ($operators->isEmpty()) {
            throw new InvalidArgumentException('Tidak ada operator aktif dan tersedia yang dipilih.');
        }

        $orderedOperatorIds = $operators
            ->map(fn (User $operator): int => (int) $operator->id)
            ->all();

        $total = $this->eligibleCount();

        if ($total === 0) {
            return [
                'total' => 0,
                'assigned' => 0,
                'per_operator' => $this->perOperatorSummary($operators, []),
            ];
        }

        $counts = array_fill_keys($orderedOperatorIds, 0);
        $assigned = 0;
        $processed = 0;
        $position = 0;
        $operatorCount = count($orderedOperatorIds);
        $assignedAt = now();

        DB::transaction(function () use (
            $orderedOperatorIds,
            $operatorCount,
            $assignedAt,
            $actor,
            &$counts,
            &$assigned,
            &$processed,
            &$position,
            $total,
            $onProgress,
        ): void {
            Ticket::query()
                ->eligibleForRedistribution()
                ->select(['id'])
                ->chunkById(self::CHUNK_SIZE, function (Collection $tickets) use (
                    $orderedOperatorIds,
                    $operatorCount,
                    $assignedAt,
                    $actor,
                    &$counts,
                    &$assigned,
                    &$processed,
                    &$position,
                    $total,
                    $onProgress,
                ): void {
                    $groups = [];

                    foreach ($tickets as $ticket) {
                        $operatorId = $orderedOperatorIds[$position % $operatorCount];

                        $groups[$operatorId][] = (int) $ticket->id;

                        $position++;
                        $processed++;
                    }

                    foreach ($groups as $operatorId => $ticketIds) {
                        $assignedToOperator = $this->assignChunkToOperator(
                            (int) $operatorId,
                            $ticketIds,
                            $assignedAt,
                            (int) $actor->id,
                        );

                        $counts[$operatorId] = ($counts[$operatorId] ?? 0) + $assignedToOperator;
                        $assigned += $assignedToOperator;
                    }

                    if ($onProgress !== null) {
                        $onProgress($processed, $total);
                    }
                });
        });

        // Update massal memakai query builder sehingga observer tiket tidak
        // terpicu; cache daftar & dashboard harus dibersihkan manual.
        $this->cacheInvalidator->invalidateTicket();

        $this->notifyOperators($operators, $counts, $actor);

        $perOperator = $this->perOperatorSummary($operators, $counts);

        AuditLogger::log(
            eventType: 'ticket.assignment_bulk_redistributed',
            category: 'ticket',
            actor: $actor,
            meta: [
                'total_candidates' => $total,
                'assigned' => $assigned,
                'operator_ids' => $orderedOperatorIds,
                'per_operator' => $perOperator,
            ],
            severity: 'notice',
        );

        return [
            'total' => $total,
            'assigned' => $assigned,
            'per_operator' => $perOperator,
        ];
    }

    /**
     * @param  list<int|string>  $operatorIds
     * @return Collection<int, User>
     */
    private function resolveOperators(array $operatorIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $operatorIds)));

        if ($ids === []) {
            return new Collection;
        }

        $operators = User::query()
            ->assignable()
            ->whereIn('id', $ids)
            ->get(['id', 'name'])
            ->keyBy('id');

        return new Collection(
            array_values(array_filter(array_map(
                fn (int $id): ?User => $operators->get($id),
                $ids,
            )))
        );
    }

    /**
     * @param  list<int>  $ticketIds
     */
    private function assignChunkToOperator(int $operatorId, array $ticketIds, \DateTimeInterface $assignedAt, int $actorId): int
    {
        $affected = Ticket::query()
            ->whereIn('id', $ticketIds)
            ->whereNull('assigned_to')
            ->where('status', '!=', 'selesai')
            ->update([
                'assigned_to' => $operatorId,
                'assigned_at' => $assignedAt,
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            return 0;
        }

        // Guard anti race condition bisa menggugurkan sebagian baris (mis. PIC
        // baru saja diambil operator lain); riwayat hanya untuk baris yang
        // benar-benar menjadi milik operator ini.
        $storedIds = $affected === count($ticketIds)
            ? $ticketIds
            : Ticket::query()
                ->whereIn('id', $ticketIds)
                ->where('assigned_to', $operatorId)
                ->pluck('id')
                ->map(fn (int|string $id): int => (int) $id)
                ->all();

        if ($storedIds === []) {
            return 0;
        }

        $now = now();
        $rows = array_map(fn (int $ticketId): array => [
            'ticket_id' => $ticketId,
            'from_user_id' => null,
            'to_user_id' => $operatorId,
            'action' => TicketAssignmentLog::ACTION_REDISTRIBUTED,
            'performed_by' => $actorId,
            'note' => self::LOG_NOTE,
            'created_at' => $now,
            'updated_at' => $now,
        ], $storedIds);

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            TicketAssignmentLog::insert($chunk);
        }

        return $affected;
    }

    /**
     * @param  Collection<int, User>  $operators
     * @param  array<int, int>  $counts
     * @return list<array{id: int, name: string, count: int}>
     */
    private function perOperatorSummary(Collection $operators, array $counts): array
    {
        return $operators
            ->map(fn (User $operator): array => [
                'id' => (int) $operator->id,
                'name' => (string) $operator->name,
                'count' => (int) ($counts[$operator->id] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * Satu notifikasi ringkasan per operator (bukan satu per tiket) agar
     * pembagian puluhan ribu laporan tidak membanjiri antrean push.
     *
     * @param  Collection<int, User>  $operators
     * @param  array<int, int>  $counts
     */
    private function notifyOperators(Collection $operators, array $counts, User $actor): void
    {
        foreach ($operators as $operator) {
            $count = (int) ($counts[$operator->id] ?? 0);

            if ($count === 0) {
                continue;
            }

            $operator->notify(new LaporanNotification('penugasan_massal', [
                'id' => 0,
                'ticket_number' => null,
                'type' => 'penugasan_massal',
                'title' => 'Laporan baru dibagikan kepada Anda',
                'message' => "{$count} laporan tanpa PIC telah dibagikan kepada Anda.",
                'url' => '/dashboard/operator/my-reports',
                'actor_name' => $actor->name,
            ], [(int) $operator->id]));
        }
    }
}
