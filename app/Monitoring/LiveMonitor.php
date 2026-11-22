<?php

namespace App\Monitoring;

use App\Enums\ContentSource;
use App\Enums\Status;
use App\Models\Check;
use App\Models\Instansi;
use App\Models\Setting;
use App\Monitoring\Inspectors\BlacklistKeywordInspector;
use App\Monitoring\Parsers\ContentFreshnessParser;
use App\Monitoring\Parsers\HtmlMetaParser;
use App\Monitoring\Parsers\NextJsActionExtractor;
use App\Monitoring\Security\OutboundUrlGuard;
use App\Monitoring\Security\UnsafeUrlException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LiveMonitor implements Monitor
{
    private const TRANSIENT_HTTP_CODES = [
        408, // Request Timeout
        429, // Too Many Requests
        500, // Internal Server Error
        502, // Bad Gateway
        503, // Service Unavailable (LVE / Entry Process limit)
        504, // Gateway Timeout
        520, // Cloudflare Unknown Error
        521, // Cloudflare Web Server Is Down
        522, // Cloudflare Connection Timed Out
        523, // Cloudflare Origin Is Unreachable
        524, // Cloudflare A Timeout Occurred
    ];

    private const SOFT_RATE_LIMIT_HTTP_CODES = [
        408, // Request Timeout
        429, // Too Many Requests
        502, // Bad Gateway
        503, // Service Unavailable (LVE / Entry Process limit)
        504, // Gateway Timeout
        520, // Cloudflare Unknown Error
        521, // Cloudflare Web Server Is Down
        522, // Cloudflare Connection Timed Out
        523, // Cloudflare Origin Is Unreachable
        524, // Cloudflare A Timeout Occurred
    ];

    public function check(Instansi $instansi, ?CarbonInterface $at = null): Check
    {
        $checkedAt = ($at ? CarbonImmutable::instance($at) : CarbonImmutable::now())
            ->setTimezone(config('app.timezone', 'UTC'));

        $startMs = (int) round(hrtime(true) / 1_000_000);
        $attempt = $this->performSingleFetch($instansi, null, $checkedAt);
        $elapsedMs = (int) round(hrtime(true) / 1_000_000) - $startMs;

        // Hanya lakukan retry pada klik satuan jika gagal karena kode HTTP transien (misal 503/502)
        // atau kegagalan koneksi cepat (< 4 detik), agar Admin tidak menunggu 2x timeout penuh saat situs mati
        $shouldRetrySingle = self::isTransientFailure($attempt['http_code'], $attempt['error'])
            && ($attempt['http_code'] !== null || $elapsedMs < 4000);

        if ($shouldRetrySingle) {
            self::waitBeforeRetry(600);
            $retryTimeout = max(14, (int) config('monitoring.timeout', 14));
            $retry = $this->performSingleFetch($instansi, $retryTimeout, $checkedAt, forceSkipFeed: true);

            if ($retry['http_code'] === 200 || $retry['http_code'] === 403 || $attempt['http_code'] === null) {
                $attempt = $retry;
            }
        }

        return $this->recordCheckResult(
            $instansi,
            $attempt['http_code'],
            $attempt['response_ms'],
            $attempt['html_body'],
            $attempt['headers'],
            $attempt['feed_body'],
            $attempt['error'],
            $checkedAt
        );
    }

    /**
     * Tentukan apakah feed_url perlu diunduh ulang pada pengecekan ini.
     * Jika tanggal konten sudah tercatat dan instansi baru saja dicek (< 6 jam terakhir),
     * kita cukup mengecek halaman utama saja (1 request) agar tidak membebani server WordPress bersama.
     */
    public static function shouldRefreshContentFeed(Instansi $instansi, ?CarbonInterface $at = null): bool
    {
        if ($instansi->last_content_at === null || $instansi->last_checked_at === null) {
            return true;
        }

        if ($instansi->status === Status::TidakAktif) {
            return true;
        }

        $now = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now();
        $cacheHours = max(1, (int) config('monitoring.feed_cache_hours', 6));

        return abs($now->diffInHours($instansi->last_checked_at)) >= $cacheHours;
    }

    /**
     * Ambil halaman utama dan (bila sudah tersimpan & perlu disegarkan) feed_url secara paralel.
     *
     * @return array{
     *     http_code: ?int,
     *     response_ms: ?int,
     *     html_body: ?string,
     *     headers: array<string, mixed>,
     *     feed_body: ?string,
     *     error: ?string
     * }
     */
    public function performSingleFetch(
        Instansi $instansi,
        ?int $timeoutSeconds = null,
        ?CarbonInterface $at = null,
        bool $forceSkipFeed = false
    ): array {
        $startNs = hrtime(true);

        $httpCode = null;
        $responseMs = null;
        $htmlBody = null;
        $headers = [];
        $feedBody = null;
        $error = null;

        $timeout = $timeoutSeconds ?? (int) config('monitoring.timeout', 14);
        $connectTimeout = (int) config('monitoring.connect_timeout', 6);
        $verifySsl = self::shouldVerifySsl($instansi);
        $userAgent = (string) config(
            'monitoring.user_agent',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36'
        );

        $shouldFetchFeed = $instansi->feed_url !== null
            && ! $forceSkipFeed
            && self::shouldRefreshContentFeed($instansi, $at);

        try {
            $mainOptions = OutboundUrlGuard::guzzleOptions($instansi->url);
            $feedOptions = null;

            if ($shouldFetchFeed && $instansi->feed_url !== null) {
                try {
                    $feedOptions = OutboundUrlGuard::guzzleOptions($instansi->feed_url);
                } catch (UnsafeUrlException $feedGuardEx) {
                    Log::warning('Feed URL diblokir kebijakan keamanan', [
                        'instansi_id' => $instansi->id,
                        'feed_url' => $instansi->feed_url,
                        'reason' => $feedGuardEx->getMessage(),
                    ]);
                    $shouldFetchFeed = false;
                }
            }

            if ($shouldFetchFeed && $feedOptions !== null) {
                $responses = Http::pool(function (Pool $pool) use ($instansi, $timeout, $connectTimeout, $verifySsl, $userAgent, $mainOptions, $feedOptions) {
                    $mainReq = $pool->as('main')
                        ->timeout($timeout)
                        ->connectTimeout($connectTimeout)
                        ->withUserAgent($userAgent)
                        ->withHeaders(self::defaultBrowserHeaders())
                        ->withOptions($mainOptions);

                    $feedReq = $pool->as('feed')
                        ->timeout(min(6, $timeout))
                        ->connectTimeout($connectTimeout)
                        ->withUserAgent($userAgent)
                        ->withOptions($feedOptions);

                    if (! $verifySsl) {
                        $mainReq = $mainReq->withoutVerifying();
                        $feedReq = $feedReq->withoutVerifying();
                    }

                    $mainReq->get($instansi->url);
                    $feedReq->get($instansi->feed_url);
                });

                $mainResult = $responses['main'] ?? null;
                $feedResult = $responses['feed'] ?? null;

                if ($mainResult instanceof Throwable) {
                    throw $mainResult;
                }

                if (! ($mainResult instanceof Response)) {
                    throw new \RuntimeException('Koneksi jaringan gagal');
                }

                $response = $mainResult;
                if ($feedResult instanceof Response && $feedResult->successful()) {
                    try {
                        OutboundUrlGuard::assertPublicPeer($feedResult);
                        OutboundUrlGuard::assertResponseSize($feedResult);
                        $feedBody = $feedResult->body();
                    } catch (UnsafeUrlException $feedEx) {
                        Log::warning('Respons feed ditolak kebijakan keamanan', [
                            'instansi_id' => $instansi->id,
                            'reason' => $feedEx->getMessage(),
                        ]);
                    }
                }
            } else {
                $response = $this->httpClient($timeout, $verifySsl)
                    ->withOptions($mainOptions)
                    ->get($instansi->url);
            }

            OutboundUrlGuard::assertPublicPeer($response);
            OutboundUrlGuard::assertResponseSize($response);

            $transferTime = $response->transferStats?->getTransferTime();
            $elapsedMs = $transferTime !== null
                ? (int) round($transferTime * 1000)
                : (int) round((hrtime(true) - $startNs) / 1_000_000);
            $httpCode = $response->status();
            $responseMs = max(1, $elapsedMs);
            $headers = $response->headers();

            if ($httpCode === 200) {
                $htmlBody = $response->body();
            } elseif ($httpCode === 403) {
                // Retry via hardened native curl when WAF blocks default Guzzle fingerprint
                $fallback = app()->runningUnitTests()
                    ? null
                    : NextJsActionExtractor::fetchCleanHtml($instansi->url, verifySsl: $verifySsl);
                if ($fallback !== null) {
                    $httpCode = 200;
                    $htmlBody = $fallback;
                    $error = null;
                } else {
                    $error = 'Terproteksi WAF / CDN (HTTP 403)';
                }
            } else {
                $error = "HTTP {$httpCode}";
                $feedBody = null;
            }
        } catch (Throwable $e) {
            $httpCode = null;
            $responseMs = null;
            $htmlBody = null;
            $feedBody = null;
            $error = $this->formatExceptionMessage($e);
        }

        return [
            'http_code' => $httpCode,
            'response_ms' => $responseMs,
            'html_body' => $htmlBody,
            'headers' => $headers,
            'feed_body' => $feedBody,
            'error' => $error,
        ];
    }

    public static function isTransientFailure(?int $httpCode, ?string $error): bool
    {
        if ($httpCode !== null) {
            return in_array($httpCode, self::TRANSIENT_HTTP_CODES, true);
        }

        if ($error !== null && (
            str_contains($error, 'DNS gagal')
            || str_starts_with($error, 'Diblokir kebijakan keamanan')
        )) {
            return false;
        }

        return true;
    }

    public static function isSoftTransientFailure(?int $httpCode, ?string $error): bool
    {
        if ($httpCode !== null) {
            return in_array($httpCode, self::SOFT_RATE_LIMIT_HTTP_CODES, true);
        }

        if ($error !== null && (
            str_contains($error, 'DNS gagal')
            || str_contains($error, 'SSL')
            || str_starts_with($error, 'Diblokir kebijakan keamanan')
        )) {
            return false;
        }

        return true;
    }

    public static function waitBeforeRetry(?int $overrideDelayMs = null): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $delayMs = $overrideDelayMs ?? max(0, (int) config('monitoring.retry_delay_ms', 400));
        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    public function recordCheckResult(
        Instansi $instansi,
        ?int $httpCode,
        ?int $responseMs,
        ?string $htmlBody,
        array $headers,
        ?string $feedBody,
        ?string $error,
        ?CarbonInterface $at = null
    ): Check {
        $checkedAt = ($at ? CarbonImmutable::instance($at) : CarbonImmutable::now())
            ->setTimezone(config('app.timezone', 'UTC'));
        $freshnessDays = (int) Setting::get('freshness_days', 30);

        $snapshotFeedUrl = $instansi->feed_url;
        $detectedDate = null;
        $detectedSource = null;
        $resolvedFeedUrl = $snapshotFeedUrl;
        $blacklistReason = null;

        if ($httpCode === 200) {
            $blacklistReason = BlacklistKeywordInspector::inspect($htmlBody);

            if ($blacklistReason !== null) {
                $error = $blacklistReason;
            } else {
                $detected = ContentFreshnessParser::detectWithSource(
                    $feedBody,
                    $instansi->feed_url,
                    $htmlBody,
                    $headers
                );

                $discoveredInHtml = ($htmlBody !== null && trim($htmlBody) !== '')
                    ? HtmlMetaParser::discoverFeedUrls($htmlBody, $instansi->url)
                    : [];
                $hasNewerFeedUrlInHtml = $discoveredInHtml !== []
                    && $instansi->feed_url !== null
                    && ! in_array($instansi->feed_url, $discoveredInHtml, true);
                $needsFeedRefresh = self::shouldRefreshContentFeed($instansi, $checkedAt);

                if (
                    (($detected['date'] === null && $needsFeedRefresh) || $hasNewerFeedUrlInHtml)
                    && $htmlBody !== null
                    && trim($htmlBody) !== ''
                ) {
                    $fallback = $this->attemptMultiLayerFallback($instansi, $htmlBody, $discoveredInHtml);
                    if ($fallback['date'] !== null) {
                        $detected = $fallback;
                        if (! empty($fallback['feed_url'])) {
                            $resolvedFeedUrl = $fallback['feed_url'];
                        }
                    }
                }

                if ($detected['date'] !== null) {
                    $detectedDate = $detected['date']->setTimezone(config('app.timezone', 'UTC'));
                    $detectedSource = $detected['source'];
                } else {
                    $detectedSource = $detected['source'];
                }
            }
        }

        // Seksi kritis atomik: lock baris instansi agar 2-Strike Rule, down_since, dan CAS feed_url bebas race condition
        return DB::transaction(function () use (
            $instansi,
            $httpCode,
            $responseMs,
            $error,
            $checkedAt,
            $freshnessDays,
            $snapshotFeedUrl,
            $detectedDate,
            $detectedSource,
            $resolvedFeedUrl,
            $blacklistReason
        ): Check {
            $fresh = Instansi::query()->lockForUpdate()->find($instansi->id);
            if ($fresh === null) {
                throw (new ModelNotFoundException)->setModel(Instansi::class, [$instansi->id]);
            }

            if ($blacklistReason !== null) {
                $contentDate = null;
                $source = null;
            } else {
                $contentDate = $detectedDate ?? ($fresh->last_content_at ? CarbonImmutable::instance($fresh->last_content_at) : null);
                $source = $detectedDate !== null
                    ? $detectedSource
                    : ($fresh->content_source ?? $detectedSource);
            }

            // Opsi B (2-Strike Rule): Toleransi 1x gangguan transien sesaat (503/502/504/429/Timeout)
            // pada website yang pada pengecekan terakhir terbukti sehat (HTTP 200 OK).
            $isToleratedFirstStrike = false;
            $effectiveError = $error;

            if (
                $httpCode !== 200
                && $httpCode !== 403
                && $blacklistReason === null
                && self::isSoftTransientFailure($httpCode, $effectiveError)
            ) {
                $previousCheck = Check::where('instansi_id', $fresh->id)
                    ->orderByDesc('id')
                    ->first();

                if (
                    $previousCheck !== null
                    && $previousCheck->http_code === 200
                    && $previousCheck->status !== Status::TidakAktif
                    && ! StatusCalculator::isToleratedTransientError($previousCheck->error)
                ) {
                    $isToleratedFirstStrike = true;
                    $rawReason = $effectiveError ?? 'Gangguan jaringan sesaat';
                    $effectiveError = StatusCalculator::TOLERATED_TRANSIENT_PREFIX." ({$rawReason})";
                }
            }

            $status = $blacklistReason !== null
                ? Status::TidakAktif
                : StatusCalculator::classify(
                    $httpCode,
                    $contentDate,
                    $checkedAt,
                    $freshnessDays,
                    $blacklistReason ?? ($isToleratedFirstStrike ? $effectiveError : null)
                );

            $check = Check::create([
                'instansi_id' => $fresh->id,
                'checked_at' => $checkedAt,
                'http_code' => $httpCode,
                'response_ms' => $responseMs,
                'content_date' => $contentDate,
                'content_source' => (($httpCode === 200 || $isToleratedFirstStrike) && $blacklistReason === null) ? $source : null,
                'status' => $status,
                'error' => $effectiveError,
            ]);

            $downSince = $status === Status::TidakAktif
                ? ($fresh->status === Status::TidakAktif && $fresh->down_since !== null ? $fresh->down_since : $checkedAt)
                : null;

            // Compare-and-set feed_url: auto-discovery hanya menimpa jika admin tidak mengubah feed_url sejak snapshot
            $feedUrlToSave = $fresh->feed_url === $snapshotFeedUrl ? $resolvedFeedUrl : $fresh->feed_url;

            $fresh->update([
                'status' => $status,
                'feed_url' => $feedUrlToSave,
                'last_checked_at' => $checkedAt,
                'last_content_at' => $blacklistReason !== null ? null : ($contentDate ?? $fresh->last_content_at),
                'last_response_ms' => $responseMs ?? ($isToleratedFirstStrike ? $fresh->last_response_ms : null),
                'last_http_code' => $httpCode,
                'content_source' => $blacklistReason !== null ? null : (($httpCode === 200 || $isToleratedFirstStrike) ? $source : $fresh->content_source),
                'down_since' => $downSince,
            ]);

            $instansi->setRawAttributes($fresh->getAttributes(), true);

            return $check;
        });
    }

    /**
     * @param  ?array<int, string>  $preDiscoveredUrls
     * @return array{date: ?CarbonImmutable, source: ContentSource, feed_url?: ?string}
     */
    private function attemptMultiLayerFallback(Instansi $instansi, string $htmlBody, ?array $preDiscoveredUrls = null): array
    {
        // Layer 3: Auto-discovered <link rel="alternate" type="application/rss+xml"> or sitemap in <head>
        // Hanya izinkan kandidat feed dari situs yang sama (anti second-order SSRF / feed_url poisoning)
        $discoveredUrls = array_values(array_filter(
            $preDiscoveredUrls ?? HtmlMetaParser::discoverFeedUrls($htmlBody, $instansi->url),
            static fn (string $u): bool => HtmlMetaParser::isSameSite($u, $instansi->url)
        ));

        $verifySsl = self::shouldVerifySsl($instansi);

        foreach (array_slice($discoveredUrls, 0, 2) as $discoveredUrl) {
            try {
                $resp = $this->guardedClient($discoveredUrl, 4, $verifySsl)->get($discoveredUrl);
                OutboundUrlGuard::assertPublicPeer($resp);
                OutboundUrlGuard::assertResponseSize($resp);

                if ($resp->successful()) {
                    $detected = ContentFreshnessParser::detectWithSource(
                        $resp->body(),
                        $discoveredUrl,
                        null,
                        []
                    );
                    if ($detected['date'] !== null) {
                        return [
                            'date' => $detected['date'],
                            'source' => $detected['source'],
                            'feed_url' => $discoveredUrl,
                        ];
                    }
                }
            } catch (Throwable) {
                // Continue to next fallback layer
            }
        }

        // Layer 4: Next.js App Router / SPA Server Action extraction (opt-in allowlist)
        if (NextJsActionExtractor::isNextJsAppRouterPage($htmlBody)) {
            $nextDate = NextJsActionExtractor::extractLatestDate(
                $htmlBody,
                $instansi->url,
                timeout: 5,
                verifySsl: $verifySsl
            );
            if ($nextDate !== null) {
                return ['date' => $nextDate, 'source' => ContentSource::Dom, 'feed_url' => null];
            }
        }

        return ['date' => null, 'source' => ContentSource::Dom, 'feed_url' => null];
    }

    /**
     * @return array<string, string>
     */
    public static function defaultBrowserHeaders(): array
    {
        return [
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
            'Cache-Control' => 'no-cache',
            'Pragma' => 'no-cache',
            'Sec-Ch-Ua' => '"Chromium";v="124", "Google Chrome";v="124", "Not-A.Brand";v="99"',
            'Sec-Ch-Ua-Mobile' => '?0',
            'Sec-Ch-Ua-Platform' => '"Windows"',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => 'none',
            'Sec-Fetch-User' => '?1',
            'Upgrade-Insecure-Requests' => '1',
        ];
    }

    public static function shouldVerifySsl(?Instansi $instansi = null): bool
    {
        if ($instansi !== null && (bool) $instansi->skip_tls_verify) {
            return false;
        }

        return (bool) config('monitoring.verify_ssl', true);
    }

    public function httpClient(?int $timeoutSeconds = null, ?bool $verifySsl = null): PendingRequest
    {
        $timeout = $timeoutSeconds ?? (int) config('monitoring.timeout', 14);
        $connectTimeout = (int) config('monitoring.connect_timeout', 6);
        $shouldVerify = $verifySsl ?? self::shouldVerifySsl();
        $userAgent = (string) config(
            'monitoring.user_agent',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36'
        );

        $request = Http::timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withUserAgent($userAgent)
            ->withHeaders(self::defaultBrowserHeaders());

        if (! $shouldVerify) {
            $request = $request->withoutVerifying();
        }

        return $request;
    }

    /**
     * @throws UnsafeUrlException
     */
    public function guardedClient(string $url, ?int $timeoutSeconds = null, ?bool $verifySsl = null): PendingRequest
    {
        return $this->httpClient($timeoutSeconds, $verifySsl)
            ->withOptions(OutboundUrlGuard::guzzleOptions($url));
    }

    public function formatExceptionMessage(Throwable $e): string
    {
        $unsafe = self::findUnsafeUrlException($e);
        if ($unsafe !== null) {
            Log::warning('Outbound monitoring request diblokir kebijakan keamanan', [
                'reason' => $unsafe->getMessage(),
            ]);

            return 'Diblokir kebijakan keamanan: '.$unsafe->getMessage();
        }

        Log::warning('Monitoring request mengalami kegagalan jaringan', [
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);

        $msg = strtolower($e->getMessage());

        return match (true) {
            str_contains($msg, 'timed out'), str_contains($msg, 'timeout') => 'Timeout '.(int) config('monitoring.timeout', 14).' detik',
            str_contains($msg, 'could not resolve host') => 'Domain tidak ditemukan (DNS gagal)',
            str_contains($msg, 'ssl'), str_contains($msg, 'certificate') => 'Kendala sertifikat SSL/TLS',
            str_contains($msg, 'connection refused'), str_contains($msg, 'failed to connect') => 'Koneksi ditolak server',
            default => 'Koneksi jaringan gagal',
        };
    }

    private static function findUnsafeUrlException(Throwable $e): ?UnsafeUrlException
    {
        $cursor = $e;
        while ($cursor !== null) {
            if ($cursor instanceof UnsafeUrlException) {
                return $cursor;
            }
            $cursor = $cursor->getPrevious();
        }

        return null;
    }
}
