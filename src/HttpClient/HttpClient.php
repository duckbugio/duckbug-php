<?php

declare(strict_types=1);

namespace DuckBug\HttpClient;

use JsonSerializable;

final class HttpClient implements HttpClientInterface
{
    private const STATUS_REQUEST_TIMEOUT = 408;

    private const STATUS_TOO_MANY_REQUESTS = 429;

    private const STATUS_SERVER_ERROR_MIN = 500;

    private const STATUS_NOT_IMPLEMENTED = 501;

    /**
     * The longest Retry-After this client waits out. It is short because the
     * client runs inside the request that produced the event.
     */
    private const MAX_RETRY_AFTER_SECONDS = 2;

    /** @var int */
    private $timeout;

    /** @var int */
    private $connectionTimeout;

    /** @var int */
    private $maxRetries;

    /** @var int */
    private $retryDelayMs;

    /** @var int Retry-After of the last response in seconds, 0 when there was none. */
    private $retryAfter = 0;

    public function __construct(
        int $timeout = 5,
        int $connectionTimeout = 3,
        int $maxRetries = 2,
        int $retryDelayMs = 100
    ) {
        $this->timeout = $timeout;
        $this->connectionTimeout = $connectionTimeout;
        $this->maxRetries = $maxRetries;
        $this->retryDelayMs = $retryDelayMs;
    }

    public function send(string $dsn, string $type, array $data): TransportResult
    {
        return $this->request($dsn . '/' . $type, $data);
    }

    public function sendBatch(string $dsn, string $type, array $items): TransportResult
    {
        return $this->request($dsn . '/' . $type . '/batch', $items);
    }

    private function request(string $url, array $payload): TransportResult
    {
        $body = self::encodePayload($payload);
        if ($body === false) {
            return new TransportResult(0, '', 'Failed to encode request payload', 1);
        }

        $attempts = 0;
        $maxAttempts = $this->maxRetries + 1;

        do {
            ++$attempts;
            $result = $this->execute($url, $body, $attempts);
            if ($result->isSuccess()) {
                return $result;
            }

            if (!self::isRetriable($result) || $attempts >= $maxAttempts) {
                return $result;
            }

            if ($this->retryAfter > self::MAX_RETRY_AFTER_SECONDS) {
                return $result;
            }

            $delay = max($this->retryDelayMs * (int)2**($attempts - 1) * 1000, $this->retryAfter * 1000000);
            /** @var positive-int $delay */
            usleep($delay);
        } while ($attempts < $maxAttempts);

        return $result;
    }

