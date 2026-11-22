<?php

namespace App\Http\Middleware;

use App\Enums\Status;
use App\Models\Instansi;
use App\Models\User;
use App\Monitoring\FakeMonitor;
use App\Monitoring\Monitor;
use App\Monitoring\MonitoringSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                ] : null,
            ],
            'schedule' => fn () => $user ? $this->schedulePayload() : null,
            'alerts' => fn () => $user ? $this->alertsPayload($user) : ['count' => 0, 'items' => []],
            'isSampleData' => fn () => $user !== null
                && app()->bound(Monitor::class)
                && app(Monitor::class) instanceof FakeMonitor,
            'statusCounts' => fn () => $user ? $this->statusCountsPayload() : null,
            'quickSearchItems' => fn () => $user ? $this->quickSearchPayload() : [],
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
            ],
        ];
    }

    /**
     * @return array{lastCheckAt: ?string, nextCheckAt: string, intervalHours: int, schedulerActive: bool}
     */
    private function schedulePayload(): array
    {
        $lastCheckAt = null;
        $latestChecked = Instansi::query()->max('last_checked_at');
        if ($latestChecked) {
            $lastCheckAt = CarbonImmutable::parse($latestChecked)->toIso8601String();
        }

        $intervalHours = MonitoringSchedule::configuredIntervalHours();

        return [
            'lastCheckAt' => $lastCheckAt,
            'nextCheckAt' => MonitoringSchedule::nextRunAt($intervalHours)->toIso8601String(),
            'intervalHours' => $intervalHours,
            'schedulerActive' => MonitoringSchedule::isSchedulerActive(),
        ];
    }

    /**
     * @return array{aktif: int, kurang-aktif: int, tidak-aktif: int, menunggu: int}
     */
    private function statusCountsPayload(): array
    {
        $grouped = Instansi::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'aktif' => (int) ($grouped[Status::Aktif->value] ?? 0),
            'kurang-aktif' => (int) ($grouped[Status::KurangAktif->value] ?? 0),
            'tidak-aktif' => (int) ($grouped[Status::TidakAktif->value] ?? 0),
            'menunggu' => (int) ($grouped[''] ?? $grouped[null] ?? Instansi::whereNull('status')->count()),
        ];
    }

    /**
     * @return array{count: int, items: array<int, array{id: int, nama: string, downSince: ?string}>}
     */
    private function alertsPayload(User $user): array
    {
        $alertsQuery = Instansi::query()
            ->where('status', Status::TidakAktif)
            ->whereNotNull('down_since');

        if ($user->alerts_seen_at !== null) {
            $alertsQuery->where('down_since', '>', $user->alerts_seen_at);
        }

        $items = $alertsQuery
            ->orderByDesc('down_since')
            ->get(['id', 'nama', 'down_since'])
            ->map(fn (Instansi $i) => [
                'id' => (int) $i->id,
                'nama' => $i->nama,
                'downSince' => $i->down_since?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @return array<int, array{id: int, nama: string, url: string, kategori: string, status: ?string}>
     */
    private function quickSearchPayload(): array
    {
        return Instansi::query()
            ->orderBy('nama')
            ->get(['id', 'nama', 'url', 'kategori', 'status'])
            ->map(fn (Instansi $i) => [
                'id' => (int) $i->id,
                'nama' => $i->nama,
                'url' => $i->url,
                'kategori' => is_string($i->kategori) && $i->kategori !== '' ? $i->kategori : 'dinas',
                'status' => $i->status?->value,
            ])
            ->values()
            ->all();
    }
}
