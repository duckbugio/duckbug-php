<?php

declare(strict_types=1);

namespace DuckBug\Tests\Unit\HttpClient;

use DuckBug\HttpClient\HttpClient;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use stdClass;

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
     * @throws ReflectionException
     */
    public function testPhp71Utf8FallbackSanitizesObjectsAndJsonSerializable(): void
    {
        $std = new stdClass();
        $badProperty = "bad\xFFprop";
        $std->{$badProperty} = "std\x80val";
        $std->valid = 'Привет';
        $std->empty = new stdClass();

        $plainObject = new class() {
            /** @var string */
            public $message = "plain\x80msg";

            /** @var string */
            private $secret = "private\x80ignored";
        };

        $shared = new stdClass();
        $shared->label = "shared\x80value";

        $serializable = new class($std) implements JsonSerializable {
            /** @var stdClass */
            private $nested;

            public function __construct(stdClass $nested)
            {
                $this->nested = $nested;
            }

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return [
                    "json\xFFkey" => "json\x80val",
                    'nested' => $this->nested,
                    'scalar' => new class() implements JsonSerializable {
                        public function jsonSerialize(): string
                        {
                            return "scalar\xF5str";
                        }
                    },
                ];
            }
        };

        $payload = [
            'std' => $std,
            'plain' => $plainObject,
            'serializable' => $serializable,
            'sharedFirst' => $shared,
            'sharedSecond' => $shared,
        ];

        $sanitized = self::sanitizeUtf8($payload);
        $encoded = json_encode($sanitized);

        self::assertIsString($encoded);
        self::assertSame(JSON_ERROR_NONE, json_last_error());
        self::assertStringContainsString('"empty":{}', $encoded);

        /** @var mixed $decoded */
        $decoded = json_decode($encoded, true);
        self::assertIsArray($decoded);
        self::assertSame("std\xEF\xBF\xBDval", $decoded['std']["bad\xEF\xBF\xBDprop"]);
        self::assertSame('Привет', $decoded['std']['valid']);
        self::assertSame([], $decoded['std']['empty']);
        self::assertSame("plain\xEF\xBF\xBDmsg", $decoded['plain']['message']);
        self::assertArrayNotHasKey('secret', $decoded['plain']);
        self::assertSame("json\xEF\xBF\xBDval", $decoded['serializable']["json\xEF\xBF\xBDkey"]);
        self::assertSame("std\xEF\xBF\xBDval", $decoded['serializable']['nested']["bad\xEF\xBF\xBDprop"]);
        self::assertSame("scalar\xEF\xBF\xBDstr", $decoded['serializable']['scalar']);
        self::assertSame("shared\xEF\xBF\xBDvalue", $decoded['sharedFirst']['label']);
        self::assertSame("shared\xEF\xBF\xBDvalue", $decoded['sharedSecond']['label']);

        // Original objects must not be mutated.
        self::assertSame("std\x80val", $std->{$badProperty});
        self::assertSame("plain\x80msg", $plainObject->message);
        self::assertSame("shared\x80value", $shared->label);

        // End-to-end encodePayload also succeeds on the same payload.
        $encodedViaPayload = self::encodePayload($payload);
        self::assertIsString($encodedViaPayload);
        self::assertSame(JSON_ERROR_NONE, json_last_error());
    }

    /**
     * @throws ReflectionException
     */
    public function testPhp71Utf8FallbackGuardsAgainstCircularObjectReferences(): void
    {
        $cyclicStd = new stdClass();
        $cyclicStd->message = "cyclic\x80std";
        $cyclicStd->self = $cyclicStd;

        $cyclicSerializable = new class() implements JsonSerializable {
            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return [
                    'message' => "cyclic\x80json",
                    'self' => $this,
                ];
            }
        };

        $sanitized = self::sanitizeUtf8([
            'cyclicStd' => $cyclicStd,
            'cyclicSerializable' => $cyclicSerializable,
        ]);

        self::assertInstanceOf(stdClass::class, $sanitized['cyclicStd']);
        self::assertSame("cyclic\xEF\xBF\xBDstd", $sanitized['cyclicStd']->message);
        self::assertSame($cyclicStd, $sanitized['cyclicStd']->self);
        self::assertIsArray($sanitized['cyclicSerializable']);
        self::assertSame("cyclic\xEF\xBF\xBDjson", $sanitized['cyclicSerializable']['message']);
        self::assertSame($cyclicSerializable, $sanitized['cyclicSerializable']['self']);
        self::assertFalse(self::encodePayload(['cyclicStd' => $cyclicStd]));
    }

    /**
     * @param array<array-key, mixed> $payload
     * @throws ReflectionException
     * @return false|string
     */
    private static function encodePayload(array $payload)
    {
        $method = new ReflectionMethod(HttpClient::class, 'encodePayload');
        $method->setAccessible(true);

        /** @var false|string */
        return $method->invoke(null, $payload);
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

        /** @var array<array-key, mixed> */
        return $method->invoke(null, $payload);
    }
}
