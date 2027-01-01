<?php

declare(strict_types=1);

namespace DuckBug\Providers;

use DuckBug\Core\Client;
use DuckBug\Core\Event;
use DuckBug\Core\FlushableProvider;
use DuckBug\Core\Provider;
use DuckBug\HttpClient\HttpClient;
use DuckBug\HttpClient\HttpClientInterface;
use stdClass;

final class DuckBugProvider implements Provider, FlushableProvider
{
    private const MAX_BATCH_SIZE = 1000;

    /** Request body limit of the ingest API. A larger batch is refused as a whole. */
    private const MAX_BATCH_BYTES = 16777216;

    private const OBJECT_FIELDS = [
        'sdk',
        'runtime',
        'extra',
        'user',
        'headers',
        'queryParams',
        'bodyParams',
        'cookies',
        'session',
        'files',
        'env',
        'context',
        'exception',
        'measurements',
    ];

    /** @var string */
    private $dsn;
    /** @var bool */
    private $enableEnvLogging;
    /** @var bool */
    private $enableRequestContextLogging;
    /** @var HttpClientInterface */
    private $client;
    /** @var int */
    private $batchSize;
    /** @var bool */
    private $captureHeaders = true;
    /** @var bool */
    private $captureBody = true;
    /** @var bool */
    private $captureSession = true;
    /** @var bool */
    private $captureCookies = true;
    /** @var bool */
    private $captureFiles = true;
    /**
     * @var callable|null
     * @psalm-var callable(array<string, mixed>): (array<string, mixed>|null)|null
     */
    private $beforeSend;
    /** @var callable|null */
    private $transportFailureHandler;
    /** @var array<string, array<int, array<string, mixed>>> */
    private $buffers = [
        Event::TYPE_LOG => [],
        Event::TYPE_ERROR => [],
    ];

    private function __construct(
        HttpClientInterface $client,
        string $dsn,
        bool $enableEnvLogging,
        bool $enableRequestContextLogging,
        int $batchSize
    ) {
        $this->dsn = $dsn;
        $this->enableEnvLogging = $enableEnvLogging;
        $this->enableRequestContextLogging = $enableRequestContextLogging;
        $this->client = $client;
        $this->batchSize = min(max($batchSize, 1), self::MAX_BATCH_SIZE);
        register_shutdown_function([$this, 'flush']);
    }

    public static function create(
        string $dsn,
        bool $enableEnvLogging = false,
        bool $enableRequestContextLogging = true,
        int $timeout = 5,
        int $connectionTimeout = 3,
        int $batchSize = 1,
        int $maxRetries = 2,
        int $retryDelayMs = 100
    ): self {
        return new self(
            new HttpClient(
                $timeout,
                $connectionTimeout,
                $maxRetries,
                $retryDelayMs
            ),
            $dsn,
            $enableEnvLogging,
            $enableRequestContextLogging,
            $batchSize
        );
    }

    /**
     * @param callable(array<string, mixed>): (array<string, mixed>|null) $beforeSend
     */
    public function setBeforeSend(callable $beforeSend): self
    {
        $this->beforeSend = $beforeSend;

        return $this;
    }

    public function setTransportFailureHandler(callable $handler): self
    {
        $this->transportFailureHandler = $handler;

        return $this;
    }

    /** @param array<string, bool> $options */
    public function configurePrivacy(array $options): self
    {
        if (isset($options['headers'])) {
            $this->captureHeaders = $options['headers'];
        }

        if (isset($options['body'])) {
            $this->captureBody = $options['body'];
        }

        if (isset($options['session'])) {
            $this->captureSession = $options['session'];
        }

        if (isset($options['cookies'])) {
            $this->captureCookies = $options['cookies'];
        }

        if (isset($options['files'])) {
            $this->captureFiles = $options['files'];
        }

        if (isset($options['env'])) {
            $this->enableEnvLogging = $options['env'];
        }

        if (isset($options['request'])) {
            $this->enableRequestContextLogging = $options['request'];
        }

        return $this;
    }

    public function captureEvent(Event $event): void
    {
        $type = $event->getType();
        $payload = $this->preparePayload($event->getPayload());
        if ($payload === null) {
            return;
        }

        if ($type === Event::TYPE_TRANSACTION) {
            $result = $this->client->send($this->dsn, $type, $payload);
            $this->handleTransportResult($type, [$payload], $result);
            return;
        }

        if ($this->batchSize === 1) {
            $result = $this->client->send($this->dsn, $type, $payload);
            $this->handleTransportResult($type, [$payload], $result);
            return;
        }

        $this->buffers[$type][] = $payload;
        if (\count($this->buffers[$type]) >= $this->batchSize) {
            $this->flushType($type);
        }
    }

