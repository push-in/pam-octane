<?php

declare(strict_types=1);

namespace Pam\Octane\Tests;

use Pam\Octane\Tests\Concerns\StartsPam;
use PHPUnit\Framework\TestCase;

/**
 * CacheResponse in front of PAM's real edge page cache: a JSON variant that
 * an XHR request stored is never served to a browser that asked for HTML.
 * Starts `pam start` (PAM_BINARY, or `pam` on PATH) with `responseCache`.
 */
final class EdgeCacheVaryTest extends TestCase
{
    use StartsPam;

    public function testAnXhrVariantIsNotServedToABrowser(): void
    {
        $port = $this->serve();

        $xhr = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'];
        $browser = ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'];

        $first = $this->get($port, '/catalog', $xhr);
        self::assertSame('{"format":"json"}', $first['body']);
        self::assertSame('HIT', $this->get($port, '/catalog', $xhr)['headers']['x-pam-cache'] ?? null, 'the JSON variant is stored');

        $html = $this->get($port, '/catalog', $browser);
        self::assertSame('<p>html</p>', $html['body'], 'a browser gets HTML, not the stored JSON');
        self::assertNotSame('HIT', $html['headers']['x-pam-cache'] ?? null);

        $again = $this->get($port, '/catalog', $browser);
        self::assertSame('<p>html</p>', $again['body']);
        self::assertSame('HIT', $again['headers']['x-pam-cache'] ?? null, 'the HTML variant is stored on its own');
        self::assertSame('{"format":"json"}', $this->get($port, '/catalog', $xhr)['body']);
        self::assertSame('Accept, X-Requested-With, X-PJAX', $first['headers']['vary'] ?? null);
    }

    public function testAPjaxVariantIsNotServedToAnXhr(): void
    {
        $port = $this->serve();

        // Laravel's expectsJson() is false for a PJAX request even with
        // X-Requested-With and Accept: */*, so it gets HTML on the XHR's key.
        $pjax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*', 'X-PJAX' => 'true'];
        $xhr = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'];

        self::assertSame('<p>html</p>', $this->get($port, '/catalog', $pjax)['body']);
        self::assertSame('HIT', $this->get($port, '/catalog', $pjax)['headers']['x-pam-cache'] ?? null, 'the PJAX variant is stored');

        $json = $this->get($port, '/catalog', $xhr);
        self::assertSame('{"format":"json"}', $json['body'], 'an XHR gets JSON, not the stored PJAX HTML');
        self::assertNotSame('HIT', $json['headers']['x-pam-cache'] ?? null);
        self::assertSame('HIT', $this->get($port, '/catalog', $xhr)['headers']['x-pam-cache'] ?? null, 'the XHR variant is stored on its own');
    }

    private function serve(): int
    {
        return $this->startPam($this->script());
    }

    /** The app: Laravel requests through the real middleware, answered as JSON or HTML by `expectsJson()`, as the exception handler does. */
    private function script(): string
    {
        $autoload = var_export(dirname(__DIR__).'/vendor/autoload.php', true);

        return <<<PHP
            <?php
            declare(strict_types=1);
            require {$autoload};

            use Illuminate\\Http\\JsonResponse;
            use Illuminate\\Http\\Request;
            use Illuminate\\Http\\Response;
            use Pam\\Octane\\Http\\Middleware\\CacheResponse;

            \\Pam\\Http\\Server::create(static function (\\Pam\\Http\\Request \$request, \\Pam\\Http\\Response \$response): mixed {
                \$server = [];
                foreach (\$request->headers() as \$name => \$values) {
                    \$server['HTTP_'.strtoupper(str_replace('-', '_', \$name))] = implode(', ', \$values);
                }
                \$laravel = Request::create(\$request->path, \$request->method, [], [], [], \$server);
                \$marked = (new CacheResponse())->handle(
                    \$laravel,
                    static fn (Request \$request) => \$request->expectsJson()
                        ? new JsonResponse(['format' => 'json'])
                        : new Response('<p>html</p>'),
                    '600',
                );
                \$response->status(\$marked->getStatusCode());
                foreach (\$marked->headers->allPreserveCaseWithoutCookies() as \$name => \$values) {
                    foreach (\$values as \$value) {
                        \$response->addHeader((string) \$name, (string) \$value);
                    }
                }

                return \$response->send((string) \$marked->getContent());
            })->listen((int) getenv('PAM_PORT'), '127.0.0.1', ['responseCache' => true]);
            PHP;
    }
}
