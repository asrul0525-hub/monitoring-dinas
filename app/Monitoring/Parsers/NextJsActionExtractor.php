<?php

namespace App\Monitoring\Parsers;

use App\Monitoring\Security\OutboundUrlGuard;
use App\Monitoring\Security\UnsafeUrlException;
use Carbon\CarbonImmutable;
use CurlHandle;
use CurlMultiHandle;
use Throwable;

class NextJsActionExtractor
{
    private const MAX_REDIRECTS = 3;

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    public static function isNextJsAppRouterPage(string $html): bool
    {
        return (str_contains($html, '/_next/static/chunks/') && str_contains($html, '__next_f'))
            || str_contains($html, '<APM_DO_NOT_TOUCH>');
    }

    public static function fetchCleanHtml(string $url, int $timeout = 8, bool $verifySsl = true): ?string
    {
        $maxBytes = OutboundUrlGuard::maxBodyBytes();
        $currentUrl = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            try {
                $ch = self::hardenedHandle($currentUrl, $timeout, $verifySsl, self::USER_AGENT);
            } catch (UnsafeUrlException) {
                return null;
            }

            try {
                $body = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                $primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            } finally {
                curl_close($ch);
            }

            if ($primaryIp !== '' && ! OutboundUrlGuard::isPublicIp($primaryIp)) {
                return null;
            }

            if ($code >= 300 && $code < 400 && $redirectUrl !== '') {
                $resolvedNext = HtmlMetaParser::resolveUrl($redirectUrl, $currentUrl);
                if ($resolvedNext === null) {
                    return null;
                }
                $currentUrl = $resolvedNext;

                continue;
            }

            if ($code >= 200 && $code < 300 && is_string($body)) {
                if (strlen($body) > $maxBytes) {
                    return null;
                }

                return trim($body) !== '' ? $body : null;
            }

            return null;
        }

