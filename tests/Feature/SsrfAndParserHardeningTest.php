<?php

use App\Enums\Status;
use App\Models\Instansi;
use App\Models\User;
use App\Monitoring\BatchMonitorRunner;
use App\Monitoring\LiveMonitor;
use App\Monitoring\Parsers\FeedParser;
use App\Monitoring\Parsers\HtmlMetaParser;
use App\Monitoring\Security\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

it('InstansiRequest menolak pendaftaran URL internal, loopback, dan metadata cloud', function (string $maliciousUrl) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/instansi', [
            'nama' => 'Uji SSRF',
            'kategori' => 'dinas',
            'url' => $maliciousUrl,
        ])
        ->assertSessionHasErrors('url');
})->with([
    'loopback' => ['http://127.0.0.1:8080'],
    'metadata' => ['http://169.254.169.254/latest/meta-data/'],
    'private lan' => ['http://10.0.0.5'],
    'ipv4 mapped' => ['http://[::ffff:127.0.0.1]'],
    'disallowed port' => ['http://93.184.216.34:6379'],
]);

it('LiveMonitor memblokir redirect HTTP 302 menuju alamat internal (SSRF via redirect)', function () {
    Http::fake([
        'https://situs-terkompromi.hsu.go.id' => Http::response('', 302, [
            'Location' => 'http://169.254.169.254/latest/meta-data/',
        ]),
        'http://169.254.169.254/*' => Http::response('SECRET-METADATA', 200),
    ]);

    $instansi = Instansi::factory()->create([
        'url' => 'https://situs-terkompromi.hsu.go.id',
        'feed_url' => null,
        'status' => null,
    ]);

    $check = app(LiveMonitor::class)->check($instansi);

    expect($check->status)->toBe(Status::TidakAktif)
        ->and($check->error)->toContain('Diblokir kebijakan keamanan');

    Http::assertNotSent(fn ($req) => str_contains($req->url(), '169.254.169.254'));
});

it('LiveMonitor menolak respons body yang melebihi batas 3 MB (anti-OOM)', function () {
    $oversizedBody = str_repeat('A', OutboundUrlGuard::MAX_BODY_BYTES + 1024);

    Http::fake([
        'https://bom-memori.hsu.go.id' => Http::response($oversizedBody, 200),
    ]);

    $instansi = Instansi::factory()->create([
        'url' => 'https://bom-memori.hsu.go.id',
        'feed_url' => null,
        'status' => null,
    ]);

    $check = app(LiveMonitor::class)->check($instansi);

    expect($check->status)->toBe(Status::TidakAktif)
        ->and($check->error)->toContain('Diblokir kebijakan keamanan')
        ->and($check->error)->toContain('batas ukuran');
});

it('LiveMonitor mengabaikan link RSS lintas domain saat auto-discovery sehingga tidak terjadi feed_url poisoning', function () {
    Http::fake([
        'https://dinas-target.hsu.go.id' => Http::response(
            '<html><head><link rel="alternate" type="application/rss+xml" href="https://evil.attacker.tld/feed.xml" /></head><body>Defaced</body></html>',
            200
        ),
        'https://evil.attacker.tld/feed.xml' => Http::response(
            '<rss><channel><item><pubDate>'.now()->toRfc2822String().'</pubDate></item></channel></rss>',
            200
        ),
    ]);

    $instansi = Instansi::factory()->create([
        'url' => 'https://dinas-target.hsu.go.id',
        'feed_url' => 'https://dinas-target.hsu.go.id/feed/',
        'status' => null,
    ]);

    app(LiveMonitor::class)->check($instansi);

    $instansi->refresh();
    expect($instansi->feed_url)->toBe('https://dinas-target.hsu.go.id/feed/');
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'evil.attacker.tld'));
});

it('LiveMonitor menormalisasi pesan exception jaringan tanpa membocorkan IP atau port internal', function () {
    $monitor = app(LiveMonitor::class);

    $refused = $monitor->formatExceptionMessage(
        new ConnectionException('cURL error 7: Failed to connect to 10.10.1.5 port 22 after 12 ms: Connection refused')
    );
    $other = $monitor->formatExceptionMessage(
        new RuntimeException('Received HTTP/0.9 from 192.168.100.4:6379')
    );

    expect($refused)->toBe('Koneksi ditolak server')
        ->and($refused)->not->toContain('10.10.1.5')
        ->and($refused)->not->toContain('22')
        ->and($other)->toBe('Koneksi jaringan gagal')
        ->and($other)->not->toContain('192.168.100.4');
});

it('BatchMonitorRunner tetap menyelesaikan instansi lain saat satu instansi diblokir SSRF guard atau melebihi 3 MB', function () {
    $oversizedBody = str_repeat('X', OutboundUrlGuard::MAX_BODY_BYTES + 2048);

    Http::fake([
        'https://sehat.hsu.go.id' => Http::response(
            '<html><head><meta property="article:published_time" content="'.now()->subDay()->toIso8601String().'"></head></html>',
            200
        ),
        'https://bom.hsu.go.id' => Http::response($oversizedBody, 200),
    ]);

    $internal = Instansi::factory()->create(['url' => 'http://127.0.0.1:8080', 'feed_url' => null, 'status' => null]);
    $bom = Instansi::factory()->create(['url' => 'https://bom.hsu.go.id', 'feed_url' => null, 'status' => null]);
    $sehat = Instansi::factory()->create(['url' => 'https://sehat.hsu.go.id', 'feed_url' => null, 'status' => null]);

    $count = app(BatchMonitorRunner::class)->runAll(async: false);

    expect($count)->toBe(3)
        ->and($internal->fresh()->status)->toBe(Status::TidakAktif)
        ->and($bom->fresh()->status)->toBe(Status::TidakAktif)
        ->and($sehat->fresh()->status)->toBe(Status::Aktif);
});

it('HtmlMetaParser dan FeedParser membatasi input besar dan deduplikasi tanggal sehingga tetap cepat', function () {
    $bigHtml = str_repeat('<p>Berita 5 November 2026 di HSU</p>', 70_000); // > 2 MB
    $start = hrtime(true);
    $parsedHtml = HtmlMetaParser::parse($bigHtml);
    $htmlMs = (hrtime(true) - $start) / 1_000_000;

    $bigFeed = '<rss><channel>'.str_repeat('<item><pubDate>Thu, 05 Nov 2026 08:00:00 +0800</pubDate></item>', 40_000).'</channel></rss>';
    $startFeed = hrtime(true);
    $parsedFeed = FeedParser::parse($bigFeed);
    $feedMs = (hrtime(true) - $startFeed) / 1_000_000;

    expect($parsedHtml?->format('Y-m-d'))->toBe('2026-11-05')
        ->and($parsedFeed?->format('Y-m-d'))->toBe('2026-11-05')
        ->and($htmlMs)->toBeLessThan(1500)
        ->and($feedMs)->toBeLessThan(1500);
});
