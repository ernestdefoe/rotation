<?php

namespace ErnestDefoe\Rotation\Embed {
    // For these tests alone (each runs in a process of its own): what the names lead to.
    function dns_get_record(string $host, int $type = DNS_ANY): array|false
    {
        return array_map(fn (string $ip) => [str_contains($ip, ':') ? 'ipv6' : 'ip' => $ip], [
            'a.bandcamp.com' => ['2606:4700::1111', '1.1.1.1'],
            'b.bandcamp.com' => ['8.8.8.8'],
            'inside.bandcamp.com' => ['1.1.1.1', '10.0.0.1'],
            'azure.bandcamp.com' => ['168.63.129.16'],
            'teredo.bandcamp.com' => ['2001::1'],
        ][$host] ?? []);
    }
}

namespace ErnestDefoe\Rotation\Tests\integration\embed {
    use ErnestDefoe\Rotation\Embed\SafeFetcher;
    use ErnestDefoe\Rotation\Tests\integration\RotationTestCase;
    use GuzzleHttp\Handler\StreamHandler;
    use GuzzleHttp\Promise\Create;
    use GuzzleHttp\Psr7\Response;
    use PHPUnit\Framework\Attributes\Test;
    use Psr\Http\Message\RequestInterface;

    /** Where the request for an embed goes, and how much is taken of the page. */
    class SafeFetcherTest extends RotationTestCase
    {
        /** @var list<array{string, array<string, mixed>}> */
        private array $asked = [];

        private function get(string $url, Response ...$answers): ?string
        {
            $this->asked = [];
            $fetcher = new SafeFetcher(function (RequestInterface $request, array $options) use (&$answers) {
                $this->asked[] = [$request->getUri()->getHost(), $request->getHeaderLine('Host'), $options];

                return Create::promiseFor(array_shift($answers));
            });

            return $fetcher->get($url, fn (string $host) => (bool) preg_match('/^[a-z0-9-]+\.bandcamp\.com\.?$/', $host));
        }

        #[Test]
        public function the_connection_goes_to_the_address_that_was_checked()
        {
            $this->assertSame('page', $this->get('https://a.bandcamp.com/album/x', new Response(200, [], 'page')));
            [$address, $host, $options] = $this->asked[0];
            $this->assertSame(['1.1.1.1', 'a.bandcamp.com'], [$address, $host]);
            $this->assertSame('a.bandcamp.com', $options['stream_context']['ssl']['peer_name'], 'The certificate is checked for the name');
            $this->assertNotFalse($options['verify'] ?? true);
            $this->assertSame('', $options['proxy']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertInstanceOf(StreamHandler::class, (new \ReflectionProperty(SafeFetcher::class, 'handler'))->getValue(new SafeFetcher()));
        }

        #[Test]
        public function a_redirect_is_checked_like_the_first_address()
        {
            $to = fn (string $url) => new Response(302, ['Location' => $url]);

            $this->assertSame('b', $this->get('https://a.bandcamp.com/', $to('https://b.bandcamp.com/x'), new Response(200, [], 'b')));
            $this->assertSame(['8.8.8.8', 'b.bandcamp.com'], array_slice($this->asked[1], 0, 2));

            foreach (['https://inside.bandcamp.com/', 'https://evil.example/', 'http://b.bandcamp.com/', 'https://127.0.0.1/'] as $url) {
                $this->assertNull($this->get('https://a.bandcamp.com/', $to($url)), $url);
                $this->assertCount(1, $this->asked, $url);
            }
        }

        #[Test]
        public function of_a_large_page_the_beginning_is_taken()
        {
            $this->assertSame(262144, strlen((string) $this->get('https://a.bandcamp.com/', new Response(200, [], str_repeat('a', 3000000)))));
            $this->assertNull($this->get('https://a.bandcamp.com/', new Response(404, [], 'no')));
        }

        #[Test]
        public function only_public_addresses_are_asked()
        {
            foreach (['inside', 'azure', 'teredo', 'nowhere', 'a.bandcamp.com.'] as $host) {
                $this->assertNull($this->get('https://'.(str_contains($host, '.') ? $host : "$host.bandcamp.com").'/', new Response(200, [], 'x')), $host);
                $this->assertCount(0, $this->asked, $host);
            }
        }
    }
}