    public function flush(): void
    {
        $this->flushType(Event::TYPE_LOG);
        $this->flushType(Event::TYPE_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function preparePayload(array $payload): ?array
    {
        if (!$this->enableRequestContextLogging) {
            unset(
                $payload['ip'],
                $payload['url'],
                $payload['method'],
                $payload['headers'],
                $payload['queryParams'],
                $payload['bodyParams'],
                $payload['cookies'],
                $payload['session'],
                $payload['files']
            );
        } else {
            if (!$this->captureHeaders) {
                unset($payload['headers']);
            }

            if (!$this->captureBody) {
                unset($payload['bodyParams']);
            }

            if (!$this->captureSession) {
                unset($payload['session']);
            }

            if (!$this->captureCookies) {
                unset($payload['cookies']);
            }

            if (!$this->captureFiles) {
                unset($payload['files']);
            }
        }

        if (!$this->enableEnvLogging) {
            unset($payload['env']);
        }

        $payload = $this->normalizePayload($payload);
        if ($this->beforeSend !== null) {
            $beforeSend = $this->beforeSend;
            $processed = $beforeSend($payload);
            if ($processed === null) {
                return null;
            }

            $payload = $this->normalizePayload($processed);
        }

        return $this->ensureEventId($payload);
    }

    /**
     * Guarantees that every payload leaving this provider carries an
     * idempotency key. Ingest deduplicates on "eventId" - a Postgres primary
     * key with ON CONFLICT DO NOTHING, no expiry, on the single and the batch
     * route alike - but only for a payload that has one: the field is optional
     * there, and without it the server mints a fresh id per request, so the
     * retries in HttpClient would store the same event once per attempt.
     *
     * preparePayload() is the last point every payload passes through before
     * the transport, and this runs as its final act: after beforeSend and after
     * the null strip, because a hook that dropped or blanked the field would
     * otherwise reopen the gap. The "nothing to send" check stays above, so no
     * event is born out of an eventId alone.
     *
     * Client sets the id on everything it builds, so this is a no-op on the
     * normal path; it is a caller driving the provider straight through
     * captureEvent() that would otherwise reach ingest unidentified.
     *
     * A usable id the caller supplied always wins. Anything else - absent,
     * blank, or not a string - is not an id ingest would honour (it validates
     * uuid4 and answers 400 otherwise), so it is replaced rather than passed
     * through to be rejected.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function ensureEventId(array $payload): array
    {
        /** @var mixed $existing */
        $existing = $payload['eventId'] ?? null;
        if (\is_string($existing) && trim($existing) !== '') {
            return $payload;
        }

        $payload['eventId'] = Client::generateEventId();

        return $payload;
    }

    private function flushType(string $type): void
    {
        if (empty($this->buffers[$type])) {
            return;
        }

        $items = $this->buffers[$type];
        $this->buffers[$type] = [];

        foreach (self::splitBatch($items, self::MAX_BATCH_BYTES) as $chunk) {
            if (\count($chunk) === 1) {
                $result = $this->client->send($this->dsn, $type, $chunk[0]);
                $this->handleTransportResult($type, $chunk, $result);
                continue;
            }

            $result = $this->client->sendBatch($this->dsn, $type, $chunk);
            $this->handleTransportResult($type, $chunk, $result);
        }
    }

    /**
     * Keeps every request within both ingest limits. An event that is over the
     * size limit by itself is sent alone.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function splitBatch(array $items, int $maxBytes): array
    {
        $flags = \defined('JSON_INVALID_UTF8_SUBSTITUTE') ? (int)\constant('JSON_INVALID_UTF8_SUBSTITUTE') : 0;
        $chunks = [];
        $chunk = [];
        $bytes = 2;

        foreach ($items as $item) {
            $size = \strlen((string)json_encode($item, $flags)) + 1;
            if ($chunk !== [] && (\count($chunk) >= self::MAX_BATCH_SIZE || $bytes + $size > $maxBytes)) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 2;
            }

            $chunk[] = $item;
            $bytes += $size;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalizePayload(array $payload): array
    {
        $payload = $this->stripNullValues($payload);

        foreach (self::OBJECT_FIELDS as $field) {
            if (!\array_key_exists($field, $payload)) {
                continue;
            }

            /** @var mixed $value */
            $value = $payload[$field];
            if (\is_array($value) && !self::isList($value)) {
                continue;
            }

            if ($value instanceof stdClass) {
                continue;
            }

            unset($payload[$field]);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function stripNullValues(array $payload): array
    {
        /** @var array<string, mixed> */
        return $this->stripNullValuesRecursive($payload);
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function stripNullValuesRecursive(array $data): array
    {
        $isList = self::isList($data);

        /** @var mixed $value */
        foreach ($data as $key => $value) {
            if ($value === null) {
                unset($data[$key]);
                continue;
            }

            if (\is_array($value)) {
                $cleaned = $this->stripNullValuesRecursive($value);
                if ($cleaned === [] && !self::isList($value)) {
                    unset($data[$key]);
                    continue;
                }

                $data[$key] = $cleaned;
            }
        }

        return $isList ? array_values($data) : $data;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function handleTransportResult(string $type, array $items, \DuckBug\HttpClient\TransportResult $result): void
    {
        if ($result->isSuccess()) {
            return;
        }

        $message = sprintf(
            '[DuckBug] transport failed for %s (%d item(s), status=%d, attempts=%d, error=%s)',
            $type,
            \count($items),
            $result->getStatusCode(),
            $result->getAttempts(),
            $result->getErrorMessage() !== null ? $result->getErrorMessage() : 'unknown'
        );

        if ($this->transportFailureHandler !== null) {
            \call_user_func($this->transportFailureHandler, $type, $items, $result, $message);
            return;
        }

        error_log($message);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function isList(array $data): bool
    {
        $expectedKey = 0;
        foreach (array_keys($data) as $key) {
            if ($key !== $expectedKey) {
                return false;
            }
            ++$expectedKey;
        }

        return true;
    }
}
