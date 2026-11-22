<?php

namespace App\Monitoring\Security;

use Closure;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

final class OutboundUrlGuard
{
    public const MAX_BODY_BYTES = 3 * 1024 * 1024; // 3 MB

    /** @var ?Closure(string): list<string> */
    private static ?Closure $resolver = null;

    /**
     * @param  ?Closure(string): list<string>  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function resetResolver(): void
    {
        self::$resolver = null;
    }

    /**
     * Validasi URL keluar: skema, userinfo, port, hostname non-publik, dan seluruh IP DNS.
     *
     * @return array{host: string, port: int, ips: list<string>, resolve: list<string>}
     *
     * @throws UnsafeUrlException
     */
    public static function inspect(string $url): array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            throw new UnsafeUrlException('Format URL tidak valid');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $rawHost = trim((string) ($parts['host'] ?? ''));
        $host = strtolower(rtrim(trim($rawHost, '[]'), '.'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new UnsafeUrlException('Skema/host URL tidak diizinkan');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('URL dengan userinfo ditolak');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $allowedPorts = config('monitoring.allowed_ports', [80, 443, 8080, 8443]);
        if (! in_array($port, $allowedPorts, true)) {
            throw new UnsafeUrlException("Port {$port} tidak diizinkan");
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new UnsafeUrlException('Tujuan bukan alamat IP publik');
        }

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (! $isIpLiteral && self::looksLikeObfuscatedIp($host)) {
            throw new UnsafeUrlException('Format alamat IP tidak standar ditolak');
        }

        $ips = $isIpLiteral ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new UnsafeUrlException('Domain tidak ditemukan (DNS gagal)');
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new UnsafeUrlException('Tujuan bukan alamat IP publik');
            }
        }

        $pinned = implode(',', array_map(
            static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            $ips
        ));

        return [
            'host' => $host,
            'port' => $port,
            'ips' => $ips,
            'resolve' => ["{$host}:{$port}:{$pinned}"],
        ];
    }

    /**
     * Tolak seluruh rentang RFC 6890 non-global (loopback, privat, link-local, CGNAT, IPv4-mapped, dll.).
     */
    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * Opsi Guzzle keras: DNS pinning, validasi tiap hop redirect (maks 3), matikan auto-decompress,
     * serta batas ukuran body 3 MB via on_headers dan progress callback.
     *
     * @return array<string, mixed>
     *
     * @throws UnsafeUrlException
     */
    public static function guzzleOptions(string $url): array
    {
        $guard = self::inspect($url);
        $maxBytes = self::maxBodyBytes();

        return [
            'curl' => [
                CURLOPT_RESOLVE => $guard['resolve'],
            ],
            'decode_content' => false,
            'allow_redirects' => [
                'max' => 3,
                'protocols' => ['http', 'https'],
                'referer' => false,
                'on_redirect' => static function (
                    RequestInterface $request,
                    ResponseInterface $response,
                    UriInterface $uri
                ): void {
                    self::inspect((string) $uri);
                },
            ],
            'on_headers' => static function (ResponseInterface $response) use ($maxBytes): void {
                $contentLength = $response->getHeaderLine('Content-Length');
                if ($contentLength !== '' && (int) $contentLength > $maxBytes) {
                    throw new UnsafeUrlException('Respons melebihi batas ukuran maksimal');
                }
            },
            'progress' => static function (
                int $downloadTotal,
                int $downloadedBytes
            ) use ($maxBytes): bool {
                if ($downloadTotal > $maxBytes || $downloadedBytes > $maxBytes) {
                    throw new UnsafeUrlException('Respons melebihi batas ukuran maksimal');
                }

                return false;
            },
        ];
    }

    /**
     * Pastikan IP tujuan akhir koneksi yang tercatat oleh handler adalah alamat publik.
     *
     * @throws UnsafeUrlException
     */
    public static function assertPublicPeer(Response $response): void
    {
        $stats = $response->handlerStats();
        $ip = is_array($stats) ? (string) ($stats['primary_ip'] ?? '') : '';

        if ($ip !== '' && ! self::isPublicIp($ip)) {
            throw new UnsafeUrlException('Koneksi berakhir di IP non-publik');
        }
    }

    /**
     * Pemeriksaan defense-in-depth ukuran body setelah respons diterima.
     *
     * @throws UnsafeUrlException
     */
    public static function assertResponseSize(Response $response): void
    {
        $maxBytes = self::maxBodyBytes();

        $contentLength = $response->header('Content-Length');
        if ($contentLength !== '' && (int) $contentLength > $maxBytes) {
            throw new UnsafeUrlException('Respons melebihi batas ukuran maksimal');
        }

        $streamSize = $response->toPsrResponse()->getBody()->getSize();
        if ($streamSize !== null && $streamSize > $maxBytes) {
            throw new UnsafeUrlException('Respons melebihi batas ukuran maksimal');
        }

        if (strlen($response->body()) > $maxBytes) {
            throw new UnsafeUrlException('Respons melebihi batas ukuran maksimal');
        }
    }

    public static function maxBodyBytes(): int
    {
        return max(1024, (int) config('monitoring.max_body_bytes', self::MAX_BODY_BYTES));
    }

    private static function looksLikeObfuscatedIp(string $host): bool
    {
        return preg_match('/^(?:0x[0-9a-f]+|0[0-7]+|\d+)(?:\.(?:0x[0-9a-f]+|0[0-7]+|\d+)){0,3}$/i', $host) === 1;
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return array_values(array_unique((self::$resolver)($host)));
        }

        $v4 = @gethostbynamel($host) ?: [];
        $aaaa = @dns_get_record($host, DNS_AAAA) ?: [];
        $v6 = array_values(array_filter(array_column($aaaa, 'ipv6'), 'is_string'));

        return array_values(array_unique([...$v4, ...$v6]));
    }
}
