<?php

declare(strict_types=1);

namespace DuckBug\Integrations\Drupal;

use Drupal\Core\Session\AccountProxyInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\RequestStack;

final class DuckBugLogger extends AbstractLogger
{
    /** @var RequestStack */
    private $requestStack;

    /** @var AccountProxyInterface */
    private $currentUser;

    public function __construct(RequestStack $requestStack, AccountProxyInterface $currentUser)
    {
        $this->requestStack = $requestStack;
        $this->currentUser = $currentUser;
    }

    /**
     * @param mixed $level
     * @param mixed $message
     * @param array<string, mixed> $context
     * @psalm-suppress MoreSpecificImplementedParamType
     */
    public function log($level, $message, array $context = []): void
    {
        $duck = DrupalBootstrap::boot();
        if ($duck === null) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();
        DrupalBootstrap::synchronizeScope($duck, $request, $this->currentUser);

        $channel = isset($context['channel']) && is_scalar($context['channel'])
            ? trim((string)$context['channel'])
            : null;

        $duck->log(
            self::normalizeLevel($level),
            (string)$message,
            array_merge(
                DrupalContext::buildEventContext('logger', [
                    'channel' => $channel,
                ]),
                ['drupalLogContext' => $context]
            )
        );
    }

    /**
     * Drupal's LoggerChannel translates PSR-3 levels to RFC 5424 integers (0-7)
     * before dispatching to tagged logger services.
     *
     * @param mixed $level
     */
    private static function normalizeLevel($level): string
    {
        if (!\is_int($level) && !\is_string($level)) {
            return '';
        }

        $normalized = \is_int($level) ? (string)$level : strtoupper(trim($level));

        switch ($normalized) {
            case '0':
                return 'EMERGENCY';
            case '1':
                return 'ALERT';
            case '2':
                return 'CRITICAL';
            case '3':
                return 'ERROR';
            case '4':
                return 'WARNING';
            case '5':
                return 'NOTICE';
            case '6':
                return 'INFO';
            case '7':
                return 'DEBUG';
            default:
                return $normalized;
        }
    }
}
