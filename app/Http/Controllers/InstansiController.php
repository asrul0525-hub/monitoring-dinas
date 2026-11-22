<?php

namespace App\Http\Controllers;

use App\Enums\Status;
use App\Http\Requests\InstansiRequest;
use App\Models\Check;
use App\Models\Instansi;
use App\Monitoring\StatusCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InstansiController extends Controller
{
    public function index(Request $request): Response
    {
        $rawStatus = (string) $request->query('status', '');
        $statusEnum = Status::tryFrom($rawStatus);
        $isAttentionFilter = $rawStatus === 'perlu-perhatian';
        $statusFilter = $isAttentionFilter ? 'perlu-perhatian' : $statusEnum?->value;

        $rawKategori = (string) $request->query('kategori', '');
        $kategori = in_array($rawKategori, Instansi::KATEGORI_KEYS, true)
            ? $rawKategori
            : null;
        $q = trim((string) $request->query('q', ''));

        $query = Instansi::query();

        if ($isAttentionFilter) {
            $query->whereIn('status', [
                Status::TidakAktif->value,
                Status::KurangAktif->value,
            ])->orderByRaw("CASE WHEN status = 'tidak-aktif' THEN 0 ELSE 1 END ASC");
        } elseif ($statusEnum !== null) {
            $query->where('status', $statusEnum->value);
        }

        if ($kategori !== null) {
            $query->where('kategori', $kategori);
        }

        $query->orderBy('nama');

        $allRows = (clone $query)
            ->get()
            ->map(fn (Instansi $i) => $i->toRow())
            ->values();

        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('nama', 'like', "%{$q}%")
                    ->orWhere('url', 'like', "%{$q}%");
            });
        }

        $paginator = $query
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Instansi $i) => $i->toRow());

        return Inertia::render('Instansi/Index', [
            'rows' => $paginator,
            'allRows' => $allRows,
            'filters' => [
                'status' => $statusFilter,
                'kategori' => $kategori,
                'q' => $q,
            ],
            'openTambah' => $request->boolean('tambah'),
        ]);
    }

    public function store(InstansiRequest $request): RedirectResponse
    {
        Instansi::query()->create([
            'nama' => $request->validated('nama'),
            'kategori' => $request->validated('kategori'),
            'url' => $request->validated('url'),
            'feed_url' => $request->validated('feed_url'),
            'skip_tls_verify' => (bool) $request->validated('skip_tls_verify', false),
            'status' => null,
        ]);

        return redirect()->route('instansi.index')->with('status', 'Instansi berhasil ditambahkan.');
    }

    public function update(InstansiRequest $request, Instansi $instansi): RedirectResponse
    {
        $payload = [
            'nama' => $request->validated('nama'),
            'kategori' => $request->validated('kategori'),
            'url' => $request->validated('url'),
            'feed_url' => $request->validated('feed_url'),
        ];

        if ($request->has('skip_tls_verify')) {
            $payload['skip_tls_verify'] = (bool) $request->validated('skip_tls_verify');
        }

        $instansi->update($payload);

        return redirect()->route('instansi.index')->with('status', 'Data instansi berhasil diperbarui.');
    }

    public function destroy(Instansi $instansi): RedirectResponse
    {
        $instansi->delete();

        return redirect()->route('instansi.index')->with('status', 'Instansi beserta riwayatnya telah dihapus.');
    }

    public function show(Instansi $instansi): Response
    {
        $now = CarbonImmutable::now();

        [$uptime7, $uptime30] = $this->calculateUptimeWindow($instansi->id, $now);

        $startDay = $now->subDays(29)->startOfDay();
        $dailyChecks = Check::query()
            ->where('instansi_id', $instansi->id)
            ->where('checked_at', '>=', $startDay)
            ->whereNotNull('response_ms')
            ->get(['checked_at', 'response_ms'])
            ->groupBy(fn (Check $c) => $c->checked_at->format('Y-m-d'));

        $series = [];
        for ($i = 0; $i < 30; $i++) {
            $dayKey = $startDay->addDays($i)->format('Y-m-d');
            $dayRows = $dailyChecks->get($dayKey);
            $series[] = [
                'date' => $dayKey,
                'avgMs' => $dayRows && $dayRows->isNotEmpty()
                    ? (int) round((float) $dayRows->avg('response_ms'))
                    : null,
            ];
        }

        $checksPaginator = $instansi->checks()
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Check $c) => [
                'id' => (int) $c->id,
                'checkedAt' => $c->checked_at->toIso8601String(),
                'httpCode' => $c->http_code,
                'responseMs' => $c->response_ms,
                'contentDate' => $c->content_date?->toIso8601String(),
                'contentSource' => $c->content_source?->value,
                'status' => $c->status->value,
                'error' => $c->error,
            ]);

        $latestCheckError = $instansi->checks()
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->value('error');

        return Inertia::render('Instansi/Show', [
            'instansi' => $instansi->toRow(),
            'latestCheckError' => $latestCheckError,
            'uptime' => [
                'd7' => $uptime7,
                'd30' => $uptime30,
            ],
            'series' => $series,
            'checks' => $checksPaginator,
        ]);
    }

    /**
     * Agregasi tunggal uptime 7 dan 30 hari yang konsisten dengan StatusCalculator::isCheckOnline() dan ReportQuery.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private function calculateUptimeWindow(int $instansiId, CarbonImmutable $now): array
    {
        $since7 = $now->subDays(7);
        $since30 = $now->subDays(30);
        $prefix = StatusCalculator::TOLERATED_TRANSIENT_PREFIX.'%';
        $onlineExpr = 'CASE WHEN error LIKE ? THEN 1 WHEN http_code = 200 AND error IS NULL THEN 1 WHEN http_code = 403 THEN 1 ELSE 0 END';

        $stats = Check::query()
            ->where('instansi_id', $instansiId)
            ->where('checked_at', '>=', $since30)
            ->selectRaw(
                "COUNT(*) AS t30, SUM({$onlineExpr}) AS ok30, ".
                'SUM(CASE WHEN checked_at >= ? THEN 1 ELSE 0 END) AS t7, '.
                "SUM(CASE WHEN checked_at >= ? THEN {$onlineExpr} ELSE 0 END) AS ok7",
                [$prefix, $since7, $since7, $prefix]
            )
            ->first();

        $pct = static fn (mixed $ok, mixed $total): ?float => (int) $total > 0
            ? round(((int) $ok / (int) $total) * 100, 1)
            : null;

        return [
            $pct($stats?->ok7, $stats?->t7),
            $pct($stats?->ok30, $stats?->t30),
        ];
    }
}
