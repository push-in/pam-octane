<?php

declare(strict_types=1);

namespace Pam\Octane\Tests\Concerns;

/**
 * Runs a server script under the real `pam start` (PAM_BINARY, or `pam` on
 * PATH) and talks HTTP/1.1 to it; the test is skipped without the binary.
 */
trait StartsPam
{
    /** @var resource|null */
    private $process = null;

    private string $directory = '';

    protected function tearDown(): void
    {
        $this->stopPam();
    }

    private function stopPam(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 15);
            $deadline = microtime(true) + 10;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
        }
        $this->process = null;
        if ($this->directory !== '') {
            @unlink("{$this->directory}/server.php");
            @unlink("{$this->directory}/server.log");
            @rmdir($this->directory);
        }
        $this->directory = '';
    }

    /**
     * Starts `pam start` on `$script` with one worker and returns its port.
     *
     * @param array<string, string|false> $environment added to (string) or
     *                                                 removed from (false)
     *                                                 the test's environment
     */
    private function startPam(string $script, array $environment = []): int
    {
        $binary = $this->pamBinary();
        if ($binary === null) {
            self::markTestSkipped('This test needs the pam binary (PAM_BINARY or pam on PATH).');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->directory = sys_get_temp_dir().'/pam-octane-'.bin2hex(random_bytes(4)).'-'.getmypid();
        @mkdir($this->directory, 0700, true);
        file_put_contents("{$this->directory}/server.php", $script);
        $variables = ['PAM_PORT' => (string) $port] + getenv();
        foreach ($environment as $name => $value) {
            if ($value === false) {
                unset($variables[$name]);
            } else {
                $variables[$name] = $value;
            }
        }
        $process = proc_open(
            [$binary, 'start', "{$this->directory}/server.php", '--workers', '1'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->directory}/server.log", 'a'], 2 => ['file', "{$this->directory}/server.log", 'a']],
            $pipes,
            $this->directory,
            $variables,
        );
        self::assertIsResource($process);
        $this->process = $process;

        $deadline = microtime(true) + 30;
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
        self::fail('pam start did not listen in 30 s: '.file_get_contents("{$this->directory}/server.log"));
    }

    private function pamBinary(): ?string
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

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(int $port, string $path, array $headers = []): array
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5);
        self::assertIsResource($socket, "connecting to 127.0.0.1:{$port} failed ({$errno}): ".($error ?? 'no error message'));
        stream_set_timeout($socket, 10);
        $request = "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n";
        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }
        fwrite($socket, $request."\r\n");
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        [$head, $body] = explode("\r\n\r\n", $raw, 2) + ['', ''];
        $lines = explode("\r\n", $head);
        $status = (int) (explode(' ', (string) array_shift($lines))[1] ?? 0);
        $parsed = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $parsed[strtolower(trim($name))] = trim($value);
        }
        if (str_contains(strtolower($parsed['transfer-encoding'] ?? ''), 'chunked')) {
            $body = self::unchunk($body);
        }

        return ['status' => $status, 'headers' => $parsed, 'body' => $body];
    }

    private static function unchunk(string $body): string
    {
        $out = '';
        while (($line = strpos($body, "\r\n")) !== false) {
            $size = hexdec(trim(substr($body, 0, $line)));
            if ($size === 0) {
                break;
            }
            $out .= substr($body, $line + 2, (int) $size);
            $body = substr($body, $line + 2 + (int) $size + 2);
        }

        return $out;
    }
}
