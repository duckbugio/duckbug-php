<?php

declare(strict_types=1);

namespace DuckBug\Core;

use JsonSerializable;
use Throwable;

final class Sanitizer
{
    private const MAX_DEPTH = 32;
    private const QUOTED_VALUE_PATTERN = '"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'|\\\\"[^"\\\\\r\n]*+(?:(?:\\\\\\\\\\\\\\\\|\\\\\\\\\\\\"|\\\\\\\\|\\\\[^"\\\\\r\n])[^"\\\\\r\n]*+)*+\\\\"';
    private const COOKIE_VALUE_PATTERN = '(?:"[^"\\\\\r\n;]*+(?:\\\\[^\r\n][^"\\\\\r\n;]*+)*+"|\\\\"[^"\\\\\r\n;]*+\\\\"|[^\s;,\r\n\'")}\]]*+)';
    private const AUTH_PARAM_VALUE_PATTERN = '(?:"[^"\\\\\r\n]*+(?:\\\\[^\r\n][^"\\\\\r\n]*+)*+"|\\\\"(?:[^"\\\\\r\n]++|\\\\(?!"))*+\\\\"|[^\s,;\r\n\'")}\]]++)';
    private const URL_PASSWORD_PATTERN = '/([a-z][a-z0-9+.-]*:\/\/[^\/\s?#:@]*:)([^\/\s?#@]+)(@)/i';
    private const EMBEDDED_URL_PASSWORD_PATTERN = '/([a-z][a-z0-9+.-]*:(?:\/\/|\\\\\\/\\\\\\/)[^\/\\\\\s?#:@"\',;)}\]<>]*:)([^\/\\\\\s?#@"\',;)}\]<>]+)(@)/i';

    /** @var string[] */
    private $sensitiveFields;

    /** @var string[] */
    private $sensitiveHeaderNames;

    /** @var string */
    private $mask;

    /** @var string|null */
    private $fieldPattern;

    /** @var string|null */
    private $quotedFieldPattern;

    /** @var string|null */
    private $hyphenatedHeaderPattern;

    /** @var bool */
    private $maskAuthorizationHeader;

    /** @var bool */
    private $maskCookieHeader;

    /** @var bool */
    private $maskSetCookieHeader;

    /** @var bool */
    private $maskUrlPassword;

    /**
     * @param string[] $sensitiveFields
     * @param string[] $sensitiveHeaderNames
     */
    public function __construct(
        array $sensitiveFields = [],
        array $sensitiveHeaderNames = ['authorization', 'cookie', 'set-cookie', 'x-api-key', 'x-auth-token'],
        string $mask = '***'
    ) {
        $this->sensitiveFields = $this->normalizeFieldNames($sensitiveFields);
        $this->sensitiveHeaderNames = $this->normalizeFieldNames($sensitiveHeaderNames);
        $this->mask = $mask;
        $this->fieldPattern = $this->buildAlternationPattern($this->sensitiveFields);
        $this->quotedFieldPattern = $this->buildAlternationPattern(
            array_values(array_unique(array_merge($this->sensitiveFields, $this->sensitiveHeaderNames)))
        );
        $this->hyphenatedHeaderPattern = $this->buildAlternationPattern(
            $this->collectHyphenatedHeaders($this->sensitiveFields, $this->sensitiveHeaderNames)
        );
        $this->maskAuthorizationHeader = \in_array('authorization', $this->sensitiveFields, true)
            || \in_array('authorization', $this->sensitiveHeaderNames, true);
        $this->maskCookieHeader = \in_array('cookie', $this->sensitiveFields, true)
            || \in_array('cookie', $this->sensitiveHeaderNames, true);
        $this->maskSetCookieHeader = \in_array('set-cookie', $this->sensitiveFields, true)
            || \in_array('set-cookie', $this->sensitiveHeaderNames, true);
        $this->maskUrlPassword = \in_array('password', $this->sensitiveFields, true);
    }

    public function getMask(): string
    {
        return $this->mask;
    }

    public function isSensitiveField(string $key): bool
    {
        $normalized = strtolower(trim($key));
        if ($normalized === '') {
            return false;
        }

        return $this->shouldMaskKey($normalized, false);
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>|null
     */
    public function sanitizeMap(?array $data): ?array
    {
        if (empty($data)) {
            return null;
        }

        /** @var array<string, mixed> */
        return $this->sanitizeArray($data, false);
    }

    /**
     * @param array<string, mixed>|null $headers
     * @return array<string, mixed>|null
     */
    public function sanitizeHeaders(?array $headers): ?array
    {
        if (empty($headers)) {
            return null;
        }

        /** @var array<string, mixed> */
        return $this->sanitizeArray($headers, true);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function sanitizeContext(array $data): array
    {
        if (empty($data)) {
            return [];
        }

        /** @var array<string, mixed> */
        return $this->sanitizeArray($data, false);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function sanitizeListOfMaps(array $items): array
    {
        if (empty($items)) {
            return [];
        }

        $sanitized = [];
        foreach ($items as $item) {
            $sanitized[] = $this->sanitizeContext($item);
        }

        return $sanitized;
    }

    public function sanitizeTag(string $tag): string
    {
        $separatorPos = strpos($tag, ':');
        if ($separatorPos !== false) {
            $key = substr($tag, 0, $separatorPos);
            if ($this->isSensitiveField($key)) {
                return $key . ':' . $this->mask;
            }
        }

        return $this->sanitizeString($tag);
    }

    public function sanitizeUrl(string $url): string
    {
        if ($url === '') {
            return $url;
        }

        if ($this->maskUrlPassword && strpos($url, '://') !== false && strpos($url, '@') !== false) {
            $url = $this->replacePattern(
                self::URL_PASSWORD_PATTERN,
                function (array $matches): string {
                    return $matches[1] . $this->mask . $matches[3];
                },
                $url
            );
            if ($url === $this->mask) {
                return $url;
            }
        }

        $fragmentPos = strpos($url, '#');
        $withoutFragment = $fragmentPos !== false ? substr($url, 0, $fragmentPos) : $url;
        $fragment = $fragmentPos !== false ? substr($url, $fragmentPos) : '';

        $queryPos = strpos($withoutFragment, '?');
        if ($queryPos !== false && $queryPos + 1 < \strlen($withoutFragment)) {
            $prefix = substr($withoutFragment, 0, $queryPos + 1);
            $query = substr($withoutFragment, $queryPos + 1);
            $withoutFragment = $prefix . $this->sanitizeQueryString($query);
        }

        if (\strlen($fragment) > 1) {
            $fragment = $this->sanitizeUrlFragment($fragment);
        }

        return $withoutFragment . $fragment;
    }

    public function sanitizeString(string $value): string
    {
        if ($value === '' || (strpos($value, '=') === false && strpos($value, ':') === false)) {
            return $value;
        }

        if (
            $this->maskUrlPassword
            && (strpos($value, '://') !== false || strpos($value, ':\\/\\/') !== false)
            && strpos($value, '@') !== false
        ) {
            $value = $this->replacePattern(
                self::EMBEDDED_URL_PASSWORD_PATTERN,
                function (array $matches): string {
                    return $matches[1] . $this->mask . $matches[3];
                },
                $value
            );
        }

        if ($this->quotedFieldPattern !== null) {
            $value = $this->replacePattern(
                '/((["\'])(?:' . $this->quotedFieldPattern . ')\2\s*(?::|=>)\s*)(' . self::QUOTED_VALUE_PATTERN . '|[^\s,;\[\]{}]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->maskFormattedValue($matches[3]);
                },
                $value
            );
        }

        if ($this->fieldPattern !== null) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])(?:' . $this->fieldPattern . ')\s*:\s*)(' . self::QUOTED_VALUE_PATTERN . ')/i',
                function (array $matches): string {
                    return $matches[1] . $this->maskFormattedValue($matches[2]);
                },
                $value
            );
        }

        if ($this->maskCookieHeader && strpos($value, ':') !== false && strpos($value, '=') !== false) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])cookie\s*:\s*)(?:[^\s=;,:\r\n\'")}\]]++=' . self::COOKIE_VALUE_PATTERN . '(?:\s*+;\s*+[^\s=;,:\r\n\'")}\]]++=' . self::COOKIE_VALUE_PATTERN . ')*+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->mask;
                },
                $value
            );
        }

        if ($this->maskSetCookieHeader && strpos($value, ':') !== false) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])set-cookie\s*:\s*)(?:[^\s=;,:\r\n\'")}\]]++=' . self::COOKIE_VALUE_PATTERN . '|' . self::QUOTED_VALUE_PATTERN . '|[^\s,;\'")}\]]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->mask;
                },
                $value
            );
        }

        if ($this->fieldPattern !== null && strpos($value, '=') !== false) {
            $value = $this->replacePattern(
                '/((?:(?<![a-zA-Z0-9_-])|(?<=%5[bB]))(?:' . $this->fieldPattern . ')(?:\]|%5[dD])?+(?:(?:\[|%5[bB])(?:[^\]\[\s&=;,\'")}\]%]++|%(?!5[bBdD]))*+(?:\]|%5[dD]))*+\s*=(?!=)\s*)(' . self::QUOTED_VALUE_PATTERN . '|[^\s&;,\'")}\]]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->maskFormattedValue($matches[2]);
                },
                $value
            );
        }

        if ($this->maskAuthorizationHeader && strpos($value, ':') !== false) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])authorization\s*:\s*)(?:digest\s+(?:[a-zA-Z0-9_*-]++[ \t]*+=[ \t]*+' . self::AUTH_PARAM_VALUE_PATTERN . '(?:[ \t]*+,[ \t]*+[a-zA-Z0-9_*-]++[ \t]*+=[ \t]*+' . self::AUTH_PARAM_VALUE_PATTERN . ')*+|[^\s,;\'")}\]]+)|(?:bearer|basic|token|apikey)\s+[^\s,;\'")}\]]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->mask;
                },
                $value
            );
        }

        if ($this->hyphenatedHeaderPattern !== null && strpos($value, ':') !== false) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])(?:' . $this->hyphenatedHeaderPattern . ')\s*:\s*)(' . self::QUOTED_VALUE_PATTERN . '|[^\s,;\'")}\]]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->maskFormattedValue($matches[2]);
                },
                $value
            );
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, bool> $visitedObjects
     * @return array<array-key, mixed>
     */
    private function sanitizeArray(array $data, bool $headerMode, array $visitedObjects = [], int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }

        /** @var mixed $value */
        foreach ($data as $key => $value) {
            $normalizedKey = \is_string($key) ? strtolower(trim($key)) : '';

            if ($normalizedKey !== '' && $this->shouldMaskKey($normalizedKey, $headerMode)) {
                $data[$key] = $this->mask;
                continue;
            }

            /** @psalm-suppress MixedAssignment */
            $data[$key] = $this->sanitizeValue($value, $visitedObjects, $depth + 1);
        }

        return $data;
    }

    /**
     * @param mixed $value
     * @param array<string, bool> $visitedObjects
     * @return mixed
     */
    private function sanitizeValue($value, array $visitedObjects, int $depth)
    {
        if (\is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return $this->mask;
            }

            return $this->sanitizeArray($value, false, $visitedObjects, $depth);
        }

        if (\is_string($value)) {
            return $this->sanitizeString($value);
        }

        if (\is_object($value)) {
            return $this->sanitizeObject($value, $visitedObjects, $depth);
        }

        return $value;
    }

    /**
     * @param object $value
     * @param array<string, bool> $visitedObjects
     * @return mixed
     */
    private function sanitizeObject($value, array $visitedObjects, int $depth)
    {
        if ($value instanceof Throwable) {
            return $this->sanitizeThrowable($value, $visitedObjects, $depth);
        }

        if ($depth >= self::MAX_DEPTH) {
            return $this->mask;
        }

        $objectId = spl_object_hash($value);
        if (isset($visitedObjects[$objectId])) {
            return '[Circular]';
        }

        $visitedObjects[$objectId] = true;

        if ($value instanceof JsonSerializable) {
            try {
                /** @var mixed $serialized */
                $serialized = $value->jsonSerialize();
            } catch (Throwable $ignored) {
                return $this->mask;
            }

            return $this->sanitizeValue($serialized, $visitedObjects, $depth + 1);
        }

        /** @var array<array-key, mixed> $properties */
        $properties = $value instanceof self ? [] : get_object_vars($value);
        if (!empty($properties)) {
            return $this->sanitizeArray($properties, false, $visitedObjects, $depth + 1);
        }

        if (method_exists($value, '__toString')) {
            $toString = [$value, '__toString'];
            if (\is_callable($toString)) {
                try {
                    /** @var mixed $stringValue */
                    $stringValue = \call_user_func($toString);
                } catch (Throwable $ignored) {
                    return $this->mask;
                }

                if (\is_string($stringValue)) {
                    return $this->sanitizeString($stringValue);
                }
            }
        }

        return [];
    }

    /**
     * @param array<string, bool> $visitedObjects
     * @return array<string, mixed>|string
     */
    private function sanitizeThrowable(Throwable $exception, array $visitedObjects, int $depth)
    {
        if ($depth >= self::MAX_DEPTH) {
            return $this->mask;
        }

        $objectId = spl_object_hash($exception);
        if (isset($visitedObjects[$objectId])) {
            return '[Circular]';
        }

        $visitedObjects[$objectId] = true;

        $sanitized = [
            'type' => \get_class($exception),
            'message' => $this->sanitizeString($exception->getMessage()),
            'code' => $exception->getCode(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];

        $previous = $exception->getPrevious();
        if ($previous !== null) {
            $sanitized['previous'] = $this->sanitizeThrowable($previous, $visitedObjects, $depth + 1);
        }

        return $sanitized;
    }

    private function shouldMaskKey(string $key, bool $headerMode): bool
    {
        if ($headerMode && \in_array($key, $this->sensitiveHeaderNames, true)) {
            return true;
        }

        return \in_array($key, $this->sensitiveFields, true);
    }

    private function sanitizeQueryString(string $query): string
    {
        $pairs = explode('&', $query);
        foreach ($pairs as $index => $pair) {
            if ($pair === '') {
                continue;
            }

            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                $pairs[$index] = $this->sanitizeQueryPart($pair);
                continue;
            }

            $rawKey = substr($pair, 0, $eqPos);
            if ($this->isSensitiveQueryKey($rawKey)) {
                $pairs[$index] = $rawKey . '=' . $this->mask;
                continue;
            }

            $pairs[$index] = $this->sanitizeQueryPair($pair, $rawKey, $eqPos);
        }

        return implode('&', $pairs);
    }

    private function sanitizeQueryPart(string $part): string
    {
        $sanitized = $this->sanitizeString($part);
        if ($sanitized === $this->mask || strpos($part, '%') === false) {
            return $sanitized;
        }

        $decoded = urldecode($part);
        $sanitizedDecoded = $this->sanitizeString($decoded);
        if ($sanitizedDecoded === $this->mask && $sanitizedDecoded !== $decoded) {
            return $this->mask;
        }

        if ($sanitizedDecoded !== urldecode($sanitized)) {
            return rawurlencode($sanitizedDecoded);
        }

        return $sanitized;
    }

    private function sanitizeQueryPair(string $pair, string $rawKey, int $eqPos): string
    {
        $sanitizedPair = $this->sanitizeString($pair);
        if ($sanitizedPair === $this->mask || strpos($pair, '%') === false) {
            return $sanitizedPair;
        }

        $rawValue = $eqPos + 1 < \strlen($pair) ? substr($pair, $eqPos + 1) : '';
        $hasEncodedValue = strpos($rawValue, '%') !== false;
        $decodedValue = $hasEncodedValue ? urldecode($rawValue) : $rawValue;

        $result = $sanitizedPair;
        if ($hasEncodedValue) {
            $decodedPair = $rawKey . '=' . $decodedValue;
            $sanitizedDecodedPair = $this->sanitizeString($decodedPair);
            if ($sanitizedDecodedPair === $this->mask && $sanitizedDecodedPair !== $decodedPair) {
                return $this->mask;
            }

            if ($sanitizedDecodedPair !== $this->decodeQueryPairValue($sanitizedPair)) {
                $result = $this->encodeQueryPairValue($sanitizedDecodedPair);
            }
        }

        if (strpos($rawKey, '%') !== false) {
            $fullyDecodedPair = urldecode($rawKey) . '=' . $decodedValue;
            $sanitizedFullyDecoded = $this->sanitizeString($fullyDecodedPair);
            if ($sanitizedFullyDecoded === $this->mask && $sanitizedFullyDecoded !== $fullyDecodedPair) {
                return $this->mask;
            }

            if ($sanitizedFullyDecoded !== $this->decodeQueryPair($result, $hasEncodedValue)) {
                return $this->encodeQueryPair($sanitizedFullyDecoded, $rawKey);
            }
        }

        return $result;
    }

    private function decodeQueryPairValue(string $pair): string
    {
        $eqPos = strpos($pair, '=');
        if ($eqPos === false) {
            return urldecode($pair);
        }

        if ($eqPos + 1 >= \strlen($pair)) {
            return $pair;
        }

        return substr($pair, 0, $eqPos + 1) . urldecode(substr($pair, $eqPos + 1));
    }

    private function decodeQueryPair(string $pair, bool $decodeValue): string
    {
        $eqPos = strpos($pair, '=');
        if ($eqPos === false) {
            return urldecode($pair);
        }

        $decodedKey = urldecode(substr($pair, 0, $eqPos));
        if ($eqPos + 1 >= \strlen($pair)) {
            return $decodedKey . '=';
        }

        $rawValue = substr($pair, $eqPos + 1);

        return $decodedKey . '=' . ($decodeValue ? urldecode($rawValue) : $rawValue);
    }

    private function encodeQueryPairValue(string $pair): string
    {
        $eqPos = strpos($pair, '=');
        if ($eqPos === false) {
            return rawurlencode($pair);
        }

        $rawKey = substr($pair, 0, $eqPos);
        $value = $eqPos + 1 < \strlen($pair) ? substr($pair, $eqPos + 1) : '';

        return $rawKey . '=' . rawurlencode($value);
    }

    private function encodeQueryPair(string $decodedPair, string $originalRawKey): string
    {
        $eqPos = strpos($decodedPair, '=');
        if ($eqPos === false) {
            return rawurlencode($decodedPair);
        }

        $decodedKey = substr($decodedPair, 0, $eqPos);
        $encodedKey = $decodedKey === urldecode($originalRawKey) ? $originalRawKey : rawurlencode($decodedKey);
        $value = $eqPos + 1 < \strlen($decodedPair) ? substr($decodedPair, $eqPos + 1) : '';

        return $encodedKey . '=' . rawurlencode($value);
    }

    private function sanitizeUrlFragment(string $fragment): string
    {
        if (\strlen($fragment) <= 1) {
            return $fragment;
        }

        $body = substr($fragment, 1);
        $queryPos = strpos($body, '?');
        $eqPos = strpos($body, '=');
        if ($queryPos !== false && ($eqPos === false || $queryPos < $eqPos)) {
            if ($queryPos + 1 < \strlen($body)) {
                $prefix = substr($body, 0, $queryPos + 1);
                $query = substr($body, $queryPos + 1);

                return '#' . $this->sanitizeQueryPart($prefix) . $this->sanitizeQueryString($query);
            }

            return '#' . $this->sanitizeQueryPart($body);
        }

        if ($eqPos !== false) {
            return '#' . $this->sanitizeQueryString($body);
        }

        return '#' . $this->sanitizeQueryPart($body);
    }

    private function isSensitiveQueryKey(string $rawKey): bool
    {
        $decoded = urldecode($rawKey);
        if ($this->isSensitiveField($decoded)) {
            return true;
        }

        if (strpos($decoded, '[') !== false) {
            $segments = preg_split('/[\[\]]+/', $decoded);
            if (\is_array($segments)) {
                foreach ($segments as $segment) {
                    if ($segment !== '' && $this->isSensitiveField($segment)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function maskFormattedValue(string $matchedValue): string
    {
        if (
            \strlen($matchedValue) >= 4
            && substr($matchedValue, 0, 2) === '\\"'
            && substr($matchedValue, -2) === '\\"'
        ) {
            return '\\"' . $this->mask . '\\"';
        }

        if (\strlen($matchedValue) >= 2) {
            $first = $matchedValue[0];
            $last = $matchedValue[\strlen($matchedValue) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return $first . $this->mask . $last;
            }
        }

        return $this->mask;
    }

    /**
     * @param callable(array<array-key, string>): string $callback
     */
    private function replacePattern(string $pattern, callable $callback, string $subject): string
    {
        $result = preg_replace_callback($pattern, $callback, $subject);

        return \is_string($result) ? $result : $this->mask;
    }

    /**
     * @param string[] $fields
     * @return string[]
     */
    private function normalizeFieldNames(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $field) {
            $item = strtolower(trim($field));
            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param string[] $fields
     * @param string[] $headers
     * @return string[]
     */
    private function collectHyphenatedHeaders(array $fields, array $headers): array
    {
        $result = [];

        foreach (array_merge($fields, $headers) as $name) {
            if ($name !== 'set-cookie' && strpos($name, '-') !== false) {
                $result[] = $name;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @param string[] $fields
     */
    private function buildAlternationPattern(array $fields): ?string
    {
        if (empty($fields)) {
            return null;
        }

        usort($fields, static function (string $a, string $b): int {
            return \strlen($b) <=> \strlen($a);
        });

        $quoted = array_map(static function (string $field): string {
            return preg_quote($field, '/');
        }, $fields);

        return implode('|', $quoted);
    }
}
