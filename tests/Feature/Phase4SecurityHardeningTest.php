<?php

use App\Enums\Status;
use App\Exports\ReportExport;
use App\Models\Check;
use App\Models\Instansi;
use App\Models\User;
use App\Monitoring\LiveMonitor;
use App\Monitoring\Parsers\HtmlMetaParser;
use App\Monitoring\Parsers\NextJsActionExtractor;
use App\Monitoring\StatusCalculator;
use App\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

it('ReportExport menyimpan payload formula Excel (=1+1, +CMD, -1, @SUM) sebagai DataType::TYPE_STRING dan InstansiRequest menolaknya', function () {
    $export = new ReportExport(collect([
        [
            'nama' => '=1+1',
            'kategori' => 'dinas',
            'url' => 'https://dinas.hsu.go.id',
            'uptimePct' => 100.0,
            'downtimeCount' => 0,
            'avgResponseMs' => 120,
            'daysSinceUpdate' => 1,
            'endStatus' => 'aktif',
        ],
    ]));

    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();

    foreach (['=1+1', '+2+2', '-3+3', '@SUM(A1:A2)', "\t=HYPERLINK(\"http://evil\")", "\r=1+1"] as $idx => $payload) {
        $cell = $sheet->getCell('A'.($idx + 1));
        $export->bindValue($cell, $payload);

        expect($cell->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($cell->getValue())->toBe(str_replace("\r", "\n", $payload));
    }

    // Validasi sisi input juga menolak nama berawalan karakter formula
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)
        ->post('/instansi', [
            'nama' => '=HYPERLINK("https://evil.tld","Klik")',
            'kategori' => 'dinas',
            'url' => 'https://valid-dinas.hsu.go.id',
        ])
        ->assertSessionHasErrors('nama');
});

it('ReportQuery SQL aggregation setara dengan StatusCalculator untuk 200 OK, 403 WAF, 2-strike toleransi, blacklist 200, dan check pra-periode', function () {
    $dari = CarbonImmutable::parse('2026-10-01T00:00:00Z');
    $sampai = CarbonImmutable::parse('2026-10-31T23:59:59Z');

    $instansi = Instansi::factory()->create([
        'nama' => 'Dinas Uji Kesetaraan',
        'kategori' => 'dinas',
        'status' => Status::TidakAktif,
    ]);

    // Check sebelum periode membawa content_date terakhir yang masih valid untuk daysSinceUpdate
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => CarbonImmutable::parse('2026-09-25T10:00:00Z'),
        'http_code' => 200,
        'response_ms' => 999,
        'content_date' => CarbonImmutable::parse('2026-09-21T00:00:00Z'),
        'status' => Status::Aktif,
        'error' => null,
    ]);

    // Dalam periode: 1x 200 OK (online), 1x 403 WAF (online), 1x 503 Toleransi 2-strike (online),
    // 1x 200 blacklist error (down), 1x 502 error (down) => 3/5 = 60.0% uptime, 2 down
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => CarbonImmutable::parse('2026-10-05T10:00:00Z'),
        'http_code' => 200,
        'response_ms' => 100,
        'content_date' => null,
        'status' => Status::Aktif,
        'error' => null,
    ]);
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => CarbonImmutable::parse('2026-10-10T10:00:00Z'),
        'http_code' => 403,
        'response_ms' => 200,
        'content_date' => null,
        'status' => Status::KurangAktif,
        'error' => 'Terproteksi WAF / CDN (HTTP 403)',
    ]);
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => CarbonImmutable::parse('2026-10-15T10:00:00Z'),
        'http_code' => 503,
        'response_ms' => 300,
        'content_date' => null,
        'status' => Status::Aktif,
        'error' => StatusCalculator::TOLERATED_TRANSIENT_PREFIX.' (HTTP 503)',
    ]);
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => CarbonImmutable::parse('2026-10-20T10:00:00Z'),
        'http_code' => 200,
        'response_ms' => 400,
        'content_date' => null,
        'status' => Status::TidakAktif,
        'error' => 'Situs Ditutup (This site has been closed)',
    ]);
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => CarbonImmutable::parse('2026-10-25T10:00:00Z'),
        'http_code' => 502,
        'response_ms' => null,
        'content_date' => null,
        'status' => Status::TidakAktif,
        'error' => 'HTTP 502',
    ]);

    $rows = ReportQuery::summarize([], $dari, $sampai, null);
    expect($rows)->toHaveCount(1);

    $row = $rows->first();
    // avgResponseMs = (100+200+300+400)/4 = 250 (mengabaikan null & check September 999ms)
    expect($row['uptimePct'])->toBe(60.0)
        ->and($row['downtimeCount'])->toBe(2)
        ->and($row['avgResponseMs'])->toBe(250)
        ->and($row['endStatus'])->toBe('tidak-aktif')
        ->and($row['daysSinceUpdate'])->toBe(40);
});

