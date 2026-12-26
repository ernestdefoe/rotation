<?php

namespace ErnestDefoe\Rotation\Embed;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\StreamHandler;

/**
 * The only way Rotation fetches an address that came from a post.
 *
 * 🚨 Server-side request forgery is the risk: a post is someone else's input,
 * and the forum's server sits inside a network. So: HTTPS on port 443 only;
 * the host must pass the caller's allow-list; every address the name resolves
 * to must be public (no private, loopback, link-local or reserved ranges); the
 * connection is pinned to the address that was checked, so DNS cannot answer
 * differently a moment later; at most two redirects, each to an allow-listed
 * host and checked again; 3 seconds; and at most 256 KB is read.
 */
class SafeFetcher
{
    private const MAX_BYTES = 262144;

    /** @var callable */
    private $handler;

    /**
     * PHP's streams, by name, and not cURL: Bandcamp answers cURL with a check
     * for robots instead of the page.
     */
    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler ?? new StreamHandler();
    }

    /** @param callable(string): bool $allowHost */
    public function get(string $url, callable $allowHost, int $hops = 2): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || ! in_array($parts['port'] ?? 443, [443], true) || ! $allowHost($host) || str_ends_with($host, '.')) {
            return null;
        }

        $ip = $this->publicAddress($host);
        if ($ip === null) {
            return null;
        }

        try {
            // To the address that was checked itself, so the name isn't looked up
            // again. The name goes along for the site, and its certificate has to
            // be for that name.
            $address = 'https://'.(str_contains($ip, ':') ? "[$ip]" : $ip).($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
            $response = (new Client(['handler' => $this->handler]))->get($address, [
                'timeout' => 3,
                'connect_timeout' => 3,
                'http_errors' => false,
                'allow_redirects' => false,
                'stream' => true,
                // A proxy would look the name up again.
                'proxy' => '',
                'stream_context' => ['ssl' => ['peer_name' => $host]],
                'headers' => ['Host' => $host, 'User-Agent' => 'Mozilla/5.0 (compatible; Rotation for Flarum)', 'Accept' => 'text/html'],
            ]);
        } catch (GuzzleException $e) {
            return null;
        }

        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            $location = $response->getHeaderLine('Location');

            return $hops > 0 && str_starts_with($location, 'https://') ? $this->get($location, $allowHost, $hops - 1) : null;
        }
        if ($status !== 200) {
            return null;
        }

        $body = $response->getBody();
        $out = '';
        while (! $body->eof() && strlen($out) < self::MAX_BYTES) {
            $out .= $body->read(min(8192, self::MAX_BYTES - strlen($out)));
        }
        $body->close();

        return $out;
    }

    /** One public address for the host, or null when any of its addresses is not public. */
    private function publicAddress(string $host): ?string
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));

        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return null;
            }
        }

        // IPv4 first: not every server has an IPv6 route out.
        usort($ips, fn ($a, $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return $ips[0] ?? null;
    }

    private static function isPublic(string $ip): bool
    {
        // GLOBAL_RANGE also rules out CGNAT, documentation and IPv4-mapped IPv6 addresses.
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $bytes = (string) inet_pton($ip);

        if (strlen($bytes) === 4) {
            // Multicast and above; Azure's internal service has a public-looking address.
            return ord($bytes[0]) < 224 && $ip !== '168.63.129.16';
        }

        // Of IPv6, the public space only (2000::/3), without the parts that
        // carry an IPv4 address inside (Teredo, 6to4) and the one for examples.
        return (ord($bytes[0]) & 0xE0) === 0x20
            && ! str_starts_with($bytes, "\x20\x01\x00\x00")
            && ! str_starts_with($bytes, "\x20\x02")
            && ! (str_starts_with($bytes, "\x3F\xFF") && ord($bytes[2]) < 0x10);
    }
}
