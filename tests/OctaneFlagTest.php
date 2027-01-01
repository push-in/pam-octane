<?php

declare(strict_types=1);

namespace Pam\Octane\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `octane:start --server=pam` puts LARAVEL_OCTANE in the environment of
 * `pam start`, but PAM builds `$_SERVER` from the request alone. Laravel
 * reads the flag from `$_SERVER`: response()->stream() hands a generator to
 * the Octane client only with it, and the debug error page clears its query
 * list per request only with it. Runs the worker script of `octane:start`
 * under `pam start` (PAM_BINARY, or `pam` on PATH) with the fixture app.
 */
final class OctaneFlagTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    private string $directory = '';

    /** Name of the application `pam octane:start` put under `pam up`. */
    private ?string $managed = null;

    /**
     * State of the `pam up` supervisor the test starts (PAM_MANAGER_STATE_DIR):
     * its own, so that the daemon it starts on demand is stopped with it and
     * the supervisor of whoever runs the suite is left alone.
     */
    private string $managerState = '';

    protected function tearDown(): void
    {
        if ($this->managed !== null && ($binary = $this->binary()) !== null) {
            $root = dirname(__DIR__);
            $environment = ['PAM_BINARY' => $binary, 'PAM_MANAGER_STATE_DIR' => $this->managerState] + getenv();
            $this->runCommand([PHP_BINARY, "{$root}/bin/pam-octane", 'stop', '--name', $this->managed], $environment, "{$root}/tests/Fixtures/laravel");
            $this->runCommand([$binary, 'delete', $this->managed], $environment, "{$root}/tests/Fixtures/laravel");
            $this->runCommand([$binary, 'daemon', 'stop'], $environment, "{$root}/tests/Fixtures/laravel");
            @unlink("{$this->directory}/app.env");
        }
        $this->managed = null;
        if ($this->managerState !== '') {
            $this->removeTree($this->managerState);
            $this->managerState = '';
        }
        if (is_resource($this->process)) {
            proc_terminate($this->process, SIGTERM);
            $deadline = microtime(true) + 10;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }
            proc_close($this->process);
        }
        $this->process = null;
        if ($this->directory !== '') {
            @unlink("{$this->directory}/server.log");
            @rmdir($this->directory);
        }
    }

    public function testTheFlagOfOctaneStartReachesLaravel(): void
    {
        $port = $this->serve(['LARAVEL_OCTANE' => '1']);

        self::assertSame(['server' => '1'], $this->json($this->get($port, '/octane/flag')['body']));

        $stream = $this->get($port, '/octane/stream');
        self::assertSame('alphabeta', $stream['body']);
        self::assertSame('yes', $stream['headers']['x-generator-callback'] ?? null, 'Laravel hands the generator to the Octane client.');

        foreach ([1, 2, 3] as $request) {
            self::assertSame(['queries' => 1], $this->json($this->get($port, '/octane/queries')['body']), "Request {$request} lists only its own query.");
        }
    }

    public function testWithoutOctaneStartTheFlagStaysUnset(): void
    {
        $port = $this->serve([]);

        self::assertSame(['server' => null], $this->json($this->get($port, '/octane/flag')['body']));

        $stream = $this->get($port, '/octane/stream');
        self::assertSame('alphabeta', $stream['body']);
        self::assertSame('no', $stream['headers']['x-generator-callback'] ?? null);

        // Without the flag the debug error page keeps the queries of earlier
        // requests of the worker: what the first test rules out.
        foreach ([1, 2, 3] as $request) {
            self::assertSame(['queries' => $request], $this->json($this->get($port, '/octane/queries')['body']));
        }
    }

    public function testPamOctaneStartDeclaresTheFlagItself(): void
    {
        // `pam octane:start` -> `pam up artisan -- pam:octane`: the supervisor
        // starts the application with its own environment, so the flag has to
        // come from pam:octane, not from the caller's environment.
        $binary = $this->binary();
        if ($binary === null) {
            self::markTestSkipped('Needs the pam binary (PAM_BINARY or pam on PATH).');
        }
        $port = $this->freePort();
        $this->directory = sys_get_temp_dir().'/pam-octane-flag-'.getmypid();
        @mkdir($this->directory, 0700, true);
        file_put_contents("{$this->directory}/app.env", "APP_DEBUG=true\n");
        chmod("{$this->directory}/app.env", 0600); // pam up requires it
        $this->managed = 'octane-flag-test-'.getmypid();
        $this->managerState = "{$this->directory}/manager";
        $root = dirname(__DIR__);
        $environment = ['PAM_MANAGER_STATE_DIR' => $this->managerState] + getenv();
        unset($environment['LARAVEL_OCTANE']);
        $output = $this->runCommand(
            [PHP_BINARY, "{$root}/bin/pam-octane", 'start', '--name', $this->managed, '--workers=1', '--env-file', "{$this->directory}/app.env", "--port={$port}"],
            ['PAM_BINARY' => $binary] + $environment,
            "{$root}/tests/Fixtures/laravel",
        );
        $this->waitFor($port, static fn (): string => $output);

        self::assertSame(['server' => '1'], $this->json($this->get($port, '/octane/flag')['body']));
        self::assertSame('yes', $this->get($port, '/octane/stream')['headers']['x-generator-callback'] ?? null);
        foreach ([1, 2, 3] as $request) {
            self::assertSame(['queries' => 1], $this->json($this->get($port, '/octane/queries')['body']), "Request {$request} lists only its own query.");
        }
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    private function runCommand(array $command, array $environment, string $directory): string
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, $environment === [] ? null : $environment);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree("{$path}/{$entry}");
            }
        }
        @rmdir($path);
    }

    private function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        return $port;
    }

    /** @param \Closure(): string $log */
    private function waitFor(int $port, \Closure $log): void
    {
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }
        self::fail("Nothing listened on {$port} in 60 s: ".$log());
    }

    /** @param array<string, string> $flag */
    private function serve(array $flag): int
    {
        $binary = $this->binary();
        if ($binary === null) {
            self::markTestSkipped('Needs the pam binary (PAM_BINARY or pam on PATH).');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->directory = sys_get_temp_dir().'/pam-octane-flag-'.getmypid();
        @mkdir($this->directory, 0700, true);
        $root = dirname(__DIR__);
        $environment = getenv();
        unset($environment['LARAVEL_OCTANE']);
        $environment = $flag + [
            'APP_BASE_PATH' => "{$root}/tests/Fixtures/laravel",
            'COMPOSER_VENDOR_DIR' => "{$root}/vendor",
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'OCTANE_HOST' => '127.0.0.1',
            'OCTANE_PORT' => (string) $port,
        ] + $environment;
        $process = proc_open(
            [$binary, 'start', "{$root}/bin/pam-octane-worker.php", '--workers', '1', '--max-requests', '500'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->directory}/server.log", 'a'], 2 => ['file', "{$this->directory}/server.log", 'a']],
            $pipes,
            $root,
            $environment,
        );
        self::assertIsResource($process);
        $this->process = $process;

        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline) {
            if (!proc_get_status($process)['running']) {
                self::fail('pam start exited: '.file_get_contents("{$this->directory}/server.log"));
            }
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return $port;
            }
            usleep(100_000);
        }
        self::fail('pam start did not listen in 60 s: '.file_get_contents("{$this->directory}/server.log"));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function get(int $port, string $path): array
    {
        $body = file_get_contents("http://127.0.0.1:{$port}{$path}", false, stream_context_create([
            'http' => ['ignore_errors' => true, 'timeout' => 10, 'header' => "Connection: close\r\n"],
        ]));
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : [];
        $status = 0;
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('~^HTTP/\S+ (\d{3})~', $line, $match) === 1) {
                $status = (int) $match[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }
        $log = "{$this->directory}/server.log";
        self::assertSame(200, $status, "GET {$path}: ".(string) $body.(is_file($log) ? file_get_contents($log) : ''));

        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }

    /** @return array<string, mixed> */
    private function json(string $body): array
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function binary(): ?string
    {
        $configured = getenv('PAM_BINARY');
        if (is_string($configured) && $configured !== '' && is_executable($configured)) {
            return $configured;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable("{$directory}/pam")) {
                return "{$directory}/pam";
            }
        }

        return null;
    }
}