    private function execute(string $url, string $body, int $attempts): TransportResult
    {
        $ch = curl_init($url);
        $this->retryAfter = 0;

        /** @psalm-suppress MissingClosureParamType The handle is a resource before PHP 8 and an object after. */
        curl_setopt_array($ch, [
            CURLOPT_POST            => true,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_HTTPHEADER      => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS      => $body,
            CURLOPT_TIMEOUT         => $this->timeout,
            CURLOPT_CONNECTTIMEOUT  => $this->connectionTimeout,
            CURLOPT_HEADERFUNCTION  => function ($_handle, string $line): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $this->retryAfter = self::parseRetryAfter(substr($line, \strlen('Retry-After:')), time());
                }

                return \strlen($line);
            },
        ]);

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErrno !== 0) {
            return new TransportResult($httpCode, '', $curlError !== '' ? $curlError : 'Unknown cURL error', $attempts);
        }

        return new TransportResult($httpCode, \is_string($response) ? $response : '', null, $attempts);
    }

    /**
     * Reads whole seconds or an HTTP date. 0 stands for a missing or unreadable
     * value and leaves the client's own backoff in force.
     */
    private static function parseRetryAfter(string $value, int $now): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        if (ctype_digit($value)) {
            return min((int)$value, self::MAX_RETRY_AFTER_SECONDS + 1);
        }

        $time = preg_match('/^[a-z]{3,9},? /i', $value) === 1 ? strtotime($value) : false;

        return $time === false ? 0 : max(0, $time - $now);
    }

    /**
     * Tells whether sending the very same request again can plausibly end
     * differently. This predicate is the shared one: duckbug-go and duckbug-js
     * answer exactly the same question the same way, and a change here has to
     * land in all three.
     *
     * The rule is "transient unless proven final": a request that never
     * produced a response, 408, 429 and every 5xx are worth another attempt;
     * 501 is the single carve-out; everything else is the final answer.
     *
     * It is written as a rule with one hole rather than as a list of retriable
     * codes on purpose. This client does not only talk to DuckBug's ingest - a
     * DuckBug installation sits behind whatever edge the customer runs, and
     * that edge invents statuses of its own. An allow list turns every code it
     * has not been taught about into a silently dropped event, which is the one
     * failure an error tracker must not have, and widening it means shipping a
     * new SDK into every consumer's dependency tree. Being wrong the other way
     * costs at most $maxRetries extra requests with bounded backoff, and a
     * retry of a request that did arrive cannot create a second event: ingest
     * deduplicates on the event id with a Postgres primary key and ON CONFLICT
     * DO NOTHING, with no expiry, on the single and the batch route alike.
     *
     * That guarantee is only as strong as the id, and the id is optional to
     * ingest: a payload that arrives without an "eventId" gets a fresh one
     * minted per request, and a retry then stores the event twice. Nothing
     * reaches this client in that state - Client sets a UUIDv4 on every event
     * it builds, and DuckBugProvider::ensureEventId() fills the field for
     * anything else, including a caller driving captureEvent() directly. The
     * server validates it as uuid4, so a non-UUID idempotency key is rejected
     * with 400 rather than honoured.
     *
     * 408 is retried because it is the edge timing out the request body
     * (nginx client_body_timeout and friends), never a verdict on the payload;
     * RFC 9110 states outright that such a request may be repeated unchanged.
     *
     * 501 is the hole: it is DuckBug stating that the capability is not
     * configured in this installation, and only an operator can change that.
     * The backend reaches for 501 over 503 in exactly that case so clients stop
     * retrying, because 503 would promise that waiting helps. A 501 from an
     * intermediary means the same thing one layer out, so the answer is the
     * same either way.
     *
     * Do not widen this carve-out to 503. On the ingest path a 503 is the edge
     * during a redeploy - the transient case this predicate exists for.
     *
     * Deliberate difference from the other two SDKs: a request that never
     * reached a response arrives here as a non-null error message, because that
     * is how cURL reports a dial, TLS or timeout failure - it sets an errno and
     * leaves the status at 0. duckbug-go sees the same case as an error from
     * http.Client.Do and duckbug-js as a rejected fetch promise; all three
     * retry it.
     *
     * Retry-After changes the delay, never this decision: request() waits at
     * least that long, and stops at once when the wait is over
     * MAX_RETRY_AFTER_SECONDS.
     */
    private static function isRetriable(TransportResult $result): bool
    {
        if ($result->getErrorMessage() !== null) {
            return true;
        }

        $statusCode = $result->getStatusCode();

        if ($statusCode === self::STATUS_NOT_IMPLEMENTED) {
            return false;
        }

        if ($statusCode === self::STATUS_REQUEST_TIMEOUT || $statusCode === self::STATUS_TOO_MANY_REQUESTS) {
            return true;
        }

        return $statusCode >= self::STATUS_SERVER_ERROR_MIN;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return false|string
     */
    private static function encodePayload(array $payload)
    {
        if (\defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            return json_encode($payload, (int)\constant('JSON_INVALID_UTF8_SUBSTITUTE'));
        }

        $body = json_encode($payload);
        if ($body !== false || json_last_error() !== JSON_ERROR_UTF8) {
            return $body;
        }

        return json_encode(self::sanitizeUtf8($payload));
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    private static function sanitizeUtf8(array $payload): array
    {
        if (!\function_exists('mb_convert_encoding') || !\function_exists('mb_substitute_character')) {
            return self::sanitizeUtf8Array($payload, false);
        }

        $previous = mb_substitute_character();
        /** @psalm-suppress UnusedFunctionCall */
        mb_substitute_character(0xFFFD);

        try {
            return self::sanitizeUtf8Array($payload, true);
        } finally {
            if (\is_int($previous) || \is_string($previous)) {
                /** @psalm-suppress UnusedFunctionCall */
                mb_substitute_character($previous);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, bool> $visiting
     * @return array<array-key, mixed>
     */
    private static function sanitizeUtf8Array(array $data, bool $useMbstring, array $visiting = []): array
    {
        $result = [];

        /** @var mixed $value */
        foreach ($data as $key => $value) {
            $sanitizedKey = \is_string($key) ? self::sanitizeUtf8String($key, $useMbstring) : $key;

            /** @psalm-suppress MixedAssignment */
            $result[$sanitizedKey] = self::sanitizeUtf8Value($value, $useMbstring, $visiting);
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @param array<string, bool> $visiting
     * @return mixed
     */
    private static function sanitizeUtf8Value($value, bool $useMbstring, array $visiting)
    {
        if (\is_string($value)) {
            return self::sanitizeUtf8String($value, $useMbstring);
        }

        if (\is_array($value)) {
            return self::sanitizeUtf8Array($value, $useMbstring, $visiting);
        }

        if (\is_object($value)) {
            return self::sanitizeUtf8Object($value, $useMbstring, $visiting);
        }

        return $value;
    }

    /**
     * @param object $value
     * @param array<string, bool> $visiting
     * @return mixed
     */
    private static function sanitizeUtf8Object($value, bool $useMbstring, array $visiting)
    {
        $hash = spl_object_hash($value);
        if (isset($visiting[$hash])) {
            return $value;
        }

        $visiting[$hash] = true;

        if ($value instanceof JsonSerializable) {
            return self::sanitizeUtf8Value($value->jsonSerialize(), $useMbstring, $visiting);
        }

        return (object)self::sanitizeUtf8Array(get_object_vars($value), $useMbstring, $visiting);
    }

    private static function sanitizeUtf8String(string $value, bool $useMbstring): string
    {
        if (preg_match('//u', $value) === 1) {
            return $value;
        }

        if ($useMbstring) {
            $converted = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
            if (\is_string($converted) && preg_match('//u', $converted) === 1) {
                return $converted;
            }
        }

        $replaced = preg_replace(
            '/(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})(*SKIP)(*FAIL)|./s',
            "\xEF\xBF\xBD",
            $value
        );

        return \is_string($replaced) ? $replaced : '';
    }
}
