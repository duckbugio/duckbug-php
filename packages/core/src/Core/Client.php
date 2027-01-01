<?php

declare(strict_types=1);

namespace DuckBug\Core;

use DuckBug\Pond;
use ErrorException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

final class Client implements LoggerInterface
{
    use LoggerTrait;

    /** @var ProviderSetup[] */
    private $setups;

    /** @var Scope */
    private $scope;

    /** @var Pond */
    private $pond;

    /**
     * @param ProviderSetup[] $setups
     */
    public function __construct(array $setups = [], ?Scope $scope = null, ?Pond $pond = null)
    {
        /** @var mixed $setup */
        foreach ($setups as $key => $setup) {
            if (!$setup instanceof ProviderSetup) {
                throw new InvalidArgumentException(sprintf(
                    'Duck::wake() expects a list of %s, element "%s" is %s.',
                    ProviderSetup::class,
                    (string)$key,
                    \is_object($setup) ? \get_class($setup) : \gettype($setup)
                ));
            }
        }

        $this->setups = $setups;
        $this->scope = $scope ?: new Scope();
        $this->pond = $pond ?: Pond::ripple();
        $this->scope->setSDK(['name' => 'duckbug-php']);
        $this->scope->setRuntime($this->defaultRuntimeContext());
    }

    public function getScope(): Scope
    {
        return $this->scope;
    }

    public function getPond(): Pond
    {
        return $this->pond;
    }

    /**
     * @param mixed $value
     */
    public function setTag(string $key, $value): self
    {
        $this->scope->setTag($key, $value);

        return $this;
    }

    /** @param array<string, scalar|null> $tags */
    public function setTags(array $tags): self
    {
        $this->scope->setTags($tags);

        return $this;
    }

    /** @param array<string, mixed>|null $user */
    public function setUser(?array $user): self
    {
        $this->scope->setUser($user);

        return $this;
    }

    public function setRelease(?string $release): self
    {
        $this->scope->setRelease($release);

        return $this;
    }

    public function setEnvironment(?string $environment): self
    {
        $this->scope->setEnvironment($environment);

        return $this;
    }

    public function setDist(?string $dist): self
    {
        $this->scope->setDist($dist);

        return $this;
    }

    public function setServerName(?string $serverName): self
    {
        $this->scope->setServerName($serverName);

        return $this;
    }

    public function setService(?string $service): self
    {
        $this->scope->setService($service);

        return $this;
    }

    public function setRequestId(?string $requestId): self
    {
        $this->scope->setRequestId($requestId);

        return $this;
    }

    public function setTransaction(?string $transaction): self
    {
        $this->scope->setTransaction($transaction);

        return $this;
    }

    public function setTrace(?string $traceId, ?string $spanId = null): self
    {
        $this->scope->setTrace($traceId, $spanId);

        return $this;
    }

    public function setFingerprint(?string $fingerprint): self
    {
        $this->scope->setFingerprint($fingerprint);

        return $this;
    }

    public function setPlatform(string $platform): self
    {
        $this->scope->setPlatform($platform);

        return $this;
    }

    /** @param array<string, mixed> $extra */
    public function setExtra(array $extra): self
    {
        $this->scope->setExtra($extra);

        return $this;
    }

    /** @param array<string, mixed> $sdk */
    public function setSDK(array $sdk): self
    {
        $this->scope->setSDK(array_merge(['name' => 'duckbug-php'], $sdk));

        return $this;
    }

    /** @param array<string, mixed> $runtime */
    public function setRuntime(array $runtime): self
    {
        $this->scope->setRuntime(array_merge($this->defaultRuntimeContext(), $runtime));

        return $this;
    }

    /** @param array<string, mixed> $breadcrumb */
    public function addBreadcrumb(array $breadcrumb): self
    {
        $this->scope->addBreadcrumb($breadcrumb);

        return $this;
    }

    public function clearBreadcrumbs(): self
    {
        $this->scope->clearBreadcrumbs();

        return $this;
    }

