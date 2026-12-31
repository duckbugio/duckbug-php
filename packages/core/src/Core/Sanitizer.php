<?php

declare(strict_types=1);

namespace DuckBug\Core;

final class Sanitizer
{
    /** @var string[] */
    private $sensitiveFields;

    /** @var string[] */
    private $sensitiveHeaderNames;

    /** @var string */
    private $mask;

    /** @var string|null */
    private $fieldPattern;

    /** @var string|null */
    private $hyphenatedHeaderPattern;

    /** @var bool */
    private $maskAuthorizationHeader;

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
        $this->hyphenatedHeaderPattern = $this->buildAlternationPattern(
            $this->collectHyphenatedHeaders($this->sensitiveFields, $this->sensitiveHeaderNames)
        );
        $this->maskAuthorizationHeader = \in_array('authorization', $this->sensitiveFields, true)
            || \in_array('authorization', $this->sensitiveHeaderNames, true);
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
                '/([a-z][a-z0-9+.-]*:\/\/[^\/\s:@]+:)([^\/\s@]+)(@)/i',
                function (array $matches): string {
                    return $matches[1] . $this->mask . $matches[3];
                },
                $url
            );
        }

        $queryPos = strpos($url, '?');
        if ($queryPos === false) {
            return $url;
        }

        $prefix = substr($url, 0, $queryPos + 1);
        $rest = substr($url, $queryPos + 1);
        $fragmentPos = strpos($rest, '#');
        $query = $fragmentPos !== false ? substr($rest, 0, $fragmentPos) : $rest;
        $fragment = $fragmentPos !== false ? substr($rest, $fragmentPos) : '';

        if ($query === '') {
            return $url;
        }

        $pairs = explode('&', $query);
        foreach ($pairs as $index => $pair) {
            if ($pair === '') {
                continue;
            }

            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                continue;
            }

            $rawKey = substr($pair, 0, $eqPos);
            if ($this->isSensitiveQueryKey($rawKey)) {
                $pairs[$index] = $rawKey . '=' . $this->mask;
            }
        }

        return $prefix . implode('&', $pairs) . $fragment;
    }

    public function sanitizeString(string $value): string
    {
        if ($value === '' || (strpos($value, '=') === false && strpos($value, ':') === false)) {
            return $value;
        }

        if ($this->maskUrlPassword && strpos($value, '://') !== false && strpos($value, '@') !== false) {
            $value = $this->replacePattern(
                '/([a-z][a-z0-9+.-]*:\/\/[^\/\s:@]+:)([^\/\s@]+)(@)/i',
                function (array $matches): string {
                    return $matches[1] . $this->mask . $matches[3];
                },
                $value
            );
        }

        if ($this->fieldPattern !== null) {
            $value = $this->replacePattern(
                '/((["\'])(?:' . $this->fieldPattern . ')\2\s*(?::|=>)\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s,;\[\]{}]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->maskFormattedValue($matches[3]);
                },
                $value
            );

            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])(?:' . $this->fieldPattern . ')\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')/i',
                function (array $matches): string {
                    return $matches[1] . $this->maskFormattedValue($matches[2]);
                },
                $value
            );

            if (strpos($value, '=') !== false) {
                $value = $this->replacePattern(
                    '/((?<![a-zA-Z0-9_-])(?:' . $this->fieldPattern . ')\]?\s*=(?!=)\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s&;,\'")}\]]+)/i',
                    function (array $matches): string {
                        return $matches[1] . $this->maskFormattedValue($matches[2]);
                    },
                    $value
                );
            }
        }

        if ($this->maskAuthorizationHeader && strpos($value, ':') !== false) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])authorization\s*:\s*)(?:(?:bearer|basic|token|digest|apikey)\s+[^\s,;\'")}\]]+)/i',
                function (array $matches): string {
                    return $matches[1] . $this->mask;
                },
                $value
            );
        }

        if ($this->hyphenatedHeaderPattern !== null && strpos($value, ':') !== false) {
            $value = $this->replacePattern(
                '/((?<![a-zA-Z0-9_-])(?:' . $this->hyphenatedHeaderPattern . ')\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s,;\'")}\]]+)/i',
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
     * @return array<array-key, mixed>
     */
    private function sanitizeArray(array $data, bool $headerMode): array
    {
        /** @var mixed $value */
        foreach ($data as $key => $value) {
            $normalizedKey = \is_string($key) ? strtolower(trim($key)) : '';

            if ($normalizedKey !== '' && $this->shouldMaskKey($normalizedKey, $headerMode)) {
                $data[$key] = $this->mask;
                continue;
            }

            if (\is_array($value)) {
                $data[$key] = $this->sanitizeArray($value, false);
                continue;
            }

            if (\is_string($value)) {
                $data[$key] = $this->sanitizeString($value);
            }
        }

        return $data;
    }

    private function shouldMaskKey(string $key, bool $headerMode): bool
    {
        if ($headerMode && \in_array($key, $this->sensitiveHeaderNames, true)) {
            return true;
        }

        return \in_array($key, $this->sensitiveFields, true);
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

        return \is_string($result) ? $result : $subject;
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
            if (strpos($name, '-') !== false) {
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
