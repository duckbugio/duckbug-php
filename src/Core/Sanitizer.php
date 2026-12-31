<?php

declare(strict_types=1);

namespace DuckBug\Core;

use JsonSerializable;
use Throwable;

final class Sanitizer
{
    private const MAX_DEPTH = 32;
    private const MAX_URL_DEPTH = 2;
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
        return $this->sanitizeUrlWithDepth($url, 0);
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

    private function sanitizeUrlWithDepth(string $url, int $urlDepth): string
    {
        if ($url === '') {
            return $url;
        }

        if ($this->maskUrlPassword && strpos($url, '://') !== false && strpos($url, '@') !== false) {
            $maskedLeading = $this->maskLeadingUrlUserinfoPassword($url);
            if ($maskedLeading !== null) {
                $url = $maskedLeading['url'];
                $afterAuthority = $maskedLeading['afterAuthority'];
                if ($afterAuthority < \strlen($url)) {
                    $suffix = substr($url, $afterAuthority);
                    if (strpos($suffix, '://') !== false && strpos($suffix, '@') !== false) {
                        $sanitizedSuffix = $this->replacePattern(
                            self::URL_PASSWORD_PATTERN,
                            function (array $matches): string {
                                return $matches[1] . $this->mask . $matches[3];
                            },
                            $suffix
                        );
                        if ($sanitizedSuffix === $this->mask && $suffix !== $this->mask) {
                            return $this->mask;
                        }

                        $url = substr($url, 0, $afterAuthority) . $sanitizedSuffix;
                    }
                }
            } else {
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
        }

        $fragmentPos = strpos($url, '#');
        $withoutFragment = $fragmentPos !== false ? substr($url, 0, $fragmentPos) : $url;
        $fragment = $fragmentPos !== false ? substr($url, $fragmentPos) : '';

        $queryPos = strpos($withoutFragment, '?');
        if ($queryPos !== false && $queryPos + 1 < \strlen($withoutFragment)) {
            $prefix = substr($withoutFragment, 0, $queryPos + 1);
            $query = substr($withoutFragment, $queryPos + 1);
            $withoutFragment = $prefix . $this->sanitizeQueryString($query, $urlDepth);
        }

        if (\strlen($fragment) > 1) {
            $fragment = $this->sanitizeUrlFragment($fragment, $urlDepth);
        }

        return $withoutFragment . $fragment;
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

    private function sanitizeQueryString(string $query, int $urlDepth): string
    {
        $pairs = explode('&', $query);
        foreach ($pairs as $index => $pair) {
            if ($pair === '') {
                continue;
            }

            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                $pairs[$index] = $this->sanitizeQueryPart($pair, $urlDepth);
                continue;
            }

            $rawKey = substr($pair, 0, $eqPos);
            if ($this->isSensitiveQueryKey($rawKey)) {
                $pairs[$index] = $rawKey . '=' . $this->mask;
                continue;
            }

            $pairs[$index] = $this->sanitizeQueryPair($pair, $rawKey, $urlDepth);
        }

        return implode('&', $pairs);
    }

    private function sanitizeQueryPart(string $part, int $urlDepth): string
    {
        $subject = $part;
        $placeholder = null;

        if ($urlDepth < self::MAX_URL_DEPTH && $this->looksLikeUrl($subject)) {
            $urlSanitized = $this->sanitizeUrlWithDepth($subject, $urlDepth + 1);
            if ($urlSanitized === $this->mask && $part !== $this->mask) {
                return $this->mask;
            }

            $placeholder = $this->createMaskPlaceholder($urlSanitized);
            $subject = $this->protectMask($urlSanitized, $placeholder);
        }

        $sanitized = $this->sanitizeString($subject);
        if ($sanitized === $this->mask && $part !== $this->mask) {
            return $this->mask;
        }

        $sanitized = $this->restoreMask($sanitized, $placeholder);

        return $this->sanitizeDecodedQueryPart($sanitized, $urlDepth);
    }

    private function sanitizeDecodedQueryPart(string $sanitized, int $urlDepth): string
    {
        $placeholder = $this->createMaskPlaceholder($sanitized);
        $protected = $this->protectMask($sanitized, $placeholder);
        if (!$this->hasUrlEncoding($protected)) {
            return $sanitized;
        }

        $decodedProtected = urldecode($protected);
        $baseline = $this->restoreMask($decodedProtected, $placeholder);
        $sanitizedDecoded = $this->sanitizeDecodedSegment($decodedProtected, $placeholder, $urlDepth, true);
        if ($sanitizedDecoded === $this->mask && $baseline !== $this->mask) {
            return $this->mask;
        }

        if ($sanitizedDecoded !== $baseline) {
            return rawurlencode($sanitizedDecoded);
        }

        return $sanitized;
    }

    private function sanitizeQueryPair(string $pair, string $rawKey, int $urlDepth): string
    {
        $rawEqPos = \strlen($rawKey);
        $rawValue = $rawEqPos + 1 < \strlen($pair) ? substr($pair, $rawEqPos + 1) : '';
        $subject = $pair;
        $rawPlaceholder = null;

        if ($urlDepth < self::MAX_URL_DEPTH) {
            if ($this->looksLikeUrl($pair)) {
                $urlSanitized = $this->sanitizeUrlWithDepth($pair, $urlDepth + 1);
                if ($urlSanitized === $this->mask && $pair !== $this->mask) {
                    return $this->mask;
                }

                $rawPlaceholder = $this->createMaskPlaceholder($urlSanitized);
                $subject = $this->protectMask($urlSanitized, $rawPlaceholder);
            } elseif ($this->looksLikeUrl($rawValue)) {
                $urlSanitized = $this->sanitizeUrlWithDepth($rawValue, $urlDepth + 1);
                if ($urlSanitized === $this->mask && $rawValue !== $this->mask) {
                    return $this->mask;
                }

                $candidate = $rawKey . '=' . $urlSanitized;
                $rawPlaceholder = $this->createMaskPlaceholder($candidate);
                $subject = $this->protectMask($candidate, $rawPlaceholder);
            }
        }

        $sanitizedSubject = $this->sanitizeString($subject);
        if ($sanitizedSubject === $this->mask && $pair !== $this->mask) {
            return $this->mask;
        }

        $sanitizedPair = $this->restoreMask($sanitizedSubject, $rawPlaceholder);

        $placeholder = $this->createMaskPlaceholder($sanitizedPair);
        $protectedPair = $this->protectMask($sanitizedPair, $placeholder);
        if (!$this->hasUrlEncoding($protectedPair)) {
            return $sanitizedPair;
        }

        $protectedEqPos = strpos($protectedPair, '=');
        if ($protectedEqPos === false) {
            return $this->sanitizeDecodedQueryPart($sanitizedPair, $urlDepth);
        }

        $protectedKey = substr($protectedPair, 0, $protectedEqPos);
        $protectedValue = $protectedEqPos + 1 < \strlen($protectedPair)
            ? substr($protectedPair, $protectedEqPos + 1)
            : '';
        $hasEncodedValue = $this->hasUrlEncoding($protectedValue);
        $decodedValueAfterPass = $this->restoreMask($protectedValue, $placeholder);

        $result = $sanitizedPair;
        if ($hasEncodedValue) {
            $decodedProtectedValue = urldecode($protectedValue);
            $baseline = $this->restoreMask($protectedKey . '=' . $decodedProtectedValue, $placeholder);
            $valuePassResult = $this->sanitizeDecodedPairParts(
                $protectedKey,
                $decodedProtectedValue,
                $placeholder,
                $urlDepth
            );
            if ($valuePassResult['failedClosed']) {
                return $this->mask;
            }

            if ($valuePassResult['text'] !== $baseline) {
                if ($valuePassResult['hasPair']) {
                    $result = $valuePassResult['key'] . '=' . rawurlencode($valuePassResult['value']);
                    $decodedValueAfterPass = $valuePassResult['value'];
                } else {
                    $result = rawurlencode($valuePassResult['text']);
                    $decodedValueAfterPass = '';
                }
            } else {
                $decodedValueAfterPass = $this->restoreMask($decodedProtectedValue, $placeholder);
            }
        }

        if ($this->hasUrlEncoding($protectedKey)) {
            $decodedKeyResult = $this->sanitizeEncodedKeyQueryPair(
                $result,
                $rawKey,
                $decodedValueAfterPass,
                $hasEncodedValue,
                $urlDepth
            );
            if ($decodedKeyResult !== null) {
                return $decodedKeyResult;
            }
        }

        return $result;
    }

    private function sanitizeEncodedKeyQueryPair(
        string $currentResult,
        string $originalRawKey,
        string $decodedValueAfterPass,
        bool $hasEncodedValue,
        int $urlDepth
    ): ?string {
        $keyOnlyPlaceholder = $this->createMaskPlaceholder($currentResult);
        $protectedResult = $this->protectMask($currentResult, $keyOnlyPlaceholder);
        $eqPos = strpos($protectedResult, '=');
        if ($eqPos === false) {
            return null;
        }

        $protectedKey = substr($protectedResult, 0, $eqPos);
        if (!$this->hasUrlEncoding($protectedKey)) {
            return null;
        }

        $protectedValue = $eqPos + 1 < \strlen($protectedResult)
            ? substr($protectedResult, $eqPos + 1)
            : '';
        $decodedProtectedKey = urldecode($protectedKey);
        $originalValue = $this->restoreMask($protectedValue, $keyOnlyPlaceholder);

        $keyOnlyBaseline = $this->restoreMask($decodedProtectedKey . '=' . $protectedValue, $keyOnlyPlaceholder);
        $step1Result = $this->sanitizeDecodedPairParts(
            $decodedProtectedKey,
            $protectedValue,
            $keyOnlyPlaceholder,
            $urlDepth
        );
        if ($step1Result['failedClosed']) {
            return $this->mask;
        }

        if ($step1Result['text'] !== $keyOnlyBaseline) {
            if (!$step1Result['hasPair']) {
                return $this->sanitizeMergedEncodedKeyResult(
                    $step1Result['text'],
                    $decodedProtectedKey,
                    $keyOnlyPlaceholder,
                    $decodedValueAfterPass,
                    $hasEncodedValue,
                    $urlDepth
                );
            }

            $step1Key = $step1Result['key'];
            $step1Value = $step1Result['value'];
            $step1ValuePlaceholder = $this->createMaskPlaceholder($step1Value);
            $protectedStep1Value = $this->protectMask($step1Value, $step1ValuePlaceholder);

            if (!$hasEncodedValue || !$this->hasUrlEncoding($protectedStep1Value)) {
                $encodedValue = $step1Value !== $originalValue ? rawurlencode($step1Value) : $step1Value;

                return $this->encodeQueryKey($step1Key, $originalRawKey) . '=' . $encodedValue;
            }

            $decodedStep1Value = $this->restoreMask(urldecode($protectedStep1Value), $step1ValuePlaceholder);
            $step2Baseline = $step1Key . '=' . $decodedStep1Value;
            $step2Placeholder = $this->createMaskPlaceholder($step2Baseline);
            $protectedStep2Key = $this->protectMask($step1Key, $step2Placeholder);
            $protectedStep2Value = $this->protectMask($decodedStep1Value, $step2Placeholder);

            $step2Result = $this->sanitizeDecodedPairParts(
                $protectedStep2Key,
                $protectedStep2Value,
                $step2Placeholder,
                $urlDepth
            );
            if ($step2Result['failedClosed']) {
                return $this->mask;
            }

            if ($step2Result['text'] !== $step2Baseline) {
                if ($step2Result['hasPair']) {
                    return $this->encodeQueryKey($step2Result['key'], $originalRawKey)
                        . '='
                        . rawurlencode($step2Result['value']);
                }

                return rawurlencode($step2Result['text']);
            }

            return $this->encodeQueryKey($step1Key, $originalRawKey) . '=' . $step1Value;
        }

        if (!$hasEncodedValue) {
            return null;
        }

        $decodedKey = $this->restoreMask($decodedProtectedKey, $keyOnlyPlaceholder);
        $fullyDecodedBaseline = $decodedKey . '=' . $decodedValueAfterPass;
        $fullPlaceholder = $this->createMaskPlaceholder($fullyDecodedBaseline);
        $protectedFullKey = $this->protectMask($decodedKey, $fullPlaceholder);
        $protectedFullValue = $this->protectMask($decodedValueAfterPass, $fullPlaceholder);

        $fullResult = $this->sanitizeDecodedPairParts(
            $protectedFullKey,
            $protectedFullValue,
            $fullPlaceholder,
            $urlDepth
        );
        if ($fullResult['failedClosed']) {
            return $this->mask;
        }

        if ($fullResult['text'] !== $fullyDecodedBaseline) {
            if ($fullResult['hasPair']) {
                return $this->encodeQueryKey($fullResult['key'], $originalRawKey)
                    . '='
                    . rawurlencode($fullResult['value']);
            }

            return rawurlencode($fullResult['text']);
        }

        return null;
    }

    private function sanitizeMergedEncodedKeyResult(
        string $step1Text,
        string $decodedProtectedKey,
        ?string $keyOnlyPlaceholder,
        string $decodedValueAfterPass,
        bool $hasEncodedValue,
        int $urlDepth
    ): string {
        $step1Placeholder = $this->createMaskPlaceholder($step1Text);
        $protectedStep1Text = $this->protectMask($step1Text, $step1Placeholder);
        if (!$hasEncodedValue || !$this->hasUrlEncoding($protectedStep1Text)) {
            return rawurlencode($step1Text);
        }

        $decodedProtectedStep1 = urldecode($protectedStep1Text);
        $step1DecodedBaseline = $this->restoreMask($decodedProtectedStep1, $step1Placeholder);
        $sanitizedStep1Text = $this->sanitizeDecodedSegment(
            $decodedProtectedStep1,
            $step1Placeholder,
            $urlDepth,
            false
        );
        if ($sanitizedStep1Text === $this->mask && $step1DecodedBaseline !== $this->mask) {
            return $this->mask;
        }

        $bestText = $sanitizedStep1Text !== $step1DecodedBaseline ? $sanitizedStep1Text : $step1Text;
        $bestUnmaskedLength = $this->unmaskedLength($sanitizedStep1Text);

        $decodedKey = $this->restoreMask($decodedProtectedKey, $keyOnlyPlaceholder);
        $fullyDecodedBaseline = $decodedKey . '=' . $decodedValueAfterPass;
        $fullPlaceholder = $this->createMaskPlaceholder($fullyDecodedBaseline);
        $protectedFullKey = $this->protectMask($decodedKey, $fullPlaceholder);
        $protectedFullValue = $this->protectMask($decodedValueAfterPass, $fullPlaceholder);

        $fullResult = $this->sanitizeDecodedPairParts(
            $protectedFullKey,
            $protectedFullValue,
            $fullPlaceholder,
            $urlDepth
        );
        if ($fullResult['failedClosed']) {
            return $this->mask;
        }

        if (
            $fullResult['text'] !== $fullyDecodedBaseline
            && $this->unmaskedLength($fullResult['text']) < $bestUnmaskedLength
        ) {
            return rawurlencode($fullResult['text']);
        }

        return rawurlencode($bestText);
    }

    private function sanitizeDecodedSegment(
        string $decodedProtected,
        ?string $placeholder,
        int $urlDepth,
        bool $allowUrl
    ): string {
        $subject = $decodedProtected;
        $activePlaceholder = $placeholder;

        if ($allowUrl && $urlDepth < self::MAX_URL_DEPTH && $this->looksLikeUrl($subject)) {
            $urlSanitized = $this->sanitizeUrlWithDepth($subject, $urlDepth + 1);
            if ($urlSanitized === $this->mask && $this->restoreMask($decodedProtected, $placeholder) !== $this->mask) {
                return $this->mask;
            }

            if ($activePlaceholder === null) {
                $activePlaceholder = $this->createMaskPlaceholder($urlSanitized);
            }

            $subject = $this->protectMask($urlSanitized, $activePlaceholder);
        }

        $sanitized = $this->sanitizeString($subject);
        if ($sanitized === $this->mask && $this->restoreMask($decodedProtected, $placeholder) !== $this->mask) {
            return $this->mask;
        }

        return $this->restoreMask($sanitized, $activePlaceholder);
    }

    /**
     * @return array{failedClosed: bool, hasPair: bool, key: string, value: string, text: string}
     */
    private function sanitizeDecodedPairParts(
        string $protectedKey,
        string $decodedProtectedValue,
        ?string $placeholder,
        int $urlDepth
    ): array {
        $valueSubject = $decodedProtectedValue;
        $activePlaceholder = $placeholder;

        if ($urlDepth < self::MAX_URL_DEPTH && $this->looksLikeUrl($valueSubject)) {
            $urlSanitized = $this->sanitizeUrlWithDepth($valueSubject, $urlDepth + 1);
            if (
                $urlSanitized === $this->mask
                && $this->restoreMask($decodedProtectedValue, $placeholder) !== $this->mask
            ) {
                return [
                    'failedClosed' => true,
                    'hasPair' => false,
                    'key' => '',
                    'value' => '',
                    'text' => $this->mask,
                ];
            }

            if ($activePlaceholder === null) {
                $activePlaceholder = $this->createMaskPlaceholder($protectedKey . '=' . $urlSanitized);
            }

            $valueSubject = $this->protectMask($urlSanitized, $activePlaceholder);
        }

        $sanitizedKey = $this->sanitizeString($protectedKey);
        if (
            $sanitizedKey === $this->mask
            && $this->restoreMask($protectedKey, $placeholder) !== $this->mask
        ) {
            return [
                'failedClosed' => true,
                'hasPair' => false,
                'key' => '',
                'value' => '',
                'text' => $this->mask,
            ];
        }

        $sanitizedValue = $this->sanitizeString($valueSubject);
        if (
            $sanitizedValue === $this->mask
            && $this->restoreMask($decodedProtectedValue, $placeholder) !== $this->mask
        ) {
            return [
                'failedClosed' => true,
                'hasPair' => false,
                'key' => '',
                'value' => '',
                'text' => $this->mask,
            ];
        }

        if ($activePlaceholder === null) {
            $activePlaceholder = $this->createMaskPlaceholder($sanitizedKey . '=' . $sanitizedValue . '=' . $protectedKey);
        }

        $protectedSanitizedKey = $this->protectMask($sanitizedKey, $activePlaceholder);
        $protectedSanitizedValue = $this->protectMask($sanitizedValue, $activePlaceholder);
        $combined = $this->protectMask($protectedKey, $activePlaceholder) . '=' . $protectedSanitizedValue;

        $sanitizedCombined = $this->sanitizeString($combined);
        if (
            $sanitizedCombined === $this->mask
            && $this->restoreMask($protectedKey . '=' . $decodedProtectedValue, $placeholder) !== $this->mask
        ) {
            return [
                'failedClosed' => true,
                'hasPair' => false,
                'key' => '',
                'value' => '',
                'text' => $this->mask,
            ];
        }

        $restoredKey = $this->restoreMask($protectedSanitizedKey, $activePlaceholder);
        $restoredValue = $this->restoreMask($protectedSanitizedValue, $activePlaceholder);
        $restoredCombined = $this->restoreMask($sanitizedCombined, $activePlaceholder);
        $combinedBaseline = $restoredKey . '=' . $restoredValue;

        if ($restoredCombined === $combinedBaseline) {
            return [
                'failedClosed' => false,
                'hasPair' => true,
                'key' => $restoredKey,
                'value' => $restoredValue,
                'text' => $restoredCombined,
            ];
        }

        $keyPrefix = $restoredKey . '=';
        if (substr($restoredCombined, 0, \strlen($keyPrefix)) === $keyPrefix) {
            $updatedValue = \strlen($keyPrefix) < \strlen($restoredCombined)
                ? substr($restoredCombined, \strlen($keyPrefix))
                : '';

            return [
                'failedClosed' => false,
                'hasPair' => true,
                'key' => $restoredKey,
                'value' => $updatedValue,
                'text' => $restoredCombined,
            ];
        }

        return [
            'failedClosed' => false,
            'hasPair' => false,
            'key' => '',
            'value' => '',
            'text' => $restoredCombined,
        ];
    }

    /**
     * @return array{url: string, afterAuthority: int}|null
     */
    private function maskLeadingUrlUserinfoPassword(string $url): ?array
    {
        $schemePos = strpos($url, '://');
        if ($schemePos === false || $schemePos === 0) {
            return null;
        }

        $scheme = substr($url, 0, $schemePos);
        if (preg_match('/^[a-z][a-z0-9+.-]*$/i', $scheme) !== 1) {
            return null;
        }

        $schemePrefix = $scheme . '://';
        $schemeLength = \strlen($schemePrefix);
        if ($schemeLength >= \strlen($url)) {
            return null;
        }

        $rest = substr($url, $schemeLength);
        if (strpos($rest, '@') === false) {
            return null;
        }

        $authorityEnd = strcspn($rest, '/?#');
        $authority = $authorityEnd > 0 ? substr($rest, 0, $authorityEnd) : '';
        $lastAtPos = strrpos($authority, '@');

        if ($lastAtPos !== false) {
            $userinfo = substr($authority, 0, $lastAtPos);
            $hostPart = $lastAtPos + 1 < \strlen($authority) ? substr($authority, $lastAtPos + 1) : '';
            if ($hostPart === '' || strcspn($hostPart, " \t\r\n") !== \strlen($hostPart)) {
                return null;
            }

            $colonPos = strpos($userinfo, ':');
            if ($colonPos === false || $colonPos + 1 >= \strlen($userinfo)) {
                return null;
            }

            $username = substr($userinfo, 0, $colonPos);
            if (strcspn($username, " \t\r\n") !== \strlen($username) || strpos($userinfo, '://') !== false) {
                return null;
            }

            $maskedPrefix = $schemePrefix . $username . ':' . $this->mask . '@' . $hostPart;
            $trailing = $authorityEnd < \strlen($rest) ? substr($rest, $authorityEnd) : '';

            return [
                'url' => $maskedPrefix . $trailing,
                'afterAuthority' => \strlen($maskedPrefix),
            ];
        }

        $colonPos = strpos($authority, ':');
        if ($colonPos === false) {
            return null;
        }

        $username = substr($authority, 0, $colonPos);
        if (
            ($username !== '' && $username[0] === '[')
            || strcspn($username, " \t\r\n") !== \strlen($username)
        ) {
            return null;
        }

        $passwordPrefix = $colonPos + 1 < \strlen($authority) ? substr($authority, $colonPos + 1) : '';
        if (
            $username !== ''
            && ($passwordPrefix === '' || strspn($passwordPrefix, '0123456789') === \strlen($passwordPrefix))
        ) {
            return null;
        }

        $firstAtPos = strpos($rest, '@', $colonPos + 1);
        if ($firstAtPos === false) {
            return null;
        }

        $segmentEnd = $firstAtPos + strcspn($rest, '/?#', $firstAtPos);
        $atSegment = substr($rest, $firstAtPos, $segmentEnd - $firstAtPos);
        $lastAtOffset = strrpos($atSegment, '@');
        if ($lastAtOffset === false) {
            return null;
        }

        $atPos = $firstAtPos + $lastAtOffset;
        $passwordLen = $atPos - $colonPos - 1;
        $password = $passwordLen > 0 ? substr($rest, $colonPos + 1, $passwordLen) : '';
        $hostLen = $segmentEnd - $atPos - 1;
        $hostPart = $hostLen > 0 ? substr($rest, $atPos + 1, $hostLen) : '';
        if (
            $password === ''
            || strpos($password, '://') !== false
            || $hostPart === ''
            || strcspn($hostPart, " \t\r\n") !== \strlen($hostPart)
        ) {
            return null;
        }

        $maskedPrefix = $schemePrefix . $username . ':' . $this->mask . '@' . $hostPart;
        $trailing = $segmentEnd < \strlen($rest) ? substr($rest, $segmentEnd) : '';

        return [
            'url' => $maskedPrefix . $trailing,
            'afterAuthority' => \strlen($maskedPrefix),
        ];
    }

    private function looksLikeUrl(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if ($value[0] === '/' && (strpos($value, '?') !== false || strpos($value, '#') !== false)) {
            return true;
        }

        return strpos($value, '://') !== false
            && preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $value) === 1;
    }

