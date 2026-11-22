<?php

namespace Tests;

use App\Monitoring\Security\OutboundUrlGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Resolver DNS deterministik untuk test offline agar domain simulasi (.go.id / .hsu.test)
        // dapat diuji tanpa akses internet, sementara IP literal & localhost tetap divalidasi ketat.
        OutboundUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        OutboundUrlGuard::resetResolver();

        parent::tearDown();
    }
}
