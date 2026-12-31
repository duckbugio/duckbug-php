<?php

declare(strict_types=1);

namespace DuckBug\Tests\Unit;

use DuckBug\Pond;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * @internal
 */
final class PondTest extends TestCase
{
    /** @var Pond */
    private $context;

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $this->context = Pond::ripple(['password', 'token']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'example.com';
        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer secret';
        $_SERVER['REMOTE_ADDR'] = '192.168.0.1';

        $_COOKIE = ['session' => 'abc123'];
        $_ENV = ['TOKEN' => 'secret_token', 'APP_ENV' => 'testing'];
        $_SESSION['user_id'] = 42;
        $_FILES = [
            'file' => [
                'name' => 'file.txt',
                'type' => 'text/plain',
                'tmp_name' => '/tmp/phpYzdqkD',
                'error' => 0,
                'size' => 123,
            ],
        ];
    }

    public function testGetMethod(): void
    {
        self::assertSame('POST', $this->context->getMethod());
    }

    public function testGetUrl(): void
    {
        self::assertSame('https://example.com/test', $this->context->getUrl());
    }

    public function testGetUrlMasksSensitiveQueryParams(): void
    {
        $_SERVER['REQUEST_URI'] = '/reset?token=secret123&custom_secret=abc&page=2';
        $_SERVER['QUERY_STRING'] = 'token=secret123&custom_secret=abc&page=2';
        $pond = Pond::ripple(['custom_secret']);

        try {
            self::assertSame(
                'https://example.com/reset?token=***&custom_secret=***&page=2',
                $pond->getUrl()
            );
        } finally {
            unset($_SERVER['QUERY_STRING']);
        }
    }

    public function testGetUrlMasksPasswordAndTokenInQueryAndFragment(): void
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest(
            'GET',
            'https://example.com/reset?password=url-pass-secret&token=url-tok-secret&redirect=https://app.example.com/cb?token=nested-url-tok&page=2#token=frag-url-tok&password=frag-url-pass'
        );

        $pond = Pond::ripple();
        $pond->setRequest($request);

