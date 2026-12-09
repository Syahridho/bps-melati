<?php

namespace App\Support;

class ImportClassificationSummary
{
    /**
     * Bangun struktur ringkasan & persentase sebaran klasifikasi untuk satu proses atau agregat.
     *
     * @return array{
     *     has_data: bool,
     *     fetched: int,
     *     classified_total: int,
     *     counts: array{
     *         pengaduan: int,
     *         aspirasi: int,
     *         permintaan_informasi: int,
     *         thread_replies: int,
     *         skipped: int
     *     },
     *     percentages_of_fetched: array{
     *         pengaduan: float|null,
     *         aspirasi: float|null,
     *         permintaan_informasi: float|null,
     *         thread_replies: float|null,
     *         skipped: float|null
     *     },
     *     percentages_of_classified: array{
     *         pengaduan: float|null,
     *         aspirasi: float|null,
     *         permintaan_informasi: float|null
     *     }
     * }
     */
    public static function build(
        int $fetched,
        int $pengaduan,
        int $aspirasi,
        int $permintaanInformasi,
        int $threadReplies,
        int $skipped,
        int $created = 0,
    ): array {
        $counts = [
            'pengaduan' => max(0, $pengaduan),
            'aspirasi' => max(0, $aspirasi),
            'permintaan_informasi' => max(0, $permintaanInformasi),
            'thread_replies' => max(0, $threadReplies),
            'skipped' => max(0, $skipped),
        ];

        $classifiedTotal = $counts['pengaduan'] + $counts['aspirasi'] + $counts['permintaan_informasi'];
        $componentSum = $classifiedTotal + $counts['thread_replies'] + $counts['skipped'];

        // Run lama yang belum punya snapshot (created > 0 tetapi semua counter klasifikasi 0)
        // ditandai has_data = false agar UI menampilkan "-" alih-alih angka 0 palsu.
        $isMissingLegacySnapshot = $fetched > 0 && $created > 0 && $classifiedTotal === 0 && $counts['thread_replies'] === 0;
        $hasData = $fetched > 0 && $componentSum > 0 && ! $isMissingLegacySnapshot;

        if (! $hasData) {
            return [
                'has_data' => false,
                'fetched' => max(0, $fetched),
                'classified_total' => $classifiedTotal,
                'counts' => $counts,
                'percentages_of_fetched' => [
                    'pengaduan' => null,
                    'aspirasi' => null,
                    'permintaan_informasi' => null,
                    'thread_replies' => null,
                    'skipped' => null,
                ],
                'percentages_of_classified' => [
                    'pengaduan' => null,
                    'aspirasi' => null,
                    'permintaan_informasi' => null,
                ],
            ];
        }

        if ($componentSum === $fetched) {
            $percentagesOfFetched = self::allocatePercentages($counts, $fetched);
        } else {
            $percentagesOfFetched = array_map(
                static fn (int $value): float => round(($value / $fetched) * 100, 1),
                $counts,
            );
        }

        $classifiedCounts = [
            'pengaduan' => $counts['pengaduan'],
            'aspirasi' => $counts['aspirasi'],
            'permintaan_informasi' => $counts['permintaan_informasi'],
        ];

        $percentagesOfClassified = $classifiedTotal > 0
            ? self::allocatePercentages($classifiedCounts, $classifiedTotal)
            : [
                'pengaduan' => null,
                'aspirasi' => null,
                'permintaan_informasi' => null,
            ];

        return [
            'has_data' => true,
            'fetched' => $fetched,
            'classified_total' => $classifiedTotal,
            'counts' => $counts,
            'percentages_of_fetched' => $percentagesOfFetched,
            'percentages_of_classified' => $percentagesOfClassified,
        ];
    }

    /**
     * Metode Largest Remainder (Hamilton) dengan presisi 0,1% sehingga total
     * persentase selalu tepat 100,0% saat penyebut > 0.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, int>  $counts
     * @return array<TKey, float>
     */
    private static function allocatePercentages(array $counts, int $total): array
    {
        if ($total <= 0) {
            return array_map(static fn (): float => 0.0, $counts);
        }

        $targetTenths = 1000;
        $tenths = [];
        $remainders = [];
        $allocated = 0;

        foreach ($counts as $key => $count) {
            $exact = ($count * $targetTenths) / $total;
            $floored = (int) floor($exact);
            $tenths[$key] = $floored;
            $remainders[$key] = $exact - $floored;
            $allocated += $floored;
        }

        $remaining = $targetTenths - $allocated;
        if ($remaining > 0) {
            arsort($remainders, SORT_NUMERIC);
            foreach (array_keys($remainders) as $key) {
                if ($remaining <= 0) {
                    break;
                }
                if ($counts[$key] <= 0) {
                    continue;
                }
                $tenths[$key]++;
                $remaining--;
            }
        }

        $result = [];
        foreach ($tenths as $key => $value) {
            $result[$key] = round($value / 10, 1);
        }

        return $result;
    }
}
