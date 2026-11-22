<?php

namespace App\Monitoring\Parsers;

use Carbon\CarbonImmutable;

class SitemapParser
{
    public const MAX_PARSE_BYTES = 2_000_000;

    private const MAX_DATE_CANDIDATES = 200;

    public static function parse(string $xml): ?CarbonImmutable
    {
        if (strlen($xml) > self::MAX_PARSE_BYTES) {
            $xml = substr($xml, 0, self::MAX_PARSE_BYTES);
        }

        $trimmed = trim($xml);
        if ($trimmed === '' || ! str_contains($trimmed, '<')) {
            return null;
        }

        $candidates = [];

        if (preg_match_all('/<lastmod[^>]*>([^<]+)<\/lastmod>/i', $trimmed, $matches)) {
            $uniqueDates = array_slice(array_values(array_unique($matches[1])), 0, self::MAX_DATE_CANDIDATES);
            foreach ($uniqueDates as $rawDate) {
                $parsed = FeedParser::tryParseDate(trim(html_entity_decode($rawDate, ENT_QUOTES | ENT_XML1, 'UTF-8')));
                if ($parsed !== null) {
                    $candidates[] = $parsed;
                }
            }
        }

        return FeedParser::latestValidDate($candidates);
    }
}