        try {
            $url = $pond->getUrl();
            self::assertSame(
                'https://example.com/reset?password=***&token=***&redirect=https://app.example.com/cb?token=***&page=2#token=***&password=***',
                $url
            );
            self::assertIsString($url);
            self::assertStringNotContainsString('url-pass-secret', $url);
            self::assertStringNotContainsString('url-tok-secret', $url);
            self::assertStringNotContainsString('nested-url-tok', $url);
            self::assertStringNotContainsString('frag-url-tok', $url);
            self::assertStringNotContainsString('frag-url-pass', $url);
        } finally {
            $pond->clearRequest();
        }
    }

    public function testGetUrlAndQueryParamsMaskPercentEncodedNestedUrls(): void
    {
        $factory = new Psr17Factory();
        $redirect = 'https://app.example.com/cb?token=nested-url-tok&password=nested-url-pass';
        $request = $factory->createServerRequest(
            'GET',
            'https://example.com/login?redirect=' . rawurlencode($redirect) . '&page=2'
        )->withQueryParams([
            'redirect' => $redirect,
            'page' => '2',
        ]);

        $pond = Pond::ripple();
        $pond->setRequest($request);

        try {
            $url = $pond->getUrl();
            $queryParams = $pond->getQueryParams();

            self::assertSame(
                'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3D%2A%2A%2A%26password%3D%2A%2A%2A&page=2',
                $url
            );
            self::assertIsString($url);
            self::assertStringNotContainsString('nested-url-tok', $url);
            self::assertStringNotContainsString('nested-url-pass', $url);
            self::assertSame(
                [
                    'redirect' => 'https://app.example.com/cb?token=***&password=***',
                    'page' => '2',
                ],
                $queryParams
            );
        } finally {
            $pond->clearRequest();
        }
    }

    public function testGetHeaders(): void
    {
        $headers = $this->context->getHeaders();
        self::assertIsArray($headers);
        self::assertArrayHasKey('Authorization', $headers);
        self::assertSame('***', $headers['Authorization']);
    }

    public function testGetCookies(): void
    {
        $cookies = $this->context->getCookies();
        self::assertSame(['session' => '***'], $cookies);
    }

    public function testGetSession(): void
    {
        self::assertSame(['user_id' => 42], $this->context->getSession());
    }

    public function testGetFiles(): void
    {
        self::assertArrayHasKey('file', $this->context->getFiles());
    }

    public function testGetEnv(): void
    {
        $env = $this->context->getEnv();
        self::assertSame(['TOKEN' => '***', 'APP_ENV' => 'testing'], $env);
    }

    public function testGetUserIp(): void
    {
        self::assertSame('192.168.0.1', $this->context->getUserIp());
    }

    public function testGetContextAggregatesSanitizedFields(): void
    {
        $context = $this->context->getContext();

        self::assertSame('192.168.0.1', $context['ip']);
        self::assertSame('***', $context['headers']['Authorization']);
        self::assertSame('***', $context['cookies']['session']);
    }

    public function testMaskSensitiveData(): void
    {
        $data = [
            'password' => 'secret',
            'token' => '123456',
            'other' => 'visible',
            'nested' => ['password' => 'secret'],
        ];

        $method = new ReflectionMethod(Pond::class, 'maskSensitiveData');
        $method->setAccessible(true);

        $result = $method->invoke($this->context, $data);

        self::assertSame('***', $result['password']);
        self::assertSame('***', $result['token']);
        self::assertSame('visible', $result['other']);
        self::assertSame('***', $result['nested']['password']);
    }

    public function testEmptyContext(): void
    {
        $_SERVER = [
            'REQUEST_TIME_FLOAT' => microtime(true),
            'SCRIPT_NAME' => '/index.php',
        ];
        $_COOKIE = [];
        $_SESSION = [];
        $_FILES = [];
        $_ENV = [];

        $context = Pond::ripple(['password', 'token']);

        self::assertNull($context->getHeaders());
        self::assertNull($context->getCookies());
        self::assertNull($context->getSession());
        self::assertNull($context->getFiles());
        self::assertNull($context->getEnv());
    }

    public function testDeepNestedSensitiveMasking(): void
    {
        $data = [
            'a' => [
                'b' => [
                    'password' => 'deep-secret',
                ],
            ],
        ];

        $method = new ReflectionMethod(Pond::class, 'maskSensitiveData');
        $method->setAccessible(true);
        $result = $method->invoke($this->context, $data);

        self::assertSame('***', $result['a']['b']['password']);
    }

    public function testNonSensitiveDataNotMasked(): void
    {
        $data = ['email' => 'test@example.com'];

        $method = new ReflectionMethod(Pond::class, 'maskSensitiveData');
        $method->setAccessible(true);
        $result = $method->invoke($this->context, $data);

        self::assertSame('test@example.com', $result['email']);
    }

    public function testGetBodyParamsIgnoresJsonArrayBody(): void
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('POST', 'https://example.com/test')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('[1,2]'));

        $this->context->setRequest($request);

        self::assertNull($this->context->getBodyParams());
    }

    public function testGetBodyParamsIgnoresSequentialNumericKeyJsonObject(): void
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('POST', 'https://example.com/test')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('{"0":"first","1":"second"}'));

        $this->context->setRequest($request);

        self::assertNull($this->context->getBodyParams());
    }

    public function testGetBodyParamsKeepsJsonObjectAndMasksSensitiveFields(): void
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest('POST', 'https://example.com/test')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream('{"a":1,"password":"secret","items":[1,2]}'));

        $this->context->setRequest($request);

        self::assertSame(
            [
                'a' => 1,
                'password' => '***',
                'items' => [1, 2],
            ],
            $this->context->getBodyParams()
        );
    }
}