it('ReportFilterRequest menolak rentang tanggal melebihi 366 hari dan format tanggal tidak valid', function () {
    $user = User::factory()->viewer()->create();

    $this->actingAs($user)
        ->get('/laporan?dari=2024-01-01&sampai=2026-10-31')
        ->assertSessionHasErrors('sampai');

    $this->actingAs($user)
        ->get('/laporan?dari=01-10-2026&sampai=31-10-2026')
        ->assertSessionHasErrors(['dari', 'sampai']);
});

it('otorisasi berbasis peran (admin, operator, viewer) membatasi CRUD instansi, pengecekan, dan pengaturan', function () {
    Http::fake(['*' => Http::response('<html></html>', 200)]);

    $viewer = User::factory()->viewer()->create();
    $operator = User::factory()->operator()->create();
    $admin = User::factory()->admin()->create();
    $instansi = Instansi::factory()->create();

    // Default role di DB tanpa spesifikasi eksplisit adalah viewer (least privilege)
    $rawUser = User::query()->create([
        'name' => 'Pengguna Baru',
        'email' => 'viewer-default@diskominfo.go.id',
        'password' => 'SandiKuat#123456',
    ]);
    expect($rawUser->fresh()->role)->toBe(User::ROLE_VIEWER);

    // Viewer: hanya baca, dilarang ubah/hapus/cek/pengaturan
    $this->actingAs($viewer)->get('/instansi')->assertOk();
    $this->actingAs($viewer)->get('/laporan')->assertOk();
    $this->actingAs($viewer)->post('/instansi', [
        'nama' => 'Dinas Baru',
        'kategori' => 'dinas',
        'url' => 'https://baru.hsu.go.id',
    ])->assertForbidden();
    $this->actingAs($viewer)->put("/instansi/{$instansi->id}", [
        'nama' => 'Diubah Viewer',
        'kategori' => 'dinas',
        'url' => $instansi->url,
    ])->assertForbidden();
    $this->actingAs($viewer)->delete("/instansi/{$instansi->id}")->assertForbidden();
    $this->actingAs($viewer)->post("/instansi/{$instansi->id}/cek")->assertForbidden();
    $this->actingAs($viewer)->post('/cek-semua')->assertForbidden();
    $this->actingAs($viewer)->put('/pengaturan/monitor', ['freshness_days' => 14])->assertForbidden();

    // Operator: boleh menjalankan cek, dilarang CRUD instansi & ubah pengaturan
    $this->actingAs($operator)->post("/instansi/{$instansi->id}/cek")->assertRedirect();
    $this->actingAs($operator)->post('/instansi', [
        'nama' => 'Dinas Operator',
        'kategori' => 'dinas',
        'url' => 'https://operator.hsu.go.id',
    ])->assertForbidden();
    $this->actingAs($operator)->delete("/instansi/{$instansi->id}")->assertForbidden();
    $this->actingAs($operator)->put('/pengaturan/monitor', ['freshness_days' => 14])->assertForbidden();

    // Admin: diizinkan penuh
    $this->actingAs($admin)->put('/pengaturan/monitor', ['freshness_days' => 14])->assertRedirect();
    $this->actingAs($admin)->delete("/instansi/{$instansi->id}")->assertRedirect('/instansi');
});

