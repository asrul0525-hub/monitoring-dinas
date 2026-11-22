<?php

use App\Enums\Status;
use App\Jobs\RunAllChecksJob;
use App\Models\Check;
use App\Models\Instansi;
use App\Models\User;
use App\Monitoring\BatchMonitorRunner;
use App\Monitoring\LiveMonitor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('POST /cek-semua dibatasi rate limiter global 1x per 10 menit sehingga klik berulang ditolak dengan 429', function () {
    Http::fake([
        '*' => Http::response(
            '<html><head><meta property="article:published_time" content="'.now()->subDay()->toIso8601String().'"></head></html>',
            200
        ),
    ]);

    $user = User::factory()->create();
    Instansi::factory()->create(['status' => null, 'last_checked_at' => null]);

    $this->actingAs($user)->from('/')->post('/cek-semua')->assertRedirect('/');
    $this->actingAs($user)->from('/')->post('/cek-semua')->assertTooManyRequests();
});

it('POST /cek-semua men-dispatch RunAllChecksJob ke antrean ketika driver queue bukan sync', function () {
    Bus::fake();
    config()->set('queue.default', 'database');

    $user = User::factory()->create();

    $this->actingAs($user)
        ->from('/')
        ->post('/cek-semua')
        ->assertRedirect('/');

    Bus::assertDispatched(RunAllChecksJob::class);
});

it('BatchMonitorRunner::runAll menghormati mutex radar:run-all sehingga tidak menjalankan dua batch secara bersamaan', function () {
    Http::fake([
        '*' => Http::response('<html></html>', 200),
    ]);

    Instansi::factory()->count(2)->create(['status' => null]);

    $lock = Cache::lock('radar:run-all', 3600);
    expect($lock->get())->toBeTrue();

    try {
        $checked = app(BatchMonitorRunner::class)->runAll(async: false);
        expect($checked)->toBe(0)
            ->and(Check::count())->toBe(0);
    } finally {
        $lock->release();
    }

    $checkedAfterRelease = app(BatchMonitorRunner::class)->runAll(async: false);
    expect($checkedAfterRelease)->toBe(2)
        ->and(Check::count())->toBe(2);
});

it('POST /instansi/{id}/cek menghormati mutex per instansi dan rate limiter cek-satuan', function () {
    Http::fake([
        '*' => Http::response('<html></html>', 200),
    ]);

    $user = User::factory()->create();
    $instansi = Instansi::factory()->create(['status' => null]);

    // Saat lock dipegang, pengecekan tidak mengeksekusi check baru
    $lock = Cache::lock("radar:check:{$instansi->id}", 120);
    expect($lock->get())->toBeTrue();
    try {
        $this->actingAs($user)
            ->from('/instansi')
            ->post("/instansi/{$instansi->id}/cek")
            ->assertRedirect('/instansi')
            ->assertSessionHas('status', "Pengecekan {$instansi->nama} sedang berjalan.");

        expect(Check::count())->toBe(0);
    } finally {
        $lock->release();
    }

    // Request ke-2 masih dalam batas 2/menit per instansi
    $this->actingAs($user)
        ->from('/instansi')
        ->post("/instansi/{$instansi->id}/cek")
        ->assertRedirect('/instansi');

    expect(Check::count())->toBe(1);

    // Request ke-3 dalam 1 menit ditolak 429 oleh throttle:cek-satuan
    $this->actingAs($user)
        ->from('/instansi')
        ->post("/instansi/{$instansi->id}/cek")
        ->assertTooManyRequests();
});

it('BatchMonitorRunner tetap aman dan menyelesaikan instansi lain apabila salah satu instansi dihapus saat batch berjalan', function () {
    $first = Instansi::factory()->create([
        'url' => 'https://pertama.hsu.go.id',
        'feed_url' => null,
        'status' => null,
    ]);
    $deletedMidBatch = Instansi::factory()->create([
        'url' => 'https://dihapus.hsu.go.id',
        'feed_url' => null,
        'status' => null,
    ]);
    $third = Instansi::factory()->create([
        'url' => 'https://ketiga.hsu.go.id',
        'feed_url' => null,
        'status' => null,
    ]);

    Http::fake([
        'https://pertama.hsu.go.id' => function () use ($deletedMidBatch) {
            // Simulasikan admin menghapus instansi ke-2 tepat ketika batch sedang berlangsung
            Instansi::whereKey($deletedMidBatch->id)->delete();

            return Http::response(
                '<html><head><meta property="article:published_time" content="'.now()->subDay()->toIso8601String().'"></head></html>',
                200
            );
        },
        'https://dihapus.hsu.go.id' => Http::response('<html></html>', 200),
        'https://ketiga.hsu.go.id' => Http::response(
            '<html><head><meta property="article:published_time" content="'.now()->subDay()->toIso8601String().'"></head></html>',
            200
        ),
    ]);

    app(BatchMonitorRunner::class)->runAll(async: false);

    expect($first->fresh()->status)->toBe(Status::Aktif)
        ->and(Instansi::find($deletedMidBatch->id))->toBeNull()
        ->and($third->fresh()->status)->toBe(Status::Aktif)
        ->and(Check::where('instansi_id', $deletedMidBatch->id)->count())->toBe(0)
        ->and(Check::count())->toBe(2);
});

it('LiveMonitor::recordCheckResult menerapkan compare-and-set feed_url dan melempar ModelNotFoundException jika instansi terhapus', function () {
    $instansi = Instansi::factory()->create([
        'url' => 'https://cas-feed.hsu.go.id',
        'feed_url' => 'https://cas-feed.hsu.go.id/feed-lama/',
        'status' => null,
    ]);

    Http::fake([
        'https://cas-feed.hsu.go.id/feed-baru-auto/' => Http::response(
            '<rss><channel><item><pubDate>'.now()->subDay()->toRfc2822String().'</pubDate></item></channel></rss>',
            200
        ),
    ]);

    // Admin mengubah feed_url langsung di DB setelah $instansi di-load sebagai snapshot lama
    Instansi::whereKey($instansi->id)->update(['feed_url' => 'https://cas-feed.hsu.go.id/feed-admin-manual/']);

    app(LiveMonitor::class)->recordCheckResult(
        $instansi,
        200,
        120,
        '<html><head><link rel="alternate" type="application/rss+xml" href="/feed-baru-auto/" /></head></html>',
        [],
        null,
        null
    );

    expect($instansi->fresh()->feed_url)->toBe('https://cas-feed.hsu.go.id/feed-admin-manual/');

    $deletedSnapshot = clone $instansi;
    $instansi->delete();

    expect(fn () => app(LiveMonitor::class)->recordCheckResult(
        $deletedSnapshot,
        200,
        100,
        '<html></html>',
        [],
        null,
        null
    ))->toThrow(ModelNotFoundException::class);
});
