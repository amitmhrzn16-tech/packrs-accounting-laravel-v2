<?php

namespace App\Support;

/**
 * Whether a URL somebody typed into a settings form is safe for the server to
 * call.
 *
 * Several fields in this app are "a URL we will POST to later": a company's
 * Slack webhook, an integration's target and webhook URLs, the receiver a shop
 * names when it claims its setup link. Laravel's `url` rule only checks the
 * shape, so `http://169.254.169.254/latest/meta-data/iam/security-credentials/`
 * passes it — and the request then leaves from inside the network, with
 * whatever the host trusts our server to reach. That is server-side request
 * forgery, and on a cloud box the metadata endpoint alone is enough to make it
 * worth having.
 *
 * So: only http(s), no credentials in the URL, and the host must not be a
 * loopback, private, link-local or otherwise internal address — checked both as
 * a literal and, when it is a name, against every address it resolves to.
 *
 * A host that resolves to nothing is allowed: the request cannot reach anything
 * either, and refusing it would block legitimate receivers whose DNS is simply
 * slow to propagate. This is a guard against reaching *inside*, not a
 * reachability test.
 *
 * Checked twice on purpose — once when the URL is saved, so the person gets a
 * validation error while they are looking at the form, and once immediately
 * before the request goes out, so a row written before this existed (or by a
 * path that skipped validation) still cannot be used.
 */
class OutboundUrl
{
    /** Ranges no outbound webhook has any business reaching. */
    private const BLOCKED_V4 = [
        '0.0.0.0/8',        // "this network"
        '10.0.0.0/8',       // private
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local — cloud instance metadata lives here
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '100.64.0.0/10',    // carrier-grade NAT
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved
    ];

    public static function isSafe(?string $url): bool
    {
        return self::reasonItIsUnsafe($url) === null;
    }

    /**
     * The reason a URL may not be called, or null when it may be.
     *
     * Returned as a sentence so the caller can hand it straight to the person
     * who typed the URL — "this URL is invalid" sends them guessing.
     */
    public static function reasonItIsUnsafe(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null; // Nothing to call; an empty field is not a request.
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return 'The URL could not be read.';
        }

        // Scheme first, so `file:///etc/passwd` is told what is actually wrong
        // with it rather than being reported as unreadable.
        $scheme = strtolower($parts['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true)) {
            return 'Only http:// and https:// URLs can be called.';
        }

        if (! isset($parts['host']) || $parts['host'] === '') {
            return 'The URL names no host.';
        }

        // user:pass@host would send those credentials on every delivery, and is
        // also the classic way to make a URL read as one host and resolve as
        // another.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL must not carry a username or password.';
        }

        $host = trim($parts['host'], '[]');

        foreach (self::addressesFor($host) as $ip) {
            if (self::isInternal($ip)) {
                return 'The URL points inside the server\'s own network, which cannot be called from here.';
            }
        }

        return null;
    }

    /**
     * Every IP the host stands for: itself when it is already a literal,
     * otherwise whatever DNS says today.
     *
     * @return list<string>
     */
    private static function addressesFor(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        // A name that ends in .localhost is loopback by definition (RFC 6761)
        // whether or not the resolver agrees.
        if (strcasecmp($host, 'localhost') === 0 || str_ends_with(strtolower($host), '.localhost')) {
            return ['127.0.0.1'];
        }

        // `127.1`, `2130706433`, `0x7f000001` and `017700000001` are all
        // 127.0.0.1 to the HTTP client, and none of them are an IP as far as
        // filter_var is concerned. Left to DNS they resolve to nothing, which
        // would have read as "harmless" — so they are spelled out here before
        // the name is treated as a name at all.
        if (($literal = self::numericIpv4($host)) !== null) {
            return [$literal];
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        $ips = [];
        foreach ($records as $record) {
            foreach (['ip', 'ipv6'] as $key) {
                if (! empty($record[$key])) {
                    $ips[] = $record[$key];
                }
            }
        }

        return $ips;
    }

    /**
     * The dotted-quad an inet_aton-style host stands for, or null when the
     * host is an ordinary name.
     *
     * Follows the same rules the C resolver does: one to four parts, each
     * decimal, octal (leading zero) or hex (leading 0x), with the last part
     * absorbing however many bytes the earlier ones left over. A real hostname
     * is rejected by the very first part that isn't a number — and a real
     * top-level label is never all digits, so `shop.test` and `example.com`
     * never reach the arithmetic.
     */
    private static function numericIpv4(string $host): ?string
    {
        $parts = explode('.', $host);

        if (count($parts) > 4) {
            return null;
        }

        $numbers = [];
        foreach ($parts as $part) {
            if (preg_match('/^0[xX][0-9a-fA-F]+$/', $part)) {
                $numbers[] = hexdec(substr($part, 2));
            } elseif (preg_match('/^0[0-7]+$/', $part)) {
                $numbers[] = octdec(substr($part, 1));
            } elseif (preg_match('/^[0-9]+$/', $part)) {
                $numbers[] = (int) $part;
            } else {
                return null;
            }
        }

        $last = array_pop($numbers);

        // The trailing part carries every byte the leading parts didn't name.
        if ($last < 0 || $last >= 256 ** (4 - count($numbers))) {
            return null;
        }

        $value = $last;
        foreach ($numbers as $i => $number) {
            if ($number < 0 || $number > 255) {
                return null;
            }
            $value += $number * 256 ** (3 - $i);
        }

        return $value <= 4294967295 ? long2ip($value) : null;
    }

    private static function isInternal(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = @inet_pton($ip);
            if ($packed === false) {
                return true; // Unreadable is not something we send traffic to.
            }

            // ::, ::1, and anything in fc00::/7 (unique local) or fe80::/10
            // (link-local).
            if ($ip === '::' || $ip === '::1') {
                return true;
            }
            $first = ord($packed[0]);
            if (($first & 0xFE) === 0xFC) {
                return true;
            }
            if ($first === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) {
                return true;
            }

            // ::ffff:a.b.c.d — an IPv4 address wearing an IPv6 hat. Unwrap it
            // so 169.254.169.254 can't slip past as ::ffff:169.254.169.254.
            if (str_starts_with(bin2hex($packed), '00000000000000000000ffff')) {
                return self::isInternal(inet_ntop(substr($packed, 12)));
            }

            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return true;
        }

        $long = ip2long($ip);
        foreach (self::BLOCKED_V4 as $cidr) {
            [$subnet, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);
            if ((ip2long($subnet) & $mask) === ($long & $mask)) {
                return true;
            }
        }

        return false;
    }
}
