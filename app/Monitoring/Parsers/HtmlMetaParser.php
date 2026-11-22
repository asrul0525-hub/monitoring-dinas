<?php

namespace App\Monitoring\Parsers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

class HtmlMetaParser
{
    public const MAX_PARSE_BYTES = 2_000_000;

    private const MAX_DATE_CANDIDATES = 200;

    /**
     * @param  array<string, mixed>  $headers
     */
    public static function parse(string $html, array $headers = []): ?CarbonImmutable
    {
        if (strlen($html) > self::MAX_PARSE_BYTES) {
            $html = substr($html, 0, self::MAX_PARSE_BYTES);
        }

        if (trim($html) !== '') {
            $candidates = [];

            // 1. Check <meta property="article:published_time|article:modified_time|og:updated_time" content="...">
            if (preg_match_all('/<meta\s+[^>]*?(?:property|name|itemprop)\s*=\s*["\'](?:article:published_time|article:modified_time|og:updated_time|pubdate|publishdate|date|datePublished|dateModified|DC\.date\.issued)["\'][^>]*?content\s*=\s*["\']([^"\']+)["\']/i', $html, $metaMatches)) {
                foreach (self::limitUnique($metaMatches[1]) as $raw) {
                    $parsed = FeedParser::tryParseDate($raw);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            // Reversed attribute order: content="..." property="article:published_time"
            if (preg_match_all('/<meta\s+[^>]*?content\s*=\s*["\']([^"\']+)["\'][^>]*?(?:property|name|itemprop)\s*=\s*["\'](?:article:published_time|article:modified_time|og:updated_time|pubdate|publishdate|date|datePublished|dateModified|DC\.date\.issued)["\']/i', $html, $revMatches)) {
                foreach (self::limitUnique($revMatches[1]) as $raw) {
                    $parsed = FeedParser::tryParseDate($raw);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            // 2. Check JSON-LD / JSON API fields (datePublished, dateModified, releaseDate, rl_date, cr_date)
            if (preg_match_all('/"(?:datePublished|dateModified|uploadDate|releaseDate|published_at|created_at|rl_date|tgl_rilis|tanggal)"\s*:\s*"([^"]+)"/i', $html, $jsonLdMatches)) {
                foreach (self::limitUnique($jsonLdMatches[1]) as $raw) {
                    $parsed = FeedParser::tryParseDate($raw);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            // 3. Check <time datetime="...">
            if (preg_match_all('/<time\s+[^>]*?datetime\s*=\s*["\']([^"\']+)["\']/i', $html, $timeMatches)) {
                foreach (self::limitUnique($timeMatches[1]) as $raw) {
                    $parsed = FeedParser::tryParseDate($raw);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            // 4. Check URL href date patterns (e.g. /pressrelease/2026/11/05/... or /berita/2026-10-26/...)
            if (preg_match_all('/href\s*=\s*["\'][^"\']*?[\/\-_](20[2-9][0-9])[\/\-_](0[1-9]|1[0-2])[\/\-_](0[1-9]|[12][0-9]|3[01])(?:[\/\-_."\']|$)/i', $html, $hrefMatches, PREG_SET_ORDER)) {
                $isoList = array_map(
                    static fn (array $hm): string => "{$hm[1]}-{$hm[2]}-{$hm[3]}",
                    $hrefMatches
                );
                foreach (self::limitUnique($isoList) as $iso) {
                    $parsed = FeedParser::tryParseDate($iso);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            // 5. Check visible DOM text for Indonesian & English written dates (e.g. "5 November 2026", "26 Oktober 2026")
            $visibleText = preg_replace('/<(script|style|noscript|svg|head)[^>]*>.*?<\/\1>/is', ' ', $html) ?? $html;
            $visibleText = html_entity_decode(strip_tags($visibleText), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (preg_match_all('/\b([0-3]?[0-9]\s+(?:Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember|Jan|Feb|Mar|Apr|Mei|Jun|Jul|Agu|Ags|Sep|Sept|Okt|Nov|Des|January|February|March|April|May|June|July|August|September|October|November|December)\s+20[2-9][0-9])\b/iu', $visibleText, $textDateMatches)) {
                foreach (self::limitUnique($textDateMatches[1]) as $rawTextDate) {
                    $parsed = FeedParser::tryParseDate($rawTextDate);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            // 6. Check labeled numeric dates in visible text (e.g. "Tanggal: 05-11-2026" or "05/11/2026")
            if (preg_match_all('/\b(0[1-9]|[12][0-9]|3[01])[\/\-](0[1-9]|1[0-2])[\/\-](20[2-9][0-9])\b/', $visibleText, $dmyMatches, PREG_SET_ORDER)) {
                $dmyList = array_map(
                    static fn (array $dm): string => "{$dm[3]}-{$dm[2]}-{$dm[1]}",
                    $dmyMatches
                );
                foreach (self::limitUnique($dmyList) as $iso) {
                    $parsed = FeedParser::tryParseDate($iso);
                    if ($parsed !== null) {
                        $candidates[] = $parsed;
                    }
                }
            }

            $fromDom = FeedParser::latestValidDate($candidates);
            if ($fromDom !== null) {
                return $fromDom;
            }
        }

        // 7. Fallback to HTTP Last-Modified header
        foreach ($headers as $key => $val) {
            if (strtolower((string) $key) === 'last-modified') {
                $headerVal = is_array($val) ? ($val[0] ?? '') : (string) $val;
                $parsed = FeedParser::tryParseDate($headerVal);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        return null;
    }

    public static function parseFromRscStream(string $rscPayload): ?CarbonImmutable
    {
        if (strlen($rscPayload) > self::MAX_PARSE_BYTES) {
            $rscPayload = substr($rscPayload, 0, self::MAX_PARSE_BYTES);
        }

        if (trim($rscPayload) === '') {
            return null;
        }

        $candidates = [];

        // Extract ISO dates (YYYY-MM-DD) that are not `"end":"YYYY-MM-DD"` expiry dates
        $cleaned = preg_replace('/"end"\s*:\s*"20[2-9][0-9]-[0-1][0-9]-[0-3][0-9]"/i', '', $rscPayload) ?? $rscPayload;

        if (preg_match_all('/\b(20[2-9][0-9]-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01]))\b/', $cleaned, $isoMatches)) {
            foreach (self::limitUnique($isoMatches[1]) as $iso) {
                $parsed = FeedParser::tryParseDate($iso);
                if ($parsed !== null) {
                    $candidates[] = $parsed;
                }
            }
        }

        if (preg_match_all('/\b([0-3]?[0-9]\s+(?:Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember|Jan|Feb|Mar|Apr|Mei|Jun|Jul|Agu|Ags|Sep|Sept|Okt|Nov|Des)\s+20[2-9][0-9])\b/iu', $cleaned, $idMatches)) {
            foreach (self::limitUnique($idMatches[1]) as $raw) {
                $parsed = FeedParser::tryParseDate($raw);
                if ($parsed !== null) {
                    $candidates[] = $parsed;
                }
            }
        }

        return FeedParser::latestValidDate($candidates);
    }

    /**
     * Discover RSS/Atom feed and Sitemap URLs from <link> tags in HTML.
     *
     * @return array<int, string>
     */
    public static function discoverFeedUrls(string $html, string $baseUrl): array
    {
        if (strlen($html) > self::MAX_PARSE_BYTES) {
            $html = substr($html, 0, self::MAX_PARSE_BYTES);
        }

        if (trim($html) === '') {
            return [];
        }

        $urls = [];
        $matched = preg_match_all('/<link\s+[^>]*?(?:type\s*=\s*["\'](?:application\/rss\+xml|application\/atom\+xml)["\']|rel\s*=\s*["\']sitemap["\'])[^>]*?>/i', $html, $linkTags);

        if ($matched === false && preg_last_error() !== PREG_NO_ERROR) {
            Log::warning('PCRE error saat discoverFeedUrls', [
                'base_url' => $baseUrl,
                'pcre_error' => preg_last_error_msg(),
            ]);

            return [];
        }

        if ($matched > 0) {
            foreach ($linkTags[0] as $tag) {
                // Skip WordPress comments feed
                if (stripos($tag, 'comments/feed') !== false || stripos($tag, 'Komentar') !== false) {
                    continue;
                }

                if (preg_match('/href\s*=\s*["\']([^"\']+)["\']/i', $tag, $hrefMatch)) {
                    $resolved = self::resolveUrl(trim($hrefMatch[1]), $baseUrl);
                    if ($resolved !== null) {
                        $urls[] = $resolved;
                    }
                }
            }
        }

        return array_values(array_unique($urls));
    }

    public static function isSameSite(string $candidate, string $base): bool
    {
        $normalize = static fn (?string $host): string => (string) preg_replace('/^www\./', '', strtolower(rtrim((string) $host, '.')));

        $candidateHost = $normalize(parse_url($candidate, PHP_URL_HOST));
        $baseHost = $normalize(parse_url($base, PHP_URL_HOST));

        if ($candidateHost === '' || $baseHost === '') {
            return false;
        }

        return $candidateHost === $baseHost
            || str_ends_with($candidateHost, '.'.$baseHost)
            || str_ends_with($baseHost, '.'.$candidateHost);
    }

    public static function resolveUrl(string $href, string $baseUrl): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($href === '' || str_starts_with($href, '#')) {
            return null;
        }

        // Handle protocol-relative URLs (//example.com/path) before scheme check
        $parsedBase = parse_url($baseUrl);
        if (str_starts_with($href, '//')) {
            if (! is_array($parsedBase) || empty($parsedBase['scheme'])) {
                return null;
            }
            $baseScheme = strtolower((string) $parsedBase['scheme']);

            return in_array($baseScheme, ['http', 'https'], true) ? $baseScheme.':'.$href : null;
        }

        $scheme = parse_url($href, PHP_URL_SCHEME);
        if (is_string($scheme) && $scheme !== '') {
            $lowerScheme = strtolower($scheme);
            if (! in_array($lowerScheme, ['http', 'https'], true)) {
                return null;
            }

            return $lowerScheme.substr($href, strlen($scheme));
        }

        if (! is_array($parsedBase) || empty($parsedBase['scheme']) || empty($parsedBase['host'])) {
            return null;
        }

        $baseScheme = strtolower((string) $parsedBase['scheme']);
        if (! in_array($baseScheme, ['http', 'https'], true)) {
            return null;
        }

        $origin = $baseScheme.'://'.$parsedBase['host'].(isset($parsedBase['port']) ? ':'.$parsedBase['port'] : '');

        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }

        $basePath = (string) ($parsedBase['path'] ?? '/');
        $lastSlash = strrpos($basePath, '/');
        $dir = $lastSlash !== false ? substr($basePath, 0, $lastSlash) : '';

        return $origin.$dir.'/'.ltrim($href, '/');
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private static function limitUnique(array $items): array
    {
        return array_slice(array_values(array_unique($items)), 0, self::MAX_DATE_CANDIDATES);
    }
}
