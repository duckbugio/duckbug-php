<?php

declare(strict_types=1);

namespace DuckBug\Tests\Unit\Core;

use DuckBug\Core\Sanitizer;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class SanitizerTest extends TestCase
{
    public function testSanitizeContextMasksNestedKeysAndEmbeddedStrings(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'custom_secret']);

        $result = $sanitizer->sanitizeContext([
            'password' => 'top-secret',
            'CUSTOM_SECRET' => 'custom-val',
            'safe' => 'visible',
            'nested' => [
                'token' => 'nested-token',
                'url' => 'https://api.example.com/v1?token=inline-token&page=2',
            ],
        ]);

        self::assertSame('***', $result['password']);
        self::assertSame('***', $result['CUSTOM_SECRET']);
        self::assertSame('visible', $result['safe']);
        self::assertSame('***', $result['nested']['token']);
        self::assertSame('https://api.example.com/v1?token=***&page=2', $result['nested']['url']);
    }

    public function testSanitizeStringRedactsStructuredSecrets(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'api_key', 'ssn', 'x-custom-secret']);

        self::assertSame(
            'mysql:host=db;password=***;dbname=app',
            $sanitizer->sanitizeString('mysql:host=db;password=my_db_pass;dbname=app')
        );
        self::assertSame(
            'GET https://api.test/v1?api_key=***&page=1',
            $sanitizer->sanitizeString('GET https://api.test/v1?api_key=sk_live_123&page=1')
        );
        self::assertSame(
            '{"password": "***", "ssn": "***", "token": ***, "user": "alice"}',
            $sanitizer->sanitizeString('{"password": "my\\"pass", "ssn": "123-45-6789", "token": 987654, "user": "alice"}')
        );
        self::assertSame(
            "['password' => '***', 'user' => 'alice']",
            $sanitizer->sanitizeString("['password' => 'secret123', 'user' => 'alice']")
        );
        self::assertSame(
            'Failed with password: "***" and token: \'***\'',
            $sanitizer->sanitizeString('Failed with password: "my-secret" and token: \'tok-123\'')
        );
        self::assertSame(
            'Authorization: ***; X-Api-Key: ***; X-Custom-Secret: ***',
            $sanitizer->sanitizeString('Authorization: Bearer eyJhbGci.payload.sig; X-Api-Key: sk_123; X-Custom-Secret: top_secret')
        );
        self::assertSame(
            'postgres://admin:***@db.internal:5432/app',
            $sanitizer->sanitizeString('postgres://admin:supersecret@db.internal:5432/app')
        );
    }

    public function testSanitizeStringDoesNotCorruptNaturalProseOrComparisons(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'api_key', 'authorization', 'cookie', 'session', 'secret']);

        $messages = [
            'Invalid password provided',
            'Session expired: please log in again',
            'Invalid token: expected string',
            'Missing authorization: access denied',
            'Cookie could not be parsed',
            'Secret configuration missing',
            'Assertion failed: password == expected',
            'RuntimeException: Failed to connect to https://example.com/users/alice@example.com',
        ];

        foreach ($messages as $message) {
            self::assertSame($message, $sanitizer->sanitizeString($message));
        }
    }

    public function testSanitizeTagMasksSensitiveKeyValues(): void
    {
        $sanitizer = new Sanitizer(['password', 'custom_secret']);

        self::assertSame('password:***', $sanitizer->sanitizeTag('password:mysecret'));
        self::assertSame('CUSTOM_SECRET:***', $sanitizer->sanitizeTag('CUSTOM_SECRET:xyz'));
        self::assertSame('module:billing', $sanitizer->sanitizeTag('module:billing'));
        self::assertSame('url:https://a.test?password=***', $sanitizer->sanitizeTag('url:https://a.test?password=secret'));
    }

    public function testSanitizeUrlMasksCredentialsAndSensitiveQueryParams(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'custom_secret']);

        self::assertSame(
            'https://admin:***@example.com/reset?token=***&custom_secret=***&user%5Bpassword%5D=***&page=2#top',
            $sanitizer->sanitizeUrl(
                'https://admin:pass123@example.com/reset?token=abc&custom_secret=xyz&user%5Bpassword%5D=secret&page=2#top'
            )
        );
        self::assertSame('https://example.com/test', $sanitizer->sanitizeUrl('https://example.com/test'));
    }
}
