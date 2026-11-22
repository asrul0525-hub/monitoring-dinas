<?php

namespace App\Reports;

use App\Enums\Status;
use App\Models\Check;
use App\Models\Instansi;
use App\Monitoring\StatusCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ReportQuery
{
    /**
     * @param  array<int, int>  $instansiIds
     * @return Collection<int, array{
     *     instansiId: int,
     *     nama: string,
     *     kategori: string,
     *     url: string,
     *     uptimePct: ?float,
     *     downtimeCount: int,
     *     avgResponseMs: ?int,
     *     daysSinceUpdate: ?int,
     *     endStatus: ?string
     * }>
     */
    public static function summarize(
        array $instansiIds,
        CarbonInterface $dari,
        CarbonInterface $sampai,
        ?Status $status,
        ?string $kategori = null,
    ): Collection {
        $latest = static fn (string $column) => Check::query()
            ->select($column)
            ->whereColumn('instansi_id', 'instansi.id')
            ->where('checked_at', '<=', $sampai)
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->limit(1);

        $query = Instansi::query()
            ->select('instansi.*')
            ->addSelect([
                'end_status' => $latest('status'),
                'last_content_date' => $latest('content_date')->whereNotNull('content_date'),
            ])
            ->orderBy('nama');

        if ($instansiIds !== []) {
            $query->whereIn('id', $instansiIds);
        }

        if ($kategori !== null && in_array($kategori, Instansi::KATEGORI_KEYS, true)) {
            $query->where('kategori', $kategori);
        }

        $instansis = $query->get();

        if ($instansis->isEmpty()) {
            return collect();
        }

        $ids = $instansis->pluck('id')->all();
        $prefix = StatusCalculator::TOLERATED_TRANSIENT_PREFIX.'%';
        $onlineExpr = 'CASE WHEN error LIKE ? THEN 1 WHEN http_code = 200 AND error IS NULL THEN 1 WHEN http_code = 403 THEN 1 ELSE 0 END';

        $stats = Check::query()
            ->selectRaw("instansi_id, COUNT(*) AS total, SUM({$onlineExpr}) AS ok, AVG(response_ms) AS avg_ms", [$prefix])
            ->whereIn('instansi_id', $ids)
            ->whereBetween('checked_at', [$dari, $sampai])
            ->groupBy('instansi_id')
            ->get()
            ->keyBy('instansi_id');

        $tz = (string) config('app.timezone', 'UTC');
        $sampaiStartOfDay = CarbonImmutable::instance($sampai)->startOfDay();

        $rows = $instansis->map(function (Instansi $instansi) use ($stats, $sampaiStartOfDay, $tz): array {
            $stat = $stats->get($instansi->id);
            $total = (int) ($stat->total ?? 0);
            $ok = (int) ($stat->ok ?? 0);

            $uptimePct = $total > 0 ? round(($ok / $total) * 100, 1) : null;
            $downtimeCount = $total - $ok;
            $avgResponseMs = ($stat !== null && $stat->avg_ms !== null)
                ? (int) round((float) $stat->avg_ms)
                : null;

            $rawContentDate = $instansi->getAttribute('last_content_date');
            $contentDate = is_string($rawContentDate) && $rawContentDate !== ''
                ? CarbonImmutable::parse($rawContentDate, $tz)
                : null;

            $daysSinceUpdate = $contentDate !== null
                ? (int) max(0, $contentDate->startOfDay()->diffInDays($sampaiStartOfDay))
                : null;

            $rawEndStatus = $instansi->getAttribute('end_status');
            $endStatus = is_string($rawEndStatus) && $rawEndStatus !== '' ? $rawEndStatus : null;

            return [
                'instansiId' => $instansi->id,
                'nama' => $instansi->nama,
                'kategori' => $instansi->kategori ?: 'dinas',
                'url' => $instansi->url,
                'uptimePct' => $uptimePct,
                'downtimeCount' => $downtimeCount,
                'avgResponseMs' => $avgResponseMs,
                'daysSinceUpdate' => $daysSinceUpdate,
                'endStatus' => $endStatus,
            ];
        });

        if ($status !== null) {
            $rows = $rows->filter(fn (array $row) => $row['endStatus'] === $status->value)->values();
        }

        return $rows->values();
    }
}