it('HandleInertiaRequests tidak membocorkan data operasional ke tamu pada halaman login', function () {
    Instansi::factory()->count(3)->create(['status' => Status::TidakAktif, 'down_since' => now()->subHour()]);

    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.user', null)
            ->where('statusCounts', null)
            ->where('schedule', null)
            ->where('isSampleData', false)
            ->where('alerts.count', 0)
            ->has('quickSearchItems', 0)
        );
});

it('LoginRequest menerapkan rate limiter per akun (maks 20 percobaan lintas IP berbeda)', function () {
    $user = User::factory()->create(['email' => 'target@diskominfo.go.id']);

    for ($i = 1; $i <= 20; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'salah-terus',
            ])
            ->assertSessionHasErrors('email');
    }

    // Percobaan ke-21 dari IP baru tetap terkunci oleh accountKey()
    $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
        ->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('InstansiController::show menghitung check toleransi 2-strike sebagai online secara konsisten dengan ReportQuery', function () {
    $user = User::factory()->viewer()->create();
    $instansi = Instansi::factory()->create();

    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => now()->subDays(2),
        'http_code' => 200,
        'response_ms' => 150,
        'status' => Status::Aktif,
        'error' => null,
    ]);
    Check::factory()->create([
        'instansi_id' => $instansi->id,
        'checked_at' => now()->subDay(),
        'http_code' => 503,
        'response_ms' => 250,
        'status' => Status::Aktif,
        'error' => StatusCalculator::TOLERATED_TRANSIENT_PREFIX.' (HTTP 503)',
    ]);

    $this->actingAs($user)
        ->get("/instansi/{$instansi->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('uptime.d7', 100)
            ->where('uptime.d30', 100)
        );
});

it('HtmlMetaParser::resolveUrl, default verify_ssl, skip_tls_verify, dan NextJsActionExtractor opt-in bekerja sesuai hardening', function () {
    // resolveUrl: normalisasi skema huruf besar, jalur relatif direktori, tolak skema non-http
    expect(HtmlMetaParser::resolveUrl('HTTP://Example.com/feed', 'https://dinas.hsu.go.id'))
        ->toBe('http://Example.com/feed')
        ->and(HtmlMetaParser::resolveUrl('rss.xml', 'https://dinas.hsu.go.id/berita/detail.html'))
        ->toBe('https://dinas.hsu.go.id/berita/rss.xml')
        ->and(HtmlMetaParser::resolveUrl('data:text/html,<h1>x</h1>', 'https://dinas.hsu.go.id'))
        ->toBeNull()
        ->and(HtmlMetaParser::resolveUrl('file:///etc/passwd', 'https://dinas.hsu.go.id'))
        ->toBeNull()
        ->and(HtmlMetaParser::resolveUrl('javascript:alert(1)', 'https://dinas.hsu.go.id'))
        ->toBeNull();

    // Default verify_ssl = true, kecuali skip_tls_verify = true pada instansi
    expect(config('monitoring.verify_ssl'))->toBeTrue();
    $normal = Instansi::factory()->make(['skip_tls_verify' => false]);
    $skipped = Instansi::factory()->make(['skip_tls_verify' => true]);
    expect(LiveMonitor::shouldVerifySsl($normal))->toBeTrue()
        ->and(LiveMonitor::shouldVerifySsl($skipped))->toBeFalse();

    // NextJsActionExtractor opt-in: tidak mengeksekusi saat host belum terdaftar di config('monitoring.nextjs_actions')
    config()->set('monitoring.nextjs_actions', []);
    $nextHtml = '<script src="/_next/static/chunks/app.js"></script><script>self.__next_f.push([1,"x"])</script>';
    expect(NextJsActionExtractor::extractLatestDate($nextHtml, 'https://contoh-next.hsu.go.id'))->toBeNull();
});
