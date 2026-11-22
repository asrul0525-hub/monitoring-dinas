<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

class CleanProductionSeeder extends Seeder
{
    private const WEAK_PASSWORDS = [
        'password',
        'password123',
        'password123456',
        'admin',
        'admin123',
        'admin123456789',
        'secret',
        '12345678',
        '12345678901234',
        'qwertyuiopasdf',
    ];

    public function run(): void
    {
        $email = trim((string) config('radar.admin_email', 'admin@diskominfo.go.id'));
        $configuredPassword = config('radar.admin_password');
        $passwordStr = is_string($configuredPassword) ? trim($configuredPassword) : '';

        $isWeak = $passwordStr === ''
            || strlen($passwordStr) < 14
            || in_array(strtolower($passwordStr), self::WEAK_PASSWORDS, true);

        if (app()->isProduction() && $isWeak) {
            throw new RuntimeException(
                'ADMIN_PASSWORD wajib di-set (minimal 14 karakter dan tidak lemah) sebelum menjalankan CleanProductionSeeder di environment production.'
            );
        }

        $plainPassword = $passwordStr !== '' ? $passwordStr : Str::password(20);

        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Admin Diskominfo HSU',
                'role' => User::ROLE_ADMIN,
                'password' => $plainPassword,
                'email_verified_at' => now(),
                'alerts_seen_at' => now(),
            ]
        );

        if ($user->wasRecentlyCreated && $passwordStr === '') {
            $this->command?->warn("Password admin awal untuk {$email} (segera ganti): {$plainPassword}");
        }

        Setting::put('freshness_days', 30);
        Setting::put('check_interval_hours', 6);
    }
}
