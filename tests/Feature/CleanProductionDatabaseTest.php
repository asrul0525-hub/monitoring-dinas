<?php

use App\Models\Check;
use App\Models\Instansi;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\CleanProductionSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Support\Facades\Hash;

it('CleanProductionSeeder membuat akun Super Admin tunggal dari config/radar.php tanpa akun .test dan tanpa data instansi contoh', function () {
    config()->set('radar.admin_email', 'admin@diskominfo.go.id');
    config()->set('radar.admin_password', 'SandiKuatRadarHSU#2026!');

    $this->seed(CleanProductionSeeder::class);

    $admin = User::where('email', 'admin@diskominfo.go.id')->first();

    expect($admin)->not->toBeNull()
        ->and(Hash::check('SandiKuatRadarHSU#2026!', $admin->password))->toBeTrue()
        ->and(User::where('email', 'admin@diskominfo.test')->exists())->toBeFalse()
        ->and(Setting::get('freshness_days'))->toBe(30)
        ->and(Setting::get('check_interval_hours'))->toBe(6)
        ->and(Instansi::count())->toBe(0)
        ->and(Check::count())->toBe(0);
});

it('CleanProductionSeeder tidak menimpa password akun admin yang sudah ada saat dijalankan ulang', function () {
    config()->set('radar.admin_email', 'admin@diskominfo.go.id');
    config()->set('radar.admin_password', 'SandiAwalKuat#2026!');

    $this->seed(CleanProductionSeeder::class);

    $admin = User::where('email', 'admin@diskominfo.go.id')->firstOrFail();
    $admin->update(['password' => 'SandiBaruSudahDigantiAdmin#99']);

    config()->set('radar.admin_password', 'SandiLainYangHarusnyaDiabaikan#88');
    $this->seed(CleanProductionSeeder::class);

    $admin->refresh();
    expect(Hash::check('SandiBaruSudahDigantiAdmin#99', $admin->password))->toBeTrue()
        ->and(Hash::check('SandiLainYangHarusnyaDiabaikan#88', $admin->password))->toBeFalse();
});

it('CleanProductionSeeder melempar RuntimeException di production jika ADMIN_PASSWORD kosong, lemah, atau kurang dari 14 karakter', function (mixed $badPassword) {
    $app = $this->app;
    $originalEnv = $app['env'];
    $app['env'] = 'production';

    config()->set('radar.admin_email', 'admin@diskominfo.go.id');
    config()->set('radar.admin_password', $badPassword);

    try {
        expect(fn () => app(CleanProductionSeeder::class)->run())
            ->toThrow(RuntimeException::class, 'ADMIN_PASSWORD');
    } finally {
        $app['env'] = $originalEnv;
    }
})->with([
    'kosong null' => [null],
    'kosong string' => [''],
    'terlalu pendek' => ['Pendek123!'],
    'password lemah' => ['password'],
    'password lemah 14 char' => ['12345678901234'],
]);

it('CleanProductionSeeder berhasil di production jika ADMIN_PASSWORD kuat (>= 14 karakter)', function () {
    $app = $this->app;
    $originalEnv = $app['env'];
    $app['env'] = 'production';

    config()->set('radar.admin_email', 'admin@diskominfo.go.id');
    config()->set('radar.admin_password', 'Prod-Radar-HSU-2026!@#');

    try {
        app(CleanProductionSeeder::class)->run();
    } finally {
        $app['env'] = $originalEnv;
    }

    $admin = User::where('email', 'admin@diskominfo.go.id')->first();
    expect($admin)->not->toBeNull()
        ->and(Hash::check('Prod-Radar-HSU-2026!@#', $admin->password))->toBeTrue();
});

it('SampleDataSeeder menolak berjalan di environment production dan tidak membuat data apa pun', function () {
    $app = $this->app;
    $originalEnv = $app['env'];
    $app['env'] = 'production';

    try {
        app(SampleDataSeeder::class)->run();
    } finally {
        $app['env'] = $originalEnv;
    }

    expect(User::count())->toBe(0)
        ->and(Instansi::count())->toBe(0)
        ->and(Check::count())->toBe(0);
});

it('DatabaseSeeder secara default menjalankan CleanProductionSeeder sehingga tabel instansi kosong bersih', function () {
    config()->set('radar.admin_password', null);

    $this->seed(DatabaseSeeder::class);

    $admin = User::where('email', 'admin@diskominfo.go.id')->first();

    expect(Instansi::count())->toBe(0)
        ->and(Check::count())->toBe(0)
        ->and($admin)->not->toBeNull()
        ->and(Hash::check('password', $admin->password))->toBeFalse();
});
