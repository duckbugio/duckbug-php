<?php

declare(strict_types=1);

namespace DuckBug\Tests\Unit\Core;

use DuckBug\Core\Sanitizer;
use Error;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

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
        self::assertSame(
            'redis://:***@cache.internal:6379/0',
            $sanitizer->sanitizeString('redis://:redis_secret@cache.internal:6379/0')
        );
        self::assertSame(
            'GET https://api.test/v1?user%5Bpassword%5D=***&page=1',
            $sanitizer->sanitizeString('GET https://api.test/v1?user%5Bpassword%5D=secret&page=1')
        );
        self::assertSame(
            'GET https://api.test/v1?user%5bpassword%5d%5bconfirm%5d=***&page=1',
            $sanitizer->sanitizeString('GET https://api.test/v1?user%5bpassword%5d%5bconfirm%5d=secret&page=1')
        );
        self::assertSame(
            'Cookie: ***',
            $sanitizer->sanitizeString('Cookie: session_id=abc123; theme=dark')
        );
        self::assertSame(
            'Cookie: ***',
            $sanitizer->sanitizeString('Cookie: session_id="my_secret"; theme=dark')
        );
        self::assertSame(
            'Cookie: ***',
            $sanitizer->sanitizeString('Cookie: a=1; session_id="my_secret"')
        );
        self::assertSame(
            'Cookie: ***',
            $sanitizer->sanitizeString('Cookie: session_id="my\\"secret"; theme=dark')
        );
        self::assertSame(
            'Cookie: ***; X-Api-Key: ***',
            $sanitizer->sanitizeString('Cookie: session_id=abc123; X-Api-Key: sk_123')
        );
        self::assertSame(
            'Cookie: ***; X-Api-Key: ***',
            $sanitizer->sanitizeString('Cookie: session_id="my_secret"; X-Api-Key: sk_123')
        );
        self::assertSame(
            '{"header": "Cookie: ***"}',
            $sanitizer->sanitizeString('{"header": "Cookie: session_id=abc123; theme=dark"}')
        );
        self::assertSame(
            '{"header": "Cookie: ***"}',
            $sanitizer->sanitizeString('{"header": "Cookie: session_id=\\"my_secret\\"; theme=dark"}')
        );
        self::assertSame(
            'Set-Cookie: ***; Path=/; HttpOnly',
            $sanitizer->sanitizeString('Set-Cookie: session_id="my_secret"; Path=/; HttpOnly')
        );
        self::assertSame(
            'Set-Cookie: ***; Path=/; HttpOnly; Secure',
            $sanitizer->sanitizeString('Set-Cookie: session_id=abc123; Path=/; HttpOnly; Secure')
        );
        self::assertSame(
            'Set-Cookie: ***; Path=/',
            $sanitizer->sanitizeString('Set-Cookie: session_id="my\\"secret"; Path=/')
        );
        self::assertSame(
            '{"header": "Set-Cookie: ***; Path=/; HttpOnly"}',
            $sanitizer->sanitizeString('{"header": "Set-Cookie: session_id=\\"my_secret\\"; Path=/; HttpOnly"}')
        );
        self::assertSame(
            'Set-Cookie: ***; X-Api-Key: ***',
            $sanitizer->sanitizeString('Set-Cookie: session_id="my_secret"; X-Api-Key: sk_123')
        );
        self::assertSame(
            'Authorization: ***',
            $sanitizer->sanitizeString('Authorization: Digest username="Mufasa", realm="test", response="secret_hash"')
        );
        self::assertSame(
            'Authorization: ***',
            $sanitizer->sanitizeString('Authorization: Digest username="Mufasa", realm="http-auth@example.org", uri="/dir/index.html", algorithm=SHA-256, nonce="7ypf/xlj9", nc=00000001, cnonce="f2/wE4", qop=auth, response="secret_hash"')
        );
        self::assertSame(
            'Authorization: ***; X-Api-Key: ***',
            $sanitizer->sanitizeString('Authorization: Digest username="Mufasa", realm="test", response="secret_hash"; X-Api-Key: sk_123')
        );
        self::assertSame(
            '{"header": "Authorization: ***"}',
            $sanitizer->sanitizeString('{"header": "Authorization: Digest username=\\"Mufasa\\", realm=\\"test\\", response=\\"secret_hash\\""}')
        );
        self::assertSame(
            'Authorization: ***, failed to connect',
            $sanitizer->sanitizeString('Authorization: Digest username="Mufasa", response="secret_hash", failed to connect')
        );
        self::assertSame(
            '{"dsn":"postgres://admin:***@db.internal:5432/app","email":"alice@example.com"}',
            $sanitizer->sanitizeString('{"dsn":"postgres://admin:supersecret@db.internal:5432/app","email":"alice@example.com"}')
        );
        self::assertSame(
            '{"X-Api-Key": "***", "X-Auth-Token": "***", "Set-Cookie": "***"}',
            $sanitizer->sanitizeString('{"X-Api-Key": "sk_live_123", "X-Auth-Token": "tok_secret", "Set-Cookie": "session_id=abc123; HttpOnly"}')
        );
        self::assertSame(
            "['X-Api-Key' => '***', 'X-Auth-Token' => '***']",
            $sanitizer->sanitizeString("['X-Api-Key' => 'sk_live_123', 'X-Auth-Token' => 'tok_secret']")
        );
    }

    public function testSanitizeStringMasksQuotedSensitiveHeaderNamesWithoutSensitiveFields(): void
    {
        $sanitizer = new Sanitizer([], ['authorization', 'cookie', 'set-cookie', 'x-api-key', 'x-auth-token']);

        self::assertSame(
            '{"Authorization": "***", "Cookie": "***", "Set-Cookie": "***", "X-Api-Key": "***", "X-Auth-Token": "***", "user": "alice"}',
            $sanitizer->sanitizeString('{"Authorization": "Bearer eyJ.payload.sig", "Cookie": "session_id=abc123", "Set-Cookie": "session_id=abc123; HttpOnly", "X-Api-Key": "sk_live_123", "X-Auth-Token": "tok_secret", "user": "alice"}')
        );
        self::assertSame(
            "['Authorization' => '***', 'Cookie' => '***', 'X-Api-Key' => '***']",
            $sanitizer->sanitizeString("['Authorization' => 'Bearer eyJ.payload.sig', 'Cookie' => 'session_id=abc123', 'X-Api-Key' => 'sk_live_123']")
        );
    }

    public function testSanitizeStringMasksJsonEscapedQuotedValuesAndPreservesValidJson(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'api_key']);

        $cases = [
            [
                ['sql' => 'SELECT * FROM users WHERE password="super_secret"'],
                ['sql' => 'SELECT * FROM users WHERE password="***"'],
            ],
            [
                ['sql' => 'SELECT * FROM users WHERE password="my\\"secret"'],
                ['sql' => 'SELECT * FROM users WHERE password="***"'],
            ],
            [
                ['sql' => 'SELECT * FROM users WHERE password="secret\\\\"'],
                ['sql' => 'SELECT * FROM users WHERE password="***"'],
            ],
            [
                ['header' => 'X-Api-Key: "sk_123"'],
                ['header' => 'X-Api-Key: "***"'],
            ],
            [
                ['message' => 'Failed with password: "my-secret"'],
                ['message' => 'Failed with password: "***"'],
            ],
            [
                ['header' => 'Set-Cookie: "my_secret"'],
                ['header' => 'Set-Cookie: ***'],
            ],
        ];

        foreach ($cases as $case) {
            $encoded = json_encode($case[0]);
            self::assertIsString($encoded);

            $sanitized = $sanitizer->sanitizeString($encoded);
            $expected = json_encode($case[1]);
            self::assertIsString($expected);

            self::assertSame($expected, $sanitized);
            self::assertSame($case[1], json_decode($sanitized, true));
        }
    }

    public function testSanitizeStringMasksEscapedUrlPasswordsFromJsonEncode(): void
    {
        $sanitizer = new Sanitizer(['password']);

        $postgresJson = json_encode([
            'dsn' => 'postgres://admin:supersecret@db.internal:5432/app',
            'email' => 'alice@example.com',
        ]);
        self::assertIsString($postgresJson);
        self::assertStringContainsString(':\\/\\/', $postgresJson);

        $sanitizedPostgres = $sanitizer->sanitizeString($postgresJson);
        self::assertSame(
            '{"dsn":"postgres:\/\/admin:***@db.internal:5432\/app","email":"alice@example.com"}',
            $sanitizedPostgres
        );
        self::assertSame(
            [
                'dsn' => 'postgres://admin:***@db.internal:5432/app',
                'email' => 'alice@example.com',
            ],
            json_decode($sanitizedPostgres, true)
        );

        $redisJson = json_encode(['dsn' => 'redis://:redis_secret@cache.internal:6379/0']);
        self::assertIsString($redisJson);
        self::assertSame(
            '{"dsn":"redis:\/\/:***@cache.internal:6379\/0"}',
            $sanitizer->sanitizeString($redisJson)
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
            'Missing cookie: please enable cookies',
            'Secret configuration missing',
            'Assertion failed: password == expected',
            'RuntimeException: Failed to connect to https://example.com/users/alice@example.com',
            '{"url":"https://example.com","email":"alice@example.com"}',
            '{"url":"https://example.com:8443","email":"alice@example.com"}',
            'https://example.com:8443?email=alice@example.com',
            'https://example.com?time=12:30&email=alice@example.com',
            '(https://example.com:8443), contact: alice@example.com',
            '{"url":"https:\/\/example.com:8443\/users\/alice@example.com"}',
            '{"url":"https:\/\/example.com:8443","email":"alice@example.com"}',
            '{"url":"https:\/\/example.com\/users\/alice@example.com"}',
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
        self::assertSame(
            'redis://:***@cache.internal:6379/0?token=***&page=1',
            $sanitizer->sanitizeUrl('redis://:redis_secret@cache.internal:6379/0?token=abc&page=1')
        );
        self::assertSame(
            'https://example.com:8443?email=alice@example.com',
            $sanitizer->sanitizeUrl('https://example.com:8443?email=alice@example.com')
        );
        self::assertSame(
            'https://example.com?time=12:30&email=alice@example.com',
            $sanitizer->sanitizeUrl('https://example.com?time=12:30&email=alice@example.com')
        );
        self::assertSame(
            'https://example.com:8443#alice@example.com',
            $sanitizer->sanitizeUrl('https://example.com:8443#alice@example.com')
        );
    }

    public function testSanitizeUrlMasksEmbeddedSecretsInQueryValuesAndFragments(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        self::assertSame(
            'https://example.com/reset?password=***&token=***&page=2',
            $sanitizer->sanitizeUrl('https://example.com/reset?password=pass-secret&token=tok-secret&page=2')
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?token=***&page=2',
            $sanitizer->sanitizeUrl('https://example.com/login?redirect=https://app.example.com/cb?token=nested-tok&page=2')
        );
        self::assertSame(
            'https://example.com/login?redirect=https://admin:***@app.example.com/cb?password=***&page=2',
            $sanitizer->sanitizeUrl('https://example.com/login?redirect=https://admin:nested-pass@app.example.com/cb?password=nested-pw&page=2')
        );
        self::assertSame(
            'https://example.com/reset?a=1;token=***;password=***',
            $sanitizer->sanitizeUrl('https://example.com/reset?a=1;token=semi-tok;password=semi-pass')
        );
        self::assertSame(
            'https://example.com/cb#token=***&password=***&state=ok',
            $sanitizer->sanitizeUrl('https://example.com/cb#token=frag-tok&password=frag-pass&state=ok')
        );
        self::assertSame(
            'https://example.com/cb?page=1#token=***&password=***',
            $sanitizer->sanitizeUrl('https://example.com/cb?page=1#token=frag-tok2&password=frag-pass2')
        );
        self::assertSame(
            'https://example.com/app#/reset?token=***&password=***&page=1',
            $sanitizer->sanitizeUrl('https://example.com/app#/reset?token=hash-tok&password=hash-pass&page=1')
        );
        self::assertSame(
            'https://example.com/reset?page=&token=***#',
            $sanitizer->sanitizeUrl('https://example.com/reset?page=&token=trailing-tok#')
        );
        self::assertSame(
            'https://example.com/reset?',
            $sanitizer->sanitizeUrl('https://example.com/reset?')
        );
    }

    public function testSanitizeUrlMasksPercentEncodedNestedUrlsAndSecretsInQueryValues(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        $encodedNested = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3Dnested-tok%26password%3Dnested-pass&page=2'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3D%2A%2A%2A%26password%3D%2A%2A%2A&page=2',
            $encodedNested
        );
        self::assertStringNotContainsString('nested-tok', $encodedNested);
        self::assertStringNotContainsString('nested-pass', $encodedNested);

        $encodedCredentials = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Anested-pass%40app.example.com%2Fcb%3Ftoken%3Dnested-tok'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb%3Ftoken%3D%2A%2A%2A',
            $encodedCredentials
        );
        self::assertStringNotContainsString('nested-pass', $encodedCredentials);
        self::assertStringNotContainsString('nested-tok', $encodedCredentials);

        self::assertSame(
            'https://example.com/login?payload=%7B%22password%22%3A%22%2A%2A%2A%22%2C%22user%22%3A%22alice%22%7D',
            $sanitizer->sanitizeUrl(
                'https://example.com/login?payload=%7B%22password%22%3A%22nested-json-pass%22%2C%22user%22%3A%22alice%22%7D'
            )
        );
        self::assertSame(
            'https://example.com/login?header=Authorization%3A%20%2A%2A%2A',
            $sanitizer->sanitizeUrl(
                'https://example.com/login?header=Authorization%3A+Bearer+nested-jwt-secret'
            )
        );
        $partiallyEncodedNested = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https://app.example.com/cb?page=1%26token%3Dnested-tok'
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?page=1%26token%3D%2A%2A%2A',
            $partiallyEncodedNested
        );
        self::assertStringNotContainsString('nested-tok', $partiallyEncodedNested);
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fpage%3D2%26lang%3Den&label=hello%20world&user%5Bname%5D=alice',
            $sanitizer->sanitizeUrl(
                'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fpage%3D2%26lang%3Den&label=hello%20world&user%5Bname%5D=alice'
            )
        );

        $customMaskSanitizer = new Sanitizer(['password', 'token'], ['authorization', 'cookie'], '[REDACTED]');
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb/foo%20bar?token=[REDACTED]',
            $customMaskSanitizer->sanitizeUrl(
                'https://example.com/login?redirect=https://app.example.com/cb/foo%20bar?token=nested-tok'
            )
        );
    }

    public function testSanitizeUrlMasksSecretsInQueryPairsWithoutEqualsAndBeforeFirstEquals(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        self::assertSame(
            'https://example.com/reset?flag;token=***;password=***',
            $sanitizer->sanitizeUrl('https://example.com/reset?flag;token=semi-tok;password=semi-pass')
        );
        self::assertSame(
            'https://example.com/reset?{"password":"***"}',
            $sanitizer->sanitizeUrl('https://example.com/reset?{"password":"secret"}')
        );
        self::assertSame(
            'https://example.com/reset?%7B%22password%22%3A%22%2A%2A%2A%22%7D',
            $sanitizer->sanitizeUrl('https://example.com/reset?%7B%22password%22%3A%22secret%22%7D')
        );
        self::assertSame(
            'https://example.com/reset?flag%3Btoken=%2A%2A%2A',
            $sanitizer->sanitizeUrl('https://example.com/reset?flag%3Btoken=semi-tok')
        );
        self::assertSame(
            'https://example.com/app#/reset/token=***',
            $sanitizer->sanitizeUrl('https://example.com/app#/reset/token=hash-tok')
        );
        self::assertSame(
            'https://example.com/app#{"password":"***","flag":"a=1"}',
            $sanitizer->sanitizeUrl('https://example.com/app#{"password":"secret","flag":"a=1"}')
        );
        self::assertSame(
            'https://example.com/reset?flag&page=2&time=12:30&email=alice@example.com&user%5Bpassword%5D=***',
            $sanitizer->sanitizeUrl(
                'https://example.com/reset?flag&page=2&time=12:30&email=alice@example.com&user%5Bpassword%5D=secret'
            )
        );
    }

    public function testSanitizeUrlDoesNotExposeAlreadyMaskedSecretsContainingPercentEncodedDelimiters(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        $withSpace = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https://app.example.com/cb?password=my%20secret'
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?password=***',
            $withSpace
        );
        self::assertStringNotContainsString('secret', $withSpace);

        $withPlusAndEquals = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https://app.example.com/cb?token=YWJj+ZGVm%3D%3D'
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?token=***',
            $withPlusAndEquals
        );
        self::assertStringNotContainsString('ZGVm', $withPlusAndEquals);

        $withComma = $sanitizer->sanitizeUrl(
            'https://example.com/reset?flag;password=part1%2Cpart2'
        );
        self::assertSame(
            'https://example.com/reset?flag;password=***',
            $withComma
        );
        self::assertStringNotContainsString('part2', $withComma);

        $partWithHeaderSpace = $sanitizer->sanitizeUrl(
            'https://example.com/reset?x-api-key:part1%20part2'
        );
        self::assertSame(
            'https://example.com/reset?x-api-key:***',
            $partWithHeaderSpace
        );
        self::assertStringNotContainsString('part2', $partWithHeaderSpace);

        $partWithJsonQuote = $sanitizer->sanitizeUrl(
            'https://example.com/reset?{"password":"part1%22part2"}'
        );
        self::assertSame(
            'https://example.com/reset?{"password":"***"}',
            $partWithJsonQuote
        );
        self::assertStringNotContainsString('part2', $partWithJsonQuote);

        $encodedKeyWithNestedSecret = $sanitizer->sanitizeUrl(
            'https://example.com/reset?user%5Bnote%5D=https://app.example.com/cb?password=part1%20part2'
        );
        self::assertSame(
            'https://example.com/reset?user%5Bnote%5D=https://app.example.com/cb?password=***',
            $encodedKeyWithNestedSecret
        );
        self::assertStringNotContainsString('part2', $encodedKeyWithNestedSecret);

        $encodedKeyWithEncodedValue = $sanitizer->sanitizeUrl(
            'https://example.com/reset?flag%3Btoken=part1%20part2'
        );
        self::assertSame(
            'https://example.com/reset?flag%3Btoken=%2A%2A%2A',
            $encodedKeyWithEncodedValue
        );
        self::assertStringNotContainsString('part2', $encodedKeyWithEncodedValue);

        $customMaskSanitizer = new Sanitizer(['password', 'token'], ['authorization', 'cookie'], '[REDACTED]');
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb/foo%20bar?password=[REDACTED]',
            $customMaskSanitizer->sanitizeUrl(
                'https://example.com/login?redirect=https://app.example.com/cb/foo%20bar?password=my%20secret'
            )
        );
        self::assertSame(
            'https://example.com/reset?{"password":"[REDACTED]","note":"hello%20world"}',
            $customMaskSanitizer->sanitizeUrl(
                'https://example.com/reset?{"password":"part1%22part2","note":"hello%20world"}'
            )
        );

        $percentMaskSanitizer = new Sanitizer(['password', 'token'], ['authorization', 'cookie'], '%REDACTED%');
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?password=%REDACTED%',
            $percentMaskSanitizer->sanitizeUrl(
                'https://example.com/login?redirect=https://app.example.com/cb?password=my%20secret'
            )
        );
    }

    public function testSanitizeUrlMasksPercentEncodedNestedUrlsWithSpacesAndSpecialCharacters(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        $commaSecret = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3Dpass%2C123%26page%3D1'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3D%2A%2A%2A%26page%3D1',
            $commaSecret
        );
        self::assertStringNotContainsString('pass%2C', $commaSecret);
        self::assertStringNotContainsString('123', $commaSecret);

        $spaceSecret = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3Dmy%20secret%26page%3D1'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3D%2A%2A%2A%26page%3D1',
            $spaceSecret
        );
        self::assertStringNotContainsString('secret', $spaceSecret);

        $plusSecret = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3Dabc+def%26page%3D1'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3D%2A%2A%2A%26page%3D1',
            $plusSecret
        );
        self::assertStringNotContainsString('def', $plusSecret);

        $userInfoCommaSecret = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Apass%2C123%40app.example.com%2Fcb'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb',
            $userInfoCommaSecret
        );
        self::assertStringNotContainsString('pass', $userInfoCommaSecret);
        self::assertStringNotContainsString('123', $userInfoCommaSecret);

        $relativeQueryUrl = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=%2Fcb%3Fpassword%3Dmy%20secret%26page%3D1'
        );
        self::assertSame(
            'https://example.com/login?redirect=%2Fcb%3Fpassword%3D%2A%2A%2A%26page%3D1',
            $relativeQueryUrl
        );
        self::assertStringNotContainsString('secret', $relativeQueryUrl);

        $relativeFragmentUrl = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=%2Fapp%23token%3Dpass%2C123%26state%3Dok'
        );
        self::assertSame(
            'https://example.com/login?redirect=%2Fapp%23token%3D%2A%2A%2A%26state%3Dok',
            $relativeFragmentUrl
        );
        self::assertStringNotContainsString('pass', $relativeFragmentUrl);
        self::assertStringNotContainsString('123', $relativeFragmentUrl);

        $twoLevelNestedUrl = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fnext%3Dhttps%253A%252F%252Finner.example.com%252Fcb%253Fpassword%253Dpass%252C123%2526page%253D1'
        );
        self::assertSame(
            'https://example.com/login?redirect=https%3A%2F%2Fapp.example.com%2Fcb%3Fnext%3Dhttps%253A%252F%252Finner.example.com%252Fcb%253Fpassword%253D%252A%252A%252A%2526page%253D1',
            $twoLevelNestedUrl
        );
        self::assertStringNotContainsString('pass%252C', $twoLevelNestedUrl);
        self::assertStringNotContainsString('123', $twoLevelNestedUrl);

        $jsonContainingUrl = $sanitizer->sanitizeUrl(
            'https://example.com/login?payload=%7B%22redirect%22%3A%22https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3Dsecret%22%2C%22user%22%3A%22alice%22%7D'
        );
        self::assertSame(
            'https://example.com/login?payload=%7B%22redirect%22%3A%22https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3D%2A%2A%2A%22%2C%22user%22%3A%22alice%22%7D',
            $jsonContainingUrl
        );

        $customMaskSanitizer = new Sanitizer(['password', 'token'], ['authorization', 'cookie'], '[REDACTED]');
        self::assertSame(
            'https://example.com/reset?user%5Bnote%5D=https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3D%5BREDACTED%5D%26page%3D1',
            $customMaskSanitizer->sanitizeUrl(
                'https://example.com/reset?user%5Bnote%5D=https%3A%2F%2Fapp.example.com%2Fcb%3Fpassword%3Dpart1%20part2%26page%3D1'
            )
        );
    }

    public function testSanitizeUrlMasksPercentEncodedUserinfoPasswordsWithSpecialCharacters(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        $cases = [
            [
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Amy%20secret%40app.example.com%2Fcb',
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb',
                ['my%20secret', 'secret'],
            ],
            [
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Amy+secret%40app.example.com%2Fcb',
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb',
                ['my+secret', 'secret'],
            ],
            [
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Apass%40123%40app.example.com%2Fcb',
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb',
                ['pass', '123'],
            ],
            [
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Apass%2F123%40app.example.com%2Fcb',
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb',
                ['pass', '123'],
            ],
            [
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Apass%3F123%40app.example.com%2Fcb%3Ftoken%3Dnested-tok',
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb%3Ftoken%3D%2A%2A%2A',
                ['pass', '123', 'nested-tok'],
            ],
            [
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3Apass%23123%40app.example.com%2Fcb%3Ftoken%3Dnested-tok',
                'https://example.com/login?redirect=https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb%3Ftoken%3D%2A%2A%2A',
                ['pass', '123', 'nested-tok'],
            ],
            [
                'https://example.com/login?https%3A%2F%2Fadmin%3Amy%20secret%40app.example.com%2Fcb',
                'https://example.com/login?https%3A%2F%2Fadmin%3A%2A%2A%2A%40app.example.com%2Fcb',
                ['secret'],
            ],
            [
                'https://example.com/login?redirect=redis%3A%2F%2F%3Apass%2F123%40cache.internal%3A6379%2F0',
                'https://example.com/login?redirect=redis%3A%2F%2F%3A%2A%2A%2A%40cache.internal%3A6379%2F0',
                ['pass', '123'],
            ],
        ];

        foreach ($cases as $case) {
            $sanitized = $sanitizer->sanitizeUrl($case[0]);
            self::assertSame($case[1], $sanitized);
            foreach ($case[2] as $leakedFragment) {
                self::assertStringNotContainsString($leakedFragment, $sanitized);
            }
        }

        $safeUrls = [
            'https://example.com/login?redirect=https%3A%2F%2Fexample.com%3A8443%2Fusers%2Falice%40example.com',
            'https://example.com/login?redirect=https%3A%2F%2Fexample.com%3A8443%3Femail%3Dalice%40example.com',
            'https://example.com/login?redirect=https%3A%2F%2Fexample.com%3A8443%23alice%40example.com',
            'https://example.com/login?redirect=https%3A%2F%2F%5B2001%3Adb8%3A%3A1%5D%3A8443%2Fusers%2Falice%40example.com',
        ];

        foreach ($safeUrls as $safeUrl) {
            self::assertSame($safeUrl, $sanitizer->sanitizeUrl($safeUrl));
        }
    }

    public function testSanitizeUrlMasksUnencodedNestedUrlsWithSpecialCharactersInSecrets(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        $commaNested = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=https://app.example.com/cb?password=pass,123&page=2'
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?password=***&page=2',
            $commaNested
        );
        self::assertStringNotContainsString('pass,', $commaNested);
        self::assertStringNotContainsString('123', $commaNested);

        $parenRelativeNested = $sanitizer->sanitizeUrl(
            'https://example.com/login?redirect=/cb?token=tok)secret&page=2'
        );
        self::assertSame(
            'https://example.com/login?redirect=/cb?token=***&page=2',
            $parenRelativeNested
        );
        self::assertStringNotContainsString('secret', $parenRelativeNested);

        $quoteNested = $sanitizer->sanitizeUrl(
            "https://example.com/login?redirect=https://app.example.com/cb?password=pass'123&page=2"
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?password=***&page=2',
            $quoteNested
        );
        self::assertStringNotContainsString('123', $quoteNested);

        $spaFragmentNested = $sanitizer->sanitizeUrl(
            'https://example.com/app#/login?redirect=https://app.example.com/cb?password=pass,123'
        );
        self::assertSame(
            'https://example.com/app#/login?redirect=https://app.example.com/cb?password=***',
            $spaFragmentNested
        );
        self::assertStringNotContainsString('123', $spaFragmentNested);

        $wholePairUrl = $sanitizer->sanitizeUrl(
            'https://example.com/login?https://app.example.com/cb?password=pass,123&page=2'
        );
        self::assertSame(
            'https://example.com/login?https://app.example.com/cb?password=***&page=2',
            $wholePairUrl
        );
        self::assertStringNotContainsString('123', $wholePairUrl);

        $queryPartUrl = $sanitizer->sanitizeUrl(
            'https://example.com/login?https://admin:pass,123@app.example.com/cb'
        );
        self::assertSame(
            'https://example.com/login?https://admin:***@app.example.com/cb',
            $queryPartUrl
        );
        self::assertStringNotContainsString('123', $queryPartUrl);

        $customMaskSanitizer = new Sanitizer(['password', 'token'], ['authorization', 'cookie'], '[REDACTED]');
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?password=[REDACTED]&page=2',
            $customMaskSanitizer->sanitizeUrl(
                'https://example.com/login?redirect=https://app.example.com/cb?password=pass,123&page=2'
            )
        );
    }

    public function testSanitizeUrlDoesNotDoubleEncodeValueOrSplitEncodedKeyEqualsInQueryPairs(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        self::assertSame(
            'https://example.com/reset?x-api-key%3A%2A%2A%2A%20note=hello%20world',
            $sanitizer->sanitizeUrl('https://example.com/reset?x-api-key%3Asecret%20note=hello%20world')
        );

        self::assertSame(
            'https://example.com/reset?x-api-key%3A%2A%2A%2A%20note=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3D%2A%2A%2A',
            $sanitizer->sanitizeUrl(
                'https://example.com/reset?x-api-key%3Asecret%20note=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3Dnested-tok'
            )
        );

        self::assertSame(
            'https://example.com/reset?password%3D%2A%2A%2A%20note=hello%20world',
            $sanitizer->sanitizeUrl('https://example.com/reset?password%3Dsecret%20note=hello%20world')
        );

        self::assertSame(
            'https://example.com/reset?flag%3D1%3Btoken=%2A%2A%2A',
            $sanitizer->sanitizeUrl('https://example.com/reset?flag%3D1%3Btoken=semi-tok')
        );

        self::assertSame(
            'https://example.com/reset?a%3D1%20x-api-key%3A%2A%2A%2A%20note=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3D%2A%2A%2A',
            $sanitizer->sanitizeUrl(
                'https://example.com/reset?a%3D1%20x-api-key%3Asecret%20note=https%3A%2F%2Fapp.example.com%2Fcb%3Ftoken%3Dnested-tok'
            )
        );
    }

    public function testSanitizeUrlMasksPlusEncodedSecretsInQueryAndFragmentWithoutPercentEncoding(): void
    {
        $sanitizer = new Sanitizer(['password', 'token']);

        $cases = [
            [
                'https://example.com/login?header=Authorization:+Bearer+nested-jwt-secret',
                'https://example.com/login?header=Authorization%3A%20%2A%2A%2A',
                ['nested-jwt-secret'],
            ],
            [
                'https://example.com/login?header=Cookie:+session_id=abc123;+theme=dark',
                'https://example.com/login?header=Cookie:***',
                ['abc123', 'session_id'],
            ],
            [
                'https://example.com/login?header=Cookie+:+session_id=abc123;+theme=dark',
                'https://example.com/login?header=Cookie%20%3A%20%2A%2A%2A',
                ['abc123', 'session_id'],
            ],
            [
                'https://example.com/login?header=Set-Cookie:+session_id=abc123',
                'https://example.com/login?header=Set-Cookie:***',
                ['abc123', 'session_id'],
            ],
            [
                'https://example.com/login?header=Set-Cookie+:+session_id=abc123',
                'https://example.com/login?header=Set-Cookie%20%3A%20%2A%2A%2A',
                ['abc123', 'session_id'],
            ],
            [
                'https://example.com/login?note=password+=+my-secret',
                'https://example.com/login?note=password%20%3D%20%2A%2A%2A',
                ['my-secret'],
            ],
            [
                'https://example.com/login?note=password:+"my-secret"',
                'https://example.com/login?note=password%3A%20%22%2A%2A%2A%22',
                ['my-secret'],
            ],
            [
                'https://example.com/login?user%5Bheader%5D=Authorization:+Bearer+nested-jwt-secret',
                'https://example.com/login?user%5Bheader%5D=Authorization%3A%20%2A%2A%2A',
                ['nested-jwt-secret'],
            ],
            [
                'https://example.com/login?Authorization:+Bearer+nested-jwt-secret',
                'https://example.com/login?Authorization%3A%20%2A%2A%2A',
                ['nested-jwt-secret'],
            ],
            [
                'https://example.com/login#Authorization:+Bearer+nested-jwt-secret',
                'https://example.com/login#Authorization%3A%20%2A%2A%2A',
                ['nested-jwt-secret'],
            ],
            [
                'https://example.com/login#header=Authorization:+Bearer+nested-jwt-secret',
                'https://example.com/login#header=Authorization%3A%20%2A%2A%2A',
                ['nested-jwt-secret'],
            ],
            [
                'https://example.com/login?Authorization:+Digest+username="alice%20smith",+response=secret_hash',
                'https://example.com/login?Authorization%3A%20%2A%2A%2A',
                ['alice', 'smith', 'secret_hash'],
            ],
            [
                'https://example.com/login?Authorization:+Digest+username=alice,+response=secret_hash',
                'https://example.com/login?Authorization%3A%20%2A%2A%2A',
                ['alice', 'secret_hash'],
            ],
            [
                'https://example.com/login?Authorization:+Digest+username=alice%20smith',
                'https://example.com/login?Authorization%3A%20%2A%2A%2A',
                ['alice', 'smith'],
            ],
            [
                'https://example.com/login?Authorization:+Bearer+secret+note=hello+world',
                'https://example.com/login?Authorization%3A%20%2A%2A%2A%20note=hello+world',
                ['secret'],
            ],
            [
                'https://example.com/login?Authorization:+Bearer+tok=123',
                'https://example.com/login?Authorization%3A%20%2A%2A%2A',
                ['tok', '123'],
            ],
            [
                'https://example.com/login?flag+password+=+my-secret',
                'https://example.com/login?flag+password+=%2A%2A%2A',
                ['my-secret'],
            ],
        ];

        foreach ($cases as $case) {
            $sanitized = $sanitizer->sanitizeUrl($case[0]);
            self::assertSame($case[1], $sanitized);
            foreach ($case[2] as $leakedFragment) {
                self::assertStringNotContainsString($leakedFragment, $sanitized);
            }
        }

        $safeUrls = [
            'https://example.com/search?q=c++&tag=foo+bar',
            'https://example.com/search?foo+bar=baz+qux#section+1',
            'https://example.com/login?redirect=https://app.example.com/cb/foo+bar?page=1+2',
        ];

        foreach ($safeUrls as $safeUrl) {
            self::assertSame($safeUrl, $sanitizer->sanitizeUrl($safeUrl));
        }

        $plusMaskSanitizer = new Sanitizer(
            ['password', 'token'],
            ['authorization', 'cookie', 'set-cookie', 'x-api-key', 'x-auth-token'],
            '[+REDACTED+]'
        );
        self::assertSame(
            'https://example.com/login?redirect=https://app.example.com/cb?password=[+REDACTED+]',
            $plusMaskSanitizer->sanitizeUrl(
                'https://example.com/login?redirect=https://app.example.com/cb?password=my+secret'
            )
        );
        self::assertSame(
            'https://example.com/login?header=Authorization%3A%20%5B%2BREDACTED%2B%5D',
            $plusMaskSanitizer->sanitizeUrl(
                'https://example.com/login?header=Authorization:+Bearer+nested-jwt-secret'
            )
        );
        self::assertSame(
            'https://example.com/search?q=c++&tag=foo+bar',
            $plusMaskSanitizer->sanitizeUrl('https://example.com/search?q=c++&tag=foo+bar')
        );
    }

    public function testSanitizeStringHandlesLargeQuotedSecretsWithoutPcreFailure(): void
    {
        $sanitizer = new Sanitizer(['password']);
        $longDoubleQuoted = '{"password": "' . str_repeat('a', 50000) . '\\"' . str_repeat('b', 50000) . '", "user": "alice"}';
        $longSingleQuoted = "['password' => '" . str_repeat('c', 50000) . "\\'" . str_repeat('d', 50000) . "', 'user' => 'alice']";

        self::assertSame('{"password": "***", "user": "alice"}', $sanitizer->sanitizeString($longDoubleQuoted));
        self::assertSame("['password' => '***', 'user' => 'alice']", $sanitizer->sanitizeString($longSingleQuoted));
    }

    public function testSanitizeContextMasksObjectsJsonSerializableStringableAndCycles(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'ssn']);

        $dto = new stdClass();
        $dto->password = 'dto-secret';
        $dto->name = 'alice';
        $dto->url = 'https://api.test?token=dto-tok';

        $jsonObject = new class() implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return [
                    'token' => 'json-secret',
                    'nested' => ['ssn' => '123-45-6789'],
                    'safe' => 'ok',
                ];
            }
        };

        $stringable = new class() {
            public function __toString(): string
            {
                return 'https://api.test?token=str-secret';
            }
        };

        $cyclic = new stdClass();
        $cyclic->password = 'cycle-secret';
        $cyclic->self = $cyclic;

        $result = $sanitizer->sanitizeContext([
            'dto' => $dto,
            'dto_copy' => $dto,
            'json' => $jsonObject,
            'stringable' => $stringable,
            'cyclic' => $cyclic,
        ]);

        self::assertSame('***', $result['dto']['password']);
        self::assertSame('alice', $result['dto']['name']);
        self::assertSame('https://api.test?token=***', $result['dto']['url']);
        self::assertSame('***', $result['dto_copy']['password']);
        self::assertSame('alice', $result['dto_copy']['name']);
        self::assertSame('***', $result['json']['token']);
        self::assertSame('***', $result['json']['nested']['ssn']);
        self::assertSame('ok', $result['json']['safe']);
        self::assertSame('https://api.test?token=***', $result['stringable']);
        self::assertSame('***', $result['cyclic']['password']);
        self::assertSame('[Circular]', $result['cyclic']['self']);

        $encoded = json_encode($result);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('dto-secret', $encoded);
        self::assertStringNotContainsString('dto-tok', $encoded);
        self::assertStringNotContainsString('json-secret', $encoded);
        self::assertStringNotContainsString('123-45-6789', $encoded);
        self::assertStringNotContainsString('str-secret', $encoded);
        self::assertStringNotContainsString('cycle-secret', $encoded);
    }

    public function testSanitizeStringFailsClosedOnPcreError(): void
    {
        $sanitizer = new Sanitizer(['password'], ['authorization', 'cookie'], '[REDACTED]');
        $input = 'https://user:aaaaa https://admin:supersecret@example.com/path';

        self::assertSame(
            'https://user:aaaaa https://admin:[REDACTED]@example.com/path',
            $sanitizer->sanitizeString($input)
        );

        $previousLimit = ini_set('pcre.backtrack_limit', '1');

        try {
            $sanitizedString = $sanitizer->sanitizeString($input);
            $sanitizedUrl = $sanitizer->sanitizeUrl($input);
            $lastError = preg_last_error();
        } finally {
            if ($previousLimit !== false) {
                ini_set('pcre.backtrack_limit', $previousLimit);
            }
        }

        self::assertSame(PREG_BACKTRACK_LIMIT_ERROR, $lastError);
        self::assertSame('[REDACTED]', $sanitizedString);
        self::assertSame('[REDACTED]', $sanitizedUrl);
    }

    public function testSanitizeContextMasksObjectsWhenJsonSerializeOrToStringThrows(): void
    {
        $sanitizer = new Sanitizer(['password'], ['authorization', 'cookie'], '[REDACTED]');

        $throwingJson = new class() implements JsonSerializable {
            public function jsonSerialize(): array
            {
                throw new RuntimeException('jsonSerialize failed');
            }
        };

        $throwingStringable = new class() {
            public function __toString(): string
            {
                throw new Error('__toString failed');
            }
        };

        $result = $sanitizer->sanitizeContext([
            'throwing_json' => $throwingJson,
            'throwing_stringable' => $throwingStringable,
            'password' => 'secret-value',
            'safe' => 'ok',
        ]);

        self::assertSame('[REDACTED]', $result['throwing_json']);
        self::assertSame('[REDACTED]', $result['throwing_stringable']);
        self::assertSame('[REDACTED]', $result['password']);
        self::assertSame('ok', $result['safe']);
    }

    public function testSanitizeContextSerializesThrowableWithoutLeakingTraceArgs(): void
    {
        $sanitizer = new Sanitizer(['password', 'token', 'ssn']);
        $exception = $this->createExceptionWithSensitiveTraceArgs(
            'alice',
            'super-secret-pass',
            '123-45-6789'
        );

        $result = $sanitizer->sanitizeContext([
            'exception' => $exception,
            'error' => new Error('Failed for token=err-secret-tok', 500),
        ]);

        self::assertIsArray($result['exception']);
        self::assertSame(RuntimeException::class, $result['exception']['type']);
        self::assertSame('Login failed with password=***', $result['exception']['message']);
        self::assertSame(401, $result['exception']['code']);
        self::assertSame($exception->getFile(), $result['exception']['file']);
        self::assertSame($exception->getLine(), $result['exception']['line']);
        self::assertArrayNotHasKey('trace', $result['exception']);

        self::assertIsArray($result['exception']['previous']);
        self::assertSame(RuntimeException::class, $result['exception']['previous']['type']);
        self::assertSame('Previous failure token=***', $result['exception']['previous']['message']);

        self::assertIsArray($result['error']);
        self::assertSame(Error::class, $result['error']['type']);
        self::assertSame('Failed for token=***', $result['error']['message']);
        self::assertSame(500, $result['error']['code']);

        $encoded = json_encode($result);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('super-secret-pass', $encoded);
        self::assertStringNotContainsString('super-secret-pa', $encoded);
        self::assertStringNotContainsString('123-45-6789', $encoded);
        self::assertStringNotContainsString('prev-secret-tok', $encoded);
        self::assertStringNotContainsString('err-secret-tok', $encoded);
        self::assertStringNotContainsString('createExceptionWithSensitiveTraceArgs', $encoded);
    }

    private function createExceptionWithSensitiveTraceArgs(
        string $username,
        string $password,
        string $ssn
    ): RuntimeException {
        $previous = new RuntimeException('Previous failure token=prev-secret-tok', 502);

        return new RuntimeException('Login failed with password=' . $password, 401, $previous);
    }
}