    private function createMaskPlaceholder(string $subject): ?string
    {
        if ($this->mask === '' || strpos($subject, $this->mask) === false) {
            return null;
        }

        $index = 0;
        do {
            $placeholder = 'duckbugmask' . $index . 'x';
            ++$index;
        } while (
            strpos($subject, $placeholder) !== false
            || stripos($this->mask, $placeholder) !== false
            || $this->isSensitiveField($placeholder)
        );

        return $placeholder;
    }

    private function protectMask(string $value, ?string $placeholder): string
    {
        if ($placeholder === null) {
            return $value;
        }

        return str_replace($this->mask, $placeholder, $value);
    }

    private function restoreMask(string $value, ?string $placeholder): string
    {
        if ($placeholder === null) {
            return $value;
        }

        return str_replace($placeholder, $this->mask, $value);
    }

    private function encodeQueryKey(string $decodedKey, string $originalRawKey): string
    {
        return $decodedKey === urldecode($originalRawKey) ? $originalRawKey : rawurlencode($decodedKey);
    }

    private function hasUrlEncoding(string $value): bool
    {
        return strpos($value, '%') !== false || strpos($value, '+') !== false;
    }

    private function unmaskedLength(string $value): int
    {
        if ($this->mask === '') {
            return \strlen($value);
        }

        return \strlen(str_replace($this->mask, '', $value));
    }

    private function sanitizeUrlFragment(string $fragment, int $urlDepth): string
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

                return '#' . $this->sanitizeQueryPart($prefix, $urlDepth) . $this->sanitizeQueryString($query, $urlDepth);
            }

            return '#' . $this->sanitizeQueryPart($body, $urlDepth);
        }

        if ($eqPos !== false) {
            return '#' . $this->sanitizeQueryString($body, $urlDepth);
        }

        return '#' . $this->sanitizeQueryPart($body, $urlDepth);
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
