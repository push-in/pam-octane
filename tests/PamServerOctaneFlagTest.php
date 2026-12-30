<?php

declare(strict_types=1);

namespace Pam\Octane\Tests;

use Pam\Octane\Tests\Concerns\StartsPam;
use PHPUnit\Framework\TestCase;

/**
 * PamServer under the real `pam start`: Laravel sees an Octane worker
 * (`$_SERVER['LARAVEL_OCTANE']`) on every request, although PAM builds
 * `$_SERVER` from the request alone and the process environment has no flag.
 */
final class PamServerOctaneFlagTest extends TestCase
{
    use StartsPam;

    public function testEveryRequestCarriesTheOctaneFlag(): void
    {
        $port = $this->serve();

        foreach ([1, 2] as $attempt) {
            $flag = $this->json($this->get($port, '/octane/flag'));
            self::assertSame(['server' => true, 'request' => true], $flag, "request {$attempt}");
        }
    }

    public function testAGeneratorStreamGoesToTheOctaneClientAsIs(): void
    {
        $port = $this->serve();

        $response = $this->get($port, '/octane/stream');

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('yes', $response['headers']['x-generator-callback'] ?? null, 'Laravel wrapped the generator in echo and flush()');
        self::assertSame('alpha;beta', $response['body']);
    }

    public function testTheDebugPageQueryListStartsEmptyOnEveryRequest(): void
    {
        $port = $this->serve();

        foreach ([1, 2, 3] as $attempt) {
            self::assertSame(['queries' => 1], $this->json($this->get($port, '/octane/queries')), "request {$attempt}");
        }
    }

    private function serve(): int
    {
        $autoload = var_export(dirname(__DIR__).'/vendor/autoload.php', true);
        $basePath = var_export(__DIR__.'/Fixtures/laravel', true);

        return $this->startPam(
            <<<PHP
                <?php
                declare(strict_types=1);
                require {$autoload};

                (new \\Pam\\Octane\\PamServer({$basePath}))->listen('127.0.0.1', (int) getenv('PAM_PORT'));
                PHP,
            [
                'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'APP_ENV' => 'testing',
                'APP_DEBUG' => 'true',
                // The flag must come from PamServer, not from the environment
                // that `octane:start --server=pam` passes.
                'LARAVEL_OCTANE' => false,
            ],
        );
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array<string, mixed>
     */
    private function json(array $response): array
    {
        self::assertSame(200, $response['status'], $response['body']);
        $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
