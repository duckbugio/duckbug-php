<?php

declare(strict_types=1);

namespace DuckBug\Tests\Unit\HttpClient;

use DuckBug\HttpClient\HttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Runs the client against PHP's own web server, because the header only exists
 * in a real response.
 *
 * @internal
 */
final class HttpClientRetryAfterTest extends TestCase
{
    /** @var resource|null */
    private $server;

    /** @var string */
    private $directory = '';

    /** @var int */
    private $port = 0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/duckbug-retry-after-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents(
            $this->directory . '/index.php',
            <<<'PHP'
<?php
$log = __DIR__ . '/requests';
file_put_contents($log, '.', FILE_APPEND);
if (filesize($log) > 1) {
    http_response_code(201);
    return;
}
header('Retry-After: ' . explode('/', $_SERVER['REQUEST_URI'])[1]);
http_response_code(429);
PHP
        );

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $this->port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $process = proc_open(
            sprintf('exec %s -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), $this->port, escapeshellarg($this->directory . '/index.php')),
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $this->server = $process;

        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @fsockopen('127.0.0.1', $this->port);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(20000);
        }

        self::fail('The test server did not start');
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }

        array_map('unlink', (array)glob($this->directory . '/*'));
        rmdir($this->directory);
    }

    public function testShortValueIsWaitedOut(): void
    {
        $started = microtime(true);
        $result = (new HttpClient(5, 3, 2, 1))->send('http://127.0.0.1:' . $this->port . '/1', 'logs', ['message' => 'x']);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getAttempts());
        self::assertGreaterThanOrEqual(1.0, microtime(true) - $started);
    }

    public function testLongValueStopsTheRetries(): void
    {
        $started = microtime(true);
        $result = (new HttpClient(5, 3, 2, 1))->send('http://127.0.0.1:' . $this->port . '/3600', 'logs', ['message' => 'x']);

        self::assertSame(429, $result->getStatusCode());
        self::assertSame(1, $result->getAttempts());
        self::assertLessThan(1.0, microtime(true) - $started);
    }
}
