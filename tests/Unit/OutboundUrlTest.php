<?php

namespace Tests\Unit;

use App\Support\OutboundUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard on every URL this server can be told to call.
 *
 * The cases that matter are the ones that don't look like an IP address:
 * `127.1`, `2130706433` and `0x7f000001` are all 127.0.0.1 to the HTTP client
 * and none of them are an IP to filter_var, so a guard that only checks
 * literals and DNS lets all three straight through.
 */
class OutboundUrlTest extends TestCase
{
    /**
     * @return list<array{string}>
     */
    public static function unsafeUrls(): array
    {
        return array_map(fn (string $u) => [$u], [
            // The reason this class exists: cloud instance metadata.
            'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
            // Loopback, spelled five ways.
            'http://127.0.0.1:8000/',
            'http://127.1/',
            'http://2130706433/',
            'http://0x7f000001/',
            'http://017700000001/',
            'http://localhost/internal',
            'http://redis.localhost/',
            'http://[::1]/',
            // An IPv4 loopback wearing an IPv6 hat.
            'http://[::ffff:127.0.0.1]/',
            // Private and reserved space.
            'http://10.0.0.1/',
            'http://172.16.0.1/',
            'http://172.31.255.255/',
            'http://192.168.0.1/',
            'http://100.64.0.1/',
            'http://[fd00::1]/',
            'http://[fe80::1]/',
            // Not a scheme we ever call.
            'file:///etc/passwd',
            'gopher://127.0.0.1:6379/_FLUSHALL',
            'ftp://example.com/',
            // Credentials in the URL: leaked on every delivery, and the oldest
            // way to make a URL read as one host and resolve as another.
            'http://example.com:pass@127.0.0.1/',
        ]);
    }

    /**
     * @return list<array{string}>
     */
    public static function safeUrls(): array
    {
        return array_map(fn (string $u) => [$u], [
            'https://hooks.slack.com/services/T0/B0/secret',
            'https://8.8.8.8/hook',
            // Just outside the private ranges — a guard that rounds the CIDR
            // maths wrong takes these with it.
            'https://172.15.255.254/',
            'https://172.32.0.1/',
            'https://11.0.0.1/',
            'https://100.128.0.1/',
            'https://99.63.255.255/',
            // Ordinary names, including ones that start with digits or have
            // many dotted labels.
            'https://partner.example/api',
            'https://a1.example.com/',
            'https://1.2.3.4.5.example/',
            'https://[2001:4860:4860::8888]/',
            // An empty field is not a request to call anything.
            '',
        ]);
    }

    #[DataProvider('unsafeUrls')]
    public function test_it_refuses_a_url_that_points_inward(string $url): void
    {
        $this->assertFalse(OutboundUrl::isSafe($url), "should have refused: {$url}");
        $this->assertNotNull(OutboundUrl::reasonItIsUnsafe($url));
    }

    #[DataProvider('safeUrls')]
    public function test_it_allows_an_ordinary_outbound_url(string $url): void
    {
        $this->assertNull(
            OutboundUrl::reasonItIsUnsafe($url),
            "should have allowed: {$url}",
        );
    }

    public function test_a_host_that_resolves_to_nothing_is_not_treated_as_internal(): void
    {
        // The request cannot reach anything either, and refusing it would block
        // a receiver whose DNS simply hasn't propagated yet.
        $this->assertTrue(OutboundUrl::isSafe('https://nx-'.bin2hex(random_bytes(8)).'.example/hook'));
    }
}