        return null;
    }

    public static function extractLatestDate(string $html, string $pageUrl, int $timeout = 6, bool $verifySsl = true): ?CarbonImmutable
    {
        if (! self::isNextJsAppRouterPage($html)) {
            return null;
        }

        // Opt-in ketat per host: hanya panggil Next.js Server Actions jika host & ID action terdaftar di config
        $host = strtolower(rtrim((string) parse_url($pageUrl, PHP_URL_HOST), '.'));
        $allowlistMap = (array) config('monitoring.nextjs_actions', []);
        $allowedActions = array_values(array_filter(
            (array) ($allowlistMap[$host] ?? []),
            'is_string'
        ));

        if ($allowedActions === []) {
            return null;
        }

        // If WAF returned an <APM_DO_NOT_TOUCH> wrapper to Guzzle, fetch clean HTML via hardened native curl
        if (str_contains($html, '<APM_DO_NOT_TOUCH>') || ! str_contains($html, '/_next/static/chunks/')) {
            $fetched = self::fetchCleanHtml($pageUrl, $timeout, $verifySsl);
            if ($fetched !== null) {
                $html = $fetched;
                $directParsed = HtmlMetaParser::parse($html);
                if ($directParsed !== null) {
                    return $directParsed;
                }
            }
        }

        if (strlen($html) > HtmlMetaParser::MAX_PARSE_BYTES) {
            $html = substr($html, 0, HtmlMetaParser::MAX_PARSE_BYTES);
        }

        if (! preg_match_all('/src\s*=\s*["\'](\/_next\/static\/chunks\/[^"\']+\.js)["\']/i', $html, $chunkMatches)) {
            return null;
        }

        $chunkUrls = [];
        foreach (array_unique($chunkMatches[1]) as $relPath) {
            if (str_contains($relPath, 'polyfills') || str_contains($relPath, 'turbopack') || str_contains($relPath, 'webpack')) {
                continue;
            }
            $resolved = HtmlMetaParser::resolveUrl($relPath, $pageUrl);
            if ($resolved !== null && self::isSameOrigin($resolved, $pageUrl)) {
                $chunkUrls[] = $resolved;
            }
        }

        if ($chunkUrls === []) {
            return null;
        }

        try {
            // 1. Fetch JS chunks concurrently using hardened curl_multi (same-origin only)
            $chunkBodies = self::curlMultiGet(array_slice($chunkUrls, 0, 35), $timeout, $verifySsl, self::USER_AGENT);

            $actionIds = [];
            foreach ($chunkBodies as $js) {
                if (preg_match_all('/"([467]0[0-9a-f]{38,40})"/', $js, $m)) {
                    foreach ($m[1] as $actionId) {
                        $actionIds[$actionId] = true;
                    }
                }
            }

            $permittedIds = array_values(array_intersect(array_keys($actionIds), $allowedActions));
            if ($permittedIds === []) {
                return null;
            }

            // 2. Invoke ONLY explicitly allowlisted Next.js Server Actions concurrently
            $actionPayloads = self::curlMultiPostActions(
                $pageUrl,
                array_slice($permittedIds, 0, 15),
                $timeout,
                $verifySsl,
                self::USER_AGENT
            );

            $candidates = [];
            foreach ($actionPayloads as $rscBody) {
                $dt = HtmlMetaParser::parseFromRscStream($rscBody);
                if ($dt !== null) {
                    $candidates[] = $dt;
                }
            }

            return FeedParser::latestValidDate($candidates);
        } catch (Throwable) {
            return null;
        }
    }

    public static function isSameOrigin(string $candidateUrl, string $baseUrl): bool
    {
        $c = parse_url($candidateUrl);
        $b = parse_url($baseUrl);

        if (! is_array($c) || ! is_array($b)) {
            return false;
        }

        $cScheme = strtolower((string) ($c['scheme'] ?? ''));
        $bScheme = strtolower((string) ($b['scheme'] ?? ''));
        $cHost = strtolower((string) ($c['host'] ?? ''));
        $bHost = strtolower((string) ($b['host'] ?? ''));

        if ($cScheme === '' || $cHost === '' || $cScheme !== $bScheme || $cHost !== $bHost) {
            return false;
        }

        $cPort = (int) ($c['port'] ?? ($cScheme === 'https' ? 443 : 80));
        $bPort = (int) ($b['port'] ?? ($bScheme === 'https' ? 443 : 80));

        return $cPort === $bPort;
    }

    /**
     * Buat CurlHandle yang diperketat: validasi + DNS pin, matikan auto-redirect,
     * batasi protokol hanya http/https, dan batasi ukuran body maksimal 3 MB.
     *
     * @throws UnsafeUrlException
     */
    private static function hardenedHandle(string $url, int $timeout, bool $verifySsl, string $userAgent): CurlHandle
    {
        $guard = OutboundUrlGuard::inspect($url);
        $maxBytes = OutboundUrlGuard::maxBodyBytes();

        $ch = curl_init();
        if ($ch === false) {
            throw new UnsafeUrlException('Gagal menginisialisasi cURL');
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE => $guard['resolve'],
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(6, max(4, $timeout)),
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn ($handle, int $dlTotal, int $dlNow): int => ($dlTotal > $maxBytes || $dlNow > $maxBytes) ? 1 : 0,
        ];

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
        } elseif (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        curl_setopt_array($ch, $options);

        return $ch;
    }

    /**
     * @param  array<int, string>  $urls
     * @return array<int, string>
     */
    private static function curlMultiGet(array $urls, int $timeout, bool $verifySsl, string $userAgent): array
    {
        $maxBytes = OutboundUrlGuard::maxBodyBytes();
        $mh = curl_multi_init();
        $handles = [];

        foreach ($urls as $idx => $url) {
            try {
                $ch = self::hardenedHandle($url, $timeout, $verifySsl, $userAgent);
            } catch (UnsafeUrlException) {
                continue;
            }
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }

        if ($handles === []) {
            curl_multi_close($mh);

            return [];
        }

        self::execMulti($mh);

        $results = [];
        foreach ($handles as $idx => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            if (
                $code >= 200
                && $code < 300
                && ($primaryIp === '' || OutboundUrlGuard::isPublicIp($primaryIp))
            ) {
                $content = (string) curl_multi_getcontent($ch);
                if (strlen($content) <= $maxBytes) {
                    $results[$idx] = $content;
                }
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        return $results;
    }

    /**
     * @param  array<int, string>  $actionIds
     * @return array<string, string>
     */
    private static function curlMultiPostActions(
        string $pageUrl,
        array $actionIds,
        int $timeout,
        bool $verifySsl,
        string $userAgent
    ): array {
        $maxBytes = OutboundUrlGuard::maxBodyBytes();
        $mh = curl_multi_init();
        $handles = [];

        foreach ($actionIds as $actionId) {
            try {
                $ch = self::hardenedHandle($pageUrl, $timeout, $verifySsl, $userAgent);
            } catch (UnsafeUrlException) {
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => '["id"]',
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_HTTPHEADER => [
                    "next-action: {$actionId}",
                    'accept: text/x-component',
                    'content-type: text/plain;charset=UTF-8',
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$actionId] = $ch;
        }

        if ($handles === []) {
            curl_multi_close($mh);

            return [];
        }

        self::execMulti($mh);

        $results = [];
        foreach ($handles as $actionId => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $primaryIp = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            if (
                $code >= 200
                && $code < 300
                && ($primaryIp === '' || OutboundUrlGuard::isPublicIp($primaryIp))
            ) {
                $content = (string) curl_multi_getcontent($ch);
                if (strlen($content) <= $maxBytes) {
                    $results[$actionId] = $content;
                }
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        return $results;
    }

    private static function execMulti(CurlMultiHandle $mh): void
    {
        $active = null;
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $status === CURLM_OK);
    }
}
