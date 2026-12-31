<?php

declare(strict_types=1);

namespace DuckBug\Tests\Unit\HttpClient;

use DuckBug\HttpClient\HttpClient;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;

/**
 * @internal
 */
final class HttpClientEncodingTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    public function testEncodePayloadReplacesInvalidUtf8BytesInSingleEvent(): void
    {
        $payload = [
            'eventId' => '550e8400-e29b-41d4-a716-446655440000',
            'message' => "Broken \xB1\x31 utf8",
            'context' => [
                "bad\xFFkey" => "val\x80end",
                'valid' => 'Привет',
            ],
        ];

        $encoded = self::encodePayload($payload);

        self::assertIsString($encoded);

        /** @var mixed $decoded */
        $decoded = json_decode($encoded, true);
        self::assertSame(JSON_ERROR_NONE, json_last_error());
        self::assertIsArray($decoded);
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $decoded['eventId']);
        self::assertStringContainsString('Broken ', (string)$decoded['message']);
        self::assertStringContainsString(' utf8', (string)$decoded['message']);
        self::assertStringContainsString("\xEF\xBF\xBD", (string)$decoded['message']);
        self::assertSame('Привет', $decoded['context']['valid']);
        self::assertArrayHasKey("bad\xEF\xBF\xBDkey", $decoded['context']);
        self::assertSame("val\xEF\xBF\xBDend", $decoded['context']["bad\xEF\xBF\xBDkey"]);
    }

    /**
     * @throws ReflectionException
     */
    public function testEncodePayloadHandlesInvalidUtf8InsideBatch(): void
    {
        $batch = [
            [
                'eventId' => '550e8400-e29b-41d4-a716-446655440001',
                'message' => 'valid event',
            ],
            [
                'eventId' => '550e8400-e29b-41d4-a716-446655440002',
                'message' => "corrupted \xC3\x28 event",
            ],
        ];

        $encoded = self::encodePayload($batch);

        self::assertIsString($encoded);

        /** @var mixed $decoded */
        $decoded = json_decode($encoded, true);
        self::assertSame(JSON_ERROR_NONE, json_last_error());
        self::assertIsArray($decoded);
        self::assertCount(2, $decoded);
        self::assertSame('valid event', $decoded[0]['message']);
        self::assertStringContainsString("\xEF\xBF\xBD", (string)$decoded[1]['message']);
    }

    /**
     * @throws ReflectionException
     */
    public function testPhp71Utf8FallbackSanitizesAllInvalidSequencesAndRestoresSubstituteChar(): void
    {
        $originalSubstitute = mb_substitute_character();
        mb_substitute_character(0x3F);

        try {
            $payload = [
                'singleByte' => "a\x80b",
                'truncated' => "c\xE2\x82d",
                'overlong' => "e\xC0\xAFf",
                'surrogate' => "g\xED\xA0\x80h",
                'validUtf8' => "Привет \xF0\x9F\xA6\x86",
                'nested' => [
                    "key\xFF" => "val\xF5",
                ],
                'number' => 42,
            ];

            $sanitized = self::sanitizeUtf8($payload);
            $encoded = json_encode($sanitized);

            self::assertIsString($encoded);
            self::assertSame(JSON_ERROR_NONE, json_last_error());
            self::assertSame("Привет \xF0\x9F\xA6\x86", $sanitized['validUtf8']);
            self::assertSame(42, $sanitized['number']);
            self::assertStringContainsString("\xEF\xBF\xBD", (string)$sanitized['singleByte']);
            self::assertStringContainsString("\xEF\xBF\xBD", (string)$sanitized['truncated']);
            self::assertStringContainsString("\xEF\xBF\xBD", (string)$sanitized['overlong']);
            self::assertStringContainsString("\xEF\xBF\xBD", (string)$sanitized['surrogate']);
            self::assertArrayHasKey("key\xEF\xBF\xBD", $sanitized['nested']);
            self::assertSame(0x3F, mb_substitute_character());
        } finally {
            if (\is_int($originalSubstitute) || \is_string($originalSubstitute)) {
                mb_substitute_character($originalSubstitute);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @throws ReflectionException
     * @return string|false
     */
    private static function encodePayload(array $payload)
    {
        $method = new ReflectionMethod(HttpClient::class, 'encodePayload');
        $method->setAccessible(true);

        /** @var string|false $result */
        $result = $method->invoke(null, $payload);

        return $result;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @throws ReflectionException
     * @return array<array-key, mixed>
     */
    private static function sanitizeUtf8(array $payload): array
    {
        $method = new ReflectionMethod(HttpClient::class, 'sanitizeUtf8');
        $method->setAccessible(true);

        /** @var array<array-key, mixed> $result */
        $result = $method->invoke(null, $payload);

        return $result;
    }
}
