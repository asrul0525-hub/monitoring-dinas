<?php

use App\Monitoring\Parsers\HtmlMetaParser;
use App\Monitoring\Parsers\NextJsActionExtractor;
use App\Monitoring\Security\OutboundUrlGuard;
use App\Monitoring\Security\UnsafeUrlException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Tests\TestCase;

uses(TestCase::class);

it('menolak alamat IP non-publik, loopback, privat, link-local, CGNAT, IPv4-mapped, dan skema/port terlarang', function (string $url) {
    expect(fn () => OutboundUrlGuard::inspect($url))
        ->toThrow(UnsafeUrlException::class);
})->with([
    'loopback IPv4' => ['http://127.0.0.1/'],
    'loopback port 8080' => ['http://127.0.0.1:8080/admin'],
    'localhost' => ['http://localhost/'],
    'sub localhost' => ['http://app.localhost/'],
    'IPv6 loopback' => ['http://[::1]/'],
    'private 10/8' => ['http://10.0.0.5/'],
    'private 172.16/12' => ['http://172.16.0.10/'],
    'private 192.168/16' => ['http://192.168.1.1/'],
    'cloud metadata link-local' => ['http://169.254.169.254/latest/meta-data/'],
    'CGNAT 100.64/10' => ['http://100.64.0.1/'],
    'unspecified 0.0.0.0' => ['http://0.0.0.0/'],
    'IPv4-mapped IPv6 dotted' => ['http://[::ffff:127.0.0.1]/'],
    'IPv4-mapped IPv6 hex' => ['http://[::ffff:7f00:1]/'],
    'IPv6 ULA' => ['http://[fc00::1]/'],
    'IPv6 link-local' => ['http://[fe80::1]/'],
    'decimal obfuscated IP' => ['http://2130706433/'],
    'hex obfuscated IP' => ['http://0x7f000001/'],
    'octal obfuscated IP' => ['http://0177.0.0.1/'],
    'userinfo bypass' => ['http://admin:pass@93.184.216.34/'],
    'disallowed port 22' => ['http://93.184.216.34:22/'],
    'disallowed port 6379' => ['http://93.184.216.34:6379/'],
    'gopher scheme' => ['gopher://93.184.216.34:6379/_INFO'],
    'file scheme' => ['file:///etc/passwd'],
    'ftp scheme' => ['ftp://93.184.216.34/file'],
]);

it('menolak domain yang resolusi DNS-nya mengandung IP privat meski bercampur IP publik', function () {
    OutboundUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34', '10.0.0.8']);

    expect(fn () => OutboundUrlGuard::inspect('https://rebinding.example.org/'))
        ->toThrow(UnsafeUrlException::class, 'IP publik');
});

it('mengizinkan host publik dan menghasilkan entry DNS pinning CURLOPT_RESOLVE', function () {
    OutboundUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34']);

    $info = OutboundUrlGuard::inspect('https://diskominfo.hsu.go.id/berita');

    expect($info['host'])->toBe('diskominfo.hsu.go.id')
        ->and($info['port'])->toBe(443)
        ->and($info['ips'])->toBe(['93.184.216.34'])
        ->and($info['resolve'])->toBe(['diskominfo.hsu.go.id:443:93.184.216.34']);
});

it('guzzleOptions memblokir redirect ke IP internal, Content-Length > 3 MB, dan transfer stream > 3 MB', function () {
    OutboundUrlGuard::resolveUsing(static fn (string $host): array => ['93.184.216.34']);

    $options = OutboundUrlGuard::guzzleOptions('https://diskominfo.hsu.go.id');

    expect($options['decode_content'])->toBeFalse()
        ->and($options['allow_redirects']['max'])->toBe(3)
        ->and($options['allow_redirects']['protocols'])->toBe(['http', 'https']);

    $onRedirect = $options['allow_redirects']['on_redirect'];
    expect(fn () => $onRedirect(
        new Request('GET', 'https://diskominfo.hsu.go.id'),
        new Response(302),
        new Uri('http://169.254.169.254/latest/meta-data/')
    ))->toThrow(UnsafeUrlException::class);

    $onHeaders = $options['on_headers'];
    expect(fn () => $onHeaders(new Response(200, ['Content-Length' => (string) (OutboundUrlGuard::MAX_BODY_BYTES + 1)])))
        ->toThrow(UnsafeUrlException::class, 'melebihi batas ukuran');

    $progress = $options['progress'];
    expect($progress(1000, 500))->toBeFalse();
    expect(fn () => $progress(0, OutboundUrlGuard::MAX_BODY_BYTES + 1))
        ->toThrow(UnsafeUrlException::class, 'melebihi batas ukuran');
});

it('HtmlMetaParser::isSameSite dan NextJsActionExtractor::isSameOrigin memfilter domain lintas situs secara ketat', function () {
    expect(HtmlMetaParser::isSameSite('https://www.diskominfo.hsu.go.id/feed', 'https://diskominfo.hsu.go.id'))->toBeTrue()
        ->and(HtmlMetaParser::isSameSite('https://sub.diskominfo.hsu.go.id/rss', 'https://diskominfo.hsu.go.id'))->toBeTrue()
        ->and(HtmlMetaParser::isSameSite('https://evil.attacker.tld/feed.xml', 'https://diskominfo.hsu.go.id'))->toBeFalse()
        ->and(HtmlMetaParser::isSameSite('https://127.0.0.1/feed', 'https://diskominfo.hsu.go.id'))->toBeFalse();

    expect(NextJsActionExtractor::isSameOrigin('https://bps.go.id/_next/static/chunks/a.js', 'https://bps.go.id/id'))->toBeTrue()
        ->and(NextJsActionExtractor::isSameOrigin('http://bps.go.id/_next/static/chunks/a.js', 'https://bps.go.id/id'))->toBeFalse()
        ->and(NextJsActionExtractor::isSameOrigin('https://evil.tld/_next/static/chunks/a.js', 'https://bps.go.id/id'))->toBeFalse();
});