    public function clearUser(): self
    {
        $this->scope->clearUser();

        return $this;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function quack(Throwable $exception, array $context = []): void
    {
        $this->captureException($exception, $context, true, 'manual');
    }

    /**
     * @param array<string, mixed> $context
     */
    public function captureException(
        Throwable $exception,
        array $context = [],
        bool $handled = true,
        string $mechanism = 'manual'
    ): void {
        $sanitizedContext = $this->sanitizeEventContext($context, $this->pond->getSanitizer());
        $event = new ErrorEvent(
            $exception,
            $sanitizedContext,
            $handled,
            $mechanism,
            $this->buildErrorPayload($exception, $sanitizedContext, $handled, $mechanism)
        );

        foreach ($this->setups as $setup) {
            if (!$setup->enabledThrowable) {
                continue;
            }
            $setup->provider->captureEvent($event);
        }
    }

    public function captureError(
        int $severity,
        string $message,
        string $file,
        int $line,
        array $context = [],
        bool $handled = false,
        string $mechanism = 'error_handler'
    ): void {
        /** @var array<string, mixed> $context */
        $this->captureException(new ErrorException($message, 0, $severity, $file, $line), $context, $handled, $mechanism);
    }

    /**
     * @param mixed $level
     * @param string $message
     * @param array<string, mixed> $context
     * @psalm-suppress MoreSpecificImplementedParamType
     */
    public function log($level, $message, array $context = []): void
    {
        $rawLevel = strtoupper(trim((string)$level));
        $normalizedLevel = $this->normalizeLevel($rawLevel);
        if ($normalizedLevel === null) {
            return;
        }

        $sanitizer = $this->pond->getSanitizer();
        $sanitizedMessage = $sanitizer->sanitizeString($message);
        $sanitizedContext = $this->sanitizeEventContext($context, $sanitizer);

        $event = new LogEvent(
            $normalizedLevel,
            $sanitizedMessage,
            $sanitizedContext,
            $this->buildLogPayload($normalizedLevel, $sanitizedMessage, $sanitizedContext)
        );

        foreach ($this->setups as $setup) {
            if (!$this->isLevelEnabled($setup, $rawLevel)) {
                continue;
            }
            $setup->provider->captureEvent($event);
        }
    }

    public function flush(): void
    {
        foreach ($this->setups as $setup) {
            if ($setup->provider instanceof FlushableProvider) {
                $setup->provider->flush();
            }
        }
    }

    public function startTransaction(string $name, string $op = 'custom'): Transaction
    {
        return new Transaction(
            $name,
            $op,
            $this->generateTraceId(),
            $this->generateSpanId(),
            $this->getMicroTime(),
            function (): string {
                return $this->generateSpanId();
            }
        );
    }

    public function captureTransaction(Transaction $transaction): void
    {
        $event = new TransactionEvent($transaction, $this->buildTransactionPayload($transaction));

        foreach ($this->setups as $setup) {
            $setup->provider->captureEvent($event);
        }
    }

    /**
     * Mints an event id in the only shape ingest accepts: the server validates
     * the field as uuid4, so a random UUID with the version and variant bits
     * set is what makes an event deduplicable rather than rejected with 400.
     *
     * It is public because the id is not optional for anyone assembling an
     * ingest payload by hand instead of going through this client - see
     * DuckBugProvider::ensureEventId().
     */
    public static function generateEventId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function buildLogPayload(string $level, string $message, array $context): array
    {
        $payload = $this->buildBasePayload($context);
        $payload['time'] = $this->getMicroTime();
        $payload['level'] = $level;
        $payload['message'] = $message;
        $payload['context'] = $context;

        return $payload;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function buildErrorPayload(
        Throwable $exception,
        array $context,
        bool $handled,
        string $mechanism
    ): array {
        $payload = $this->buildBasePayload($context);
        $payload['time'] = $this->getMicroTime();
        $payload['message'] = $this->resolveErrorMessage($exception);
        $payload['file'] = $exception->getFile();
        $payload['line'] = $exception->getLine();
        $payload['stacktrace'] = $this->extractFrames($exception);
        $payload['stacktraceAsString'] = $this->formatThrowable($exception);
        $payload['exception'] = $this->buildThrowablePayload($exception, $handled, $mechanism);
        $payload['context'] = $context;
        $payload['handled'] = $handled;
        $payload['mechanism'] = $mechanism;

        return $payload;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function buildBasePayload(array $context): array
    {
        $sanitizer = $this->pond->getSanitizer();
        $metadata = $this->scope->toMetadata();
        $requestContext = $this->pond->getContext();
        $mergedTags = $this->mergeTags(
            /** @var array<string, string> $dTags */
            $metadata['dTags'],
            $context
        );
        $sanitizedTags = array_values(array_unique(array_map(static function (string $tag) use ($sanitizer): string {
            return $sanitizer->sanitizeTag($tag);
        }, $mergedTags)));

        return [
            'eventId' => self::generateEventId(),
            'platform' => $metadata['platform'],
            'release' => $metadata['release'],
            'environment' => $metadata['environment'],
            'dist' => $metadata['dist'],
            'serverName' => $metadata['serverName'],
            'service' => $metadata['service'],
            'requestId' => $metadata['requestId'],
            'transaction' => $metadata['transaction'] !== null ? $sanitizer->sanitizeString($metadata['transaction']) : null,
            'traceId' => $metadata['traceId'],
            'spanId' => $metadata['spanId'],
            'fingerprint' => $metadata['fingerprint'],
            'dTags' => $sanitizedTags,
            'sdk' => $metadata['sdk'],
            'runtime' => $metadata['runtime'],
            'breadcrumbs' => $sanitizer->sanitizeListOfMaps($metadata['breadcrumbs']),
            'extra' => $sanitizer->sanitizeContext($metadata['extra']),
            'user' => $metadata['user'] !== null ? $sanitizer->sanitizeContext($metadata['user']) : null,
            'ip' => $requestContext['ip'],
            'url' => $requestContext['url'],
            'method' => $requestContext['method'],
            'headers' => $requestContext['headers'],
            'queryParams' => $requestContext['queryParams'],
            'bodyParams' => $requestContext['bodyParams'],
            'cookies' => $requestContext['cookies'],
            'session' => $requestContext['session'],
            'files' => $requestContext['files'],
            'env' => $requestContext['env'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTransactionPayload(Transaction $transaction): array
    {
        $sanitizer = $this->pond->getSanitizer();
        $payload = $this->buildBasePayload([]);
        $endTimestampMs = $transaction->getEndTimestampMs();
        $spans = [];

        foreach ($transaction->getSpans() as $span) {
            $spanPayload = $span->toPayload();
            if (isset($spanPayload['description']) && \is_string($spanPayload['description'])) {
                $spanPayload['description'] = $sanitizer->sanitizeString($spanPayload['description']);
            }
            if (isset($spanPayload['data']) && \is_array($spanPayload['data'])) {
                /** @var array<string, mixed> $spanData */
                $spanData = $spanPayload['data'];
                $spanPayload['data'] = $sanitizer->sanitizeContext($spanData);
            }
            $spans[] = $spanPayload;
        }

        $transactionContext = $transaction->getContext();

        $payload['traceId'] = $transaction->getTraceId();
        $payload['spanId'] = $transaction->getSpanId();
        $payload['transaction'] = $sanitizer->sanitizeString($transaction->getName());
        $payload['op'] = $transaction->getOp();
        $payload['status'] = $transaction->getStatus();
        $payload['context'] = $transactionContext !== null ? $this->sanitizeEventContext($transactionContext, $sanitizer) : null;
        $payload['measurements'] = !empty($transaction->getMeasurements()) ? $transaction->getMeasurements() : null;
        $payload['spans'] = !empty($spans) ? $spans : null;
        $payload['startTime'] = $transaction->getStartTimestampMs();
        $payload['endTime'] = $endTimestampMs !== null ? $endTimestampMs : $transaction->getStartTimestampMs();
        $payload['duration'] = $transaction->getDurationMs();

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildThrowablePayload(Throwable $exception, bool $handled, string $mechanism): array
    {
        $sanitizer = $this->pond->getSanitizer();
        $payload = [
            'type' => \get_class($exception),
            'value' => $sanitizer->sanitizeString($exception->getMessage()),
            'code' => $this->normalizeThrowableCode($exception),
            'handled' => $handled,
            'mechanism' => $mechanism,
            'stacktrace' => $this->extractFrames($exception),
        ];

        $causes = $this->buildThrowableCauses($exception->getPrevious());
        if (!empty($causes)) {
            $payload['causes'] = $causes;
        }

        return $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildThrowableCauses(?Throwable $exception): array
    {
        $sanitizer = $this->pond->getSanitizer();
        $causes = [];

        while ($exception !== null) {
            $cause = [
                'type' => \get_class($exception),
                'value' => $sanitizer->sanitizeString($exception->getMessage()),
                'code' => $this->normalizeThrowableCode($exception),
                'stacktrace' => $this->extractFrames($exception),
            ];

            $causes[] = $cause;
            $exception = $exception->getPrevious();
        }

        return $causes;
    }

    /**
     * @return int|string
     */
    private function normalizeThrowableCode(Throwable $exception)
    {
        return $exception->getCode();
    }

    private function getMicroTime(): int
    {
        return (int)round(microtime(true) * 1000);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractFrames(Throwable $exception): array
    {
        $frames = [[
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'function' => null,
            'class' => \get_class($exception),
            'type' => null,
        ]];

        foreach ($exception->getTrace() as $frame) {
            $frames[] = [
                'file' => $frame['file'] ?? null,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'] ?? null,
                'class' => $frame['class'] ?? null,
                'type' => $frame['type'] ?? null,
            ];
        }

        return $frames;
    }

    private function resolveErrorMessage(Throwable $exception): string
    {
        $message = $this->pond->getSanitizer()->sanitizeString($exception->getMessage());

        return trim($message) !== '' ? $message : \get_class($exception);
    }

    private function formatThrowable(Throwable $exception): string
    {
        $sanitizer = $this->pond->getSanitizer();
        $lines = [
            \get_class($exception) . ': ' . $sanitizer->sanitizeString($exception->getMessage()),
        ];

        $trace = $exception->getTrace();
        $index = 0;

        foreach ($trace as $frame) {
            $location = isset($frame['file'])
                ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')'
                : '[internal function]';

            $class = $frame['class'] ?? '';
            $type = $frame['type'] ?? '';
            $function = $frame['function'] ?? '';
            $args = isset($frame['args'])
                ? $this->formatTraceArguments($frame, $frame['args'], $sanitizer)
                : '';

            $lines[] = sprintf('#%d %s: %s%s%s(%s)', $index, $location, $class, $type, $function, $args);
            ++$index;
        }

        $lines[] = sprintf('#%d {main}', $index);

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $frame
     * @param array<array-key, mixed> $args
     */
    private function formatTraceArguments(array $frame, array $args, Sanitizer $sanitizer): string
    {
        if (empty($args)) {
            return '';
        }

        $parameters = $this->resolveFrameParameters($frame);
        $formatted = [];
        $argIndex = 0;

        /** @var mixed $arg */
        foreach ($args as $argKey => $arg) {
            $parameterName = $parameters['names'][$argIndex] ?? null;
            if ($parameterName === null && $parameters['variadicIndex'] !== null && $argIndex >= $parameters['variadicIndex']) {
                $parameterName = $parameters['variadicName'];
            }

            $isSensitiveArg = (\is_string($argKey) && $sanitizer->isSensitiveField($argKey))
                || ($parameterName !== null && $sanitizer->isSensitiveField($parameterName));

            if ($isSensitiveArg) {
                $formatted[] = $sanitizer->getMask();
            } else {
                $formatted[] = $this->formatTraceArgument($arg, $sanitizer);
            }

            ++$argIndex;
        }

        return implode(', ', $formatted);
    }

    /**
     * @param array<string, mixed> $frame
     * @return array{names: array<int, string>, variadicIndex: int|null, variadicName: string|null}
     */
    private function resolveFrameParameters(array $frame): array
    {
        $result = [
            'names' => [],
            'variadicIndex' => null,
            'variadicName' => null,
        ];

        $function = isset($frame['function']) && \is_string($frame['function']) ? $frame['function'] : '';
        if ($function === '' || strpos($function, '{closure') !== false) {
            return $result;
        }

        $class = isset($frame['class']) && \is_string($frame['class']) ? $frame['class'] : '';

        try {
            if ($class !== '') {
                if (!class_exists($class, false) && !interface_exists($class, false)) {
                    return $result;
                }
                $reflection = new ReflectionMethod($class, $function);
            } else {
                if (!\function_exists($function)) {
                    return $result;
                }
                $reflection = new ReflectionFunction($function);
            }

            foreach ($reflection->getParameters() as $index => $parameter) {
                $name = $parameter->getName();
                $result['names'][$index] = $name;
                if ($parameter->isVariadic()) {
                    $result['variadicIndex'] = $index;
                    $result['variadicName'] = $name;
                }
            }
        } catch (Throwable $ignored) {
            return $result;
        }

        return $result;
    }

    /**
     * @param mixed $arg
     */
    private function formatTraceArgument($arg, Sanitizer $sanitizer): string
    {
        if ($arg === null) {
            return 'NULL';
        }

        if (\is_bool($arg)) {
            return $arg ? 'true' : 'false';
        }

        if (\is_int($arg) || \is_float($arg)) {
            return (string)$arg;
        }

        if (\is_array($arg)) {
            return 'Array';
        }

        if (\is_object($arg)) {
            return 'Object(' . \get_class($arg) . ')';
        }

        if (\is_resource($arg)) {
            return 'Resource id #' . (int)$arg;
        }

        if (\is_string($arg)) {
            $sanitized = $sanitizer->sanitizeString($arg);
            if (mb_strlen($sanitized, 'UTF-8') > 15) {
                $sanitized = mb_substr($sanitized, 0, 15, 'UTF-8') . '...';
            }

            return "'" . $sanitized . "'";
        }

        return \gettype($arg);
    }

    /** @return array<string, string> */
    private function defaultRuntimeContext(): array
    {
        return [
            'language' => 'php',
            'version' => PHP_VERSION,
            'sapi' => \PHP_SAPI,
            'os' => PHP_OS,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function sanitizeEventContext(array $context, Sanitizer $sanitizer): array
    {
        $sanitizedContext = $sanitizer->sanitizeContext($context);

        foreach (['dTags', 'tags'] as $field) {
            if (!isset($sanitizedContext[$field])) {
                continue;
            }

            if (\is_string($sanitizedContext[$field])) {
                $sanitizedContext[$field] = $sanitizer->sanitizeTag($sanitizedContext[$field]);
                continue;
            }

            if (!\is_array($sanitizedContext[$field])) {
                continue;
            }

            $tagValues = $sanitizedContext[$field];

            /** @var mixed $value */
            foreach ($tagValues as $key => $value) {
                if (\is_string($value)) {
                    $tagValues[$key] = $sanitizer->sanitizeTag($value);
                }
            }

            $sanitizedContext[$field] = $tagValues;
        }

        return $sanitizedContext;
    }

    /**
     * @param string[] $scopeTags
     * @param array<string, mixed> $context
     * @return string[]
     */
    private function mergeTags(array $scopeTags, array $context): array
    {
        $tags = $scopeTags;

        foreach (['dTags', 'tags'] as $field) {
            if (!isset($context[$field]) || !\is_array($context[$field])) {
                continue;
            }

            /** @var mixed $value */
            foreach ($context[$field] as $key => $value) {
                if (!is_scalar($value) && $value !== null) {
                    continue;
                }

                $tag = \is_string($key)
                    ? (
                        $value === null
                            ? trim($key)
                            : trim($key) . ':' . trim((string)$value)
                    )
                    : trim((string)$value);
                if ($tag === '') {
                    continue;
                }

                $tags[] = $tag;
            }
        }

        return array_values(array_unique($tags));
    }

    private function normalizeLevel(string $level): ?string
    {
        $level = strtoupper(trim($level));

        switch ($level) {
            case 'DEBUG':
                return 'DEBUG';
            case 'INFO':
            case 'NOTICE':
                return 'INFO';
            case 'WARN':
            case 'WARNING':
                return 'WARN';
            case 'ERROR':
                return 'ERROR';
            case 'FATAL':
            case 'CRITICAL':
            case 'ALERT':
            case 'EMERGENCY':
                return 'FATAL';
            default:
                return null;
        }
    }

    private function isLevelEnabled(ProviderSetup $setup, string $rawLevel): bool
    {
        $rawLevel = strtoupper(trim($rawLevel));

        switch ($rawLevel) {
            case 'DEBUG':
                return $setup->enabledDebug;
            case 'INFO':
                return $setup->enabledInfo;
            case 'NOTICE':
                return $setup->enabledNotice;
            case 'WARN':
            case 'WARNING':
                return $setup->enabledWarning;
            case 'ERROR':
                return $setup->enabledError;
            case 'FATAL':
                return $setup->enabledCritical || $setup->enabledAlert || $setup->enabledEmergency;
            case 'CRITICAL':
                return $setup->enabledCritical;
            case 'ALERT':
                return $setup->enabledAlert;
            case 'EMERGENCY':
                return $setup->enabledEmergency;
            default:
                return false;
        }
    }

    private function generateTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function generateSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
