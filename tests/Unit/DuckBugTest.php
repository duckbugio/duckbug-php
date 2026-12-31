<?php

declare(strict_types=1);

namespace Unit;

use DuckBug\Core\ErrorEvent;
use DuckBug\Core\Event;
use DuckBug\Core\LogEvent;
use DuckBug\Core\Provider;
use DuckBug\Core\ProviderSetup;
use DuckBug\Duck;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class DuckBugTest extends TestCase
{
    public function testSingletonInstance(): void
    {
        $duck = Duck::wake();
        self::assertInstanceOf(Duck::class, $duck);
        self::assertSame($duck, Duck::get());
    }

    public function testQuackCalledIfEnabled(): void
    {
        $logger = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $setup = new ProviderSetup($logger, true);
        $duck = Duck::wake([$setup], ['password']);
        $duck->quack(new Exception('Test'));

        self::assertInstanceOf(Event::class, $logger->event);
        self::assertInstanceOf(ErrorEvent::class, $logger->event);
        self::assertSame(Event::TYPE_ERROR, $logger->event->getType());
    }

    public function testErrorEventCarriesTypedData(): void
    {
        $logger = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $duck = Duck::wake([new ProviderSetup($logger)]);
        $exception = new Exception('Typed error test');
        $duck->quack($exception, ['extra_key' => 'extra_val']);

        self::assertInstanceOf(ErrorEvent::class, $logger->event);
        /** @var ErrorEvent $errorEvent */
        $errorEvent = $logger->event;
        self::assertSame($exception, $errorEvent->getException());
        self::assertSame('Typed error test', $errorEvent->getMessage());
        self::assertSame($exception->getFile(), $errorEvent->getFile());
        self::assertSame($exception->getLine(), $errorEvent->getLine());
        self::assertSame(['extra_key' => 'extra_val'], $errorEvent->getContext());
        self::assertTrue($errorEvent->isHandled());
        self::assertSame('manual', $errorEvent->getMechanism());
        self::assertNotEmpty($errorEvent->getStacktrace());
        self::assertNotEmpty($errorEvent->getStacktraceAsString());
    }

    public function testQuackNotCalledIfDisabled(): void
    {
        $logger = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $setup = new ProviderSetup($logger, false);
        $duck = Duck::wake([$setup], ['password']);
        $duck->quack(new Exception('Test'));

        self::assertNull($logger->event);
    }

    public function testMultipleProvidersAreCalled(): void
    {
        $called = [];

        $makeLogger = function (string $id) use (&$called) {
            return new class($id, $called) implements Provider {
                private $id;
                private $calledRef;

                public function __construct($id, &$calledRef)
                {
                    $this->id = $id;
                    $this->calledRef = &$calledRef;
                }

                public function captureEvent(Event $event): void
                {
                    $this->calledRef[] = $this->id;
                }
            };
        };

        $logger1 = $makeLogger('A');
        $logger2 = $makeLogger('B');

        $duck = Duck::wake([
            new ProviderSetup($logger1, true),
            new ProviderSetup($logger2, true),
        ]);

        $duck->quack(new Exception('Test'));

        self::assertEquals(['A', 'B'], $called);
    }

    public function testLogRespectsLevelFlags(): void
    {
        $levels = [
            'debug' => ['flag' => 'enabledDebug', 'normalized' => 'DEBUG'],
            'info' => ['flag' => 'enabledInfo', 'normalized' => 'INFO'],
            'notice' => ['flag' => 'enabledNotice', 'normalized' => 'INFO'],
            'warning' => ['flag' => 'enabledWarning', 'normalized' => 'WARN'],
            'error' => ['flag' => 'enabledError', 'normalized' => 'ERROR'],
            'critical' => ['flag' => 'enabledCritical', 'normalized' => 'FATAL'],
            'alert' => ['flag' => 'enabledAlert', 'normalized' => 'FATAL'],
            'emergency' => ['flag' => 'enabledEmergency', 'normalized' => 'FATAL'],
        ];

        foreach ($levels as $level => $settings) {
            $logger = new class() implements Provider {
                /** @var Event|null */
                public $event;

                public function captureEvent(Event $event): void
                {
                    $this->event = $event;
                }
            };

            $setup = new ProviderSetup(
                $logger,
                false,
                $settings['flag'] === 'enabledDebug',
                $settings['flag'] === 'enabledInfo',
                $settings['flag'] === 'enabledNotice',
                $settings['flag'] === 'enabledWarning',
                $settings['flag'] === 'enabledError',
                $settings['flag'] === 'enabledCritical',
                $settings['flag'] === 'enabledAlert',
                $settings['flag'] === 'enabledEmergency'
            );

            $duck = Duck::wake([$setup]);
            $duck->log(strtoupper($level), 'msg', ['a' => 1]);

            self::assertInstanceOf(LogEvent::class, $logger->event);
            self::assertSame(Event::TYPE_LOG, $logger->event->getType());

            /** @var LogEvent $logEvent */
            $logEvent = $logger->event;
            self::assertSame($settings['normalized'], $logEvent->getLevel());
            self::assertSame('msg', $logEvent->getMessage());
            self::assertSame(['a' => 1], $logEvent->getContext());

            self::assertSame($settings['normalized'], $logEvent->getPayload()['level']);
            self::assertSame('msg', $logEvent->getPayload()['message']);
        }
    }

    public function testLogSkipsWhenLevelDisabled(): void
    {
        $logger = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $setup = new ProviderSetup($logger, false, false, false, false, false, false, false, false, false);
        $duck = Duck::wake([$setup]);

        $duck->log('debug', 'should not log');
        self::assertNull($logger->event);
    }

    public function testUnknownLogLevelIsIgnored(): void
    {
        $logger = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $setup = new ProviderSetup($logger);
        $duck = Duck::wake([$setup]);
        $duck->log('unknownLevel', 'msg');

        self::assertNull($logger->event);
    }

    public function testScopeMetadataIsSentToProvider(): void
    {
        $provider = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $duck = Duck::wake([new ProviderSetup($provider)]);
        $duck
            ->setTag('module', 'billing')
            ->setRelease('1.2.3')
            ->setEnvironment('production')
            ->setRequestId('req-42')
            ->addBreadcrumb(['message' => 'step']);

        $duck->warning('Something went wrong');

        self::assertInstanceOf(Event::class, $provider->event);
        self::assertSame('logs', $provider->event->getType());
        self::assertSame('1.2.3', $provider->event->getPayload()['release']);
        self::assertSame('production', $provider->event->getPayload()['environment']);
        self::assertContains('module:billing', $provider->event->getPayload()['dTags']);
        self::assertSame('req-42', $provider->event->getPayload()['requestId']);
    }

    public function testSensitiveFieldsSanitizeExceptionContextAndScope(): void
    {
        $provider = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $duck = Duck::wake([new ProviderSetup($provider)], ['ssn', 'credit_card']);
        $duck
            ->setTag('password', 'scope-pass')
            ->setTag('module', 'billing')
            ->setUser(['id' => 7, 'email' => 'user@example.com', 'token' => 'user-token', 'ssn' => '123-45-6789'])
            ->setExtra(['api_key' => 'extra-key', 'nested' => ['credit_card' => '4111-1111'], 'safe' => 'ok'])
            ->addBreadcrumb(['message' => 'Submit payment', 'data' => ['password' => 'crumb-pass', 'step' => 1]]);

        $duck->quack(new Exception('Payment failed'), [
            'password' => 'ctx-pass',
            'credit_card' => '4111-2222',
            'nested' => ['ssn' => '999-99-9999', 'token' => 'ctx-token', 'safe' => 'keep'],
            'tags' => ['secret' => 'tag-secret', 'region' => 'eu'],
            'dTags' => ['ssn:direct-ssn'],
        ]);

        self::assertInstanceOf(ErrorEvent::class, $provider->event);
        /** @var ErrorEvent $errorEvent */
        $errorEvent = $provider->event;
        $payload = $errorEvent->getPayload();

        self::assertSame('***', $errorEvent->getContext()['password']);
        self::assertSame('***', $errorEvent->getContext()['credit_card']);
        self::assertSame('***', $errorEvent->getContext()['nested']['ssn']);
        self::assertSame('***', $errorEvent->getContext()['nested']['token']);
        self::assertSame('keep', $errorEvent->getContext()['nested']['safe']);

        self::assertSame('***', $payload['context']['password']);
        self::assertSame('***', $payload['context']['credit_card']);
        self::assertSame('***', $payload['user']['token']);
        self::assertSame('***', $payload['user']['ssn']);
        self::assertSame('user@example.com', $payload['user']['email']);
        self::assertSame('***', $payload['extra']['api_key']);
        self::assertSame('***', $payload['extra']['nested']['credit_card']);
        self::assertSame('ok', $payload['extra']['safe']);
        self::assertSame('***', $payload['breadcrumbs'][0]['data']['password']);
        self::assertSame(1, $payload['breadcrumbs'][0]['data']['step']);

        self::assertContains('password:***', $payload['dTags']);
        self::assertContains('secret:***', $payload['dTags']);
        self::assertContains('ssn:***', $payload['dTags']);
        self::assertContains('module:billing', $payload['dTags']);
        self::assertContains('region:eu', $payload['dTags']);
        self::assertNotContains('password:scope-pass', $payload['dTags']);
        self::assertNotContains('ssn:direct-ssn', $payload['dTags']);
    }

    public function testSensitiveFieldsSanitizeExceptionMessageCausesAndStacktrace(): void
    {
        $provider = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $duck = Duck::wake([new ProviderSetup($provider)], ['ssn']);
        $exception = $this->throwWithSensitiveArgs(
            'alice',
            'super-secret-pass',
            '123-45-6789',
            'https://api.test?token=tok_secret&page=1'
        );

        $duck->quack($exception);

        self::assertInstanceOf(ErrorEvent::class, $provider->event);
        /** @var ErrorEvent $errorEvent */
        $errorEvent = $provider->event;
        $payload = $errorEvent->getPayload();

        self::assertSame(
            'Auth failed for password=*** and {"ssn": "***"}',
            $errorEvent->getMessage()
        );
        self::assertSame(
            'Auth failed for password=*** and {"ssn": "***"}',
            $payload['exception']['value']
        );
        self::assertSame(
            'Root cause: api_key=*** Authorization: ***',
            $payload['exception']['causes'][0]['value']
        );

        $traceString = $errorEvent->getStacktraceAsString();
        self::assertStringNotContainsString('super-secret-pass', $traceString);
        self::assertStringNotContainsString('123-45-6789', $traceString);
        self::assertStringNotContainsString('tok_secret', $traceString);
        self::assertStringContainsString("'alice'", $traceString);
        self::assertStringContainsString('throwWithSensitiveArgs(', $traceString);
        self::assertStringContainsString('***', $traceString);
    }

    public function testSensitiveFieldsSanitizeCaptureErrorLogsAndTransactions(): void
    {
        $provider = new class() implements Provider {
            /** @var Event[] */
            public $events = [];

            public function captureEvent(Event $event): void
            {
                $this->events[] = $event;
            }
        };

        $duck = Duck::wake([new ProviderSetup($provider)], ['pin']);
        $duck->captureError(E_USER_WARNING, 'Invalid pin=9876', __FILE__, __LINE__, ['pin' => '9876', 'user' => 'bob']);
        $duck->error('Login failed with password=secret-pw', ['password' => 'secret-pw', 'pin' => '9876', 'attempt' => 2]);

        $transaction = $duck->startTransaction('POST /auth', 'http.server');
        $transaction->setContext(['password' => 'tx-secret', 'route' => '/auth']);
        $span = $transaction->startChild('db.query', 'Select user');
        $span->setData(['pin' => '9876', 'table' => 'users']);
        $span->finish('ok');
        $transaction->finish('ok');
        $duck->captureTransaction($transaction);

        self::assertCount(3, $provider->events);

        $errorPayload = $provider->events[0]->getPayload();
        self::assertSame('Invalid pin=***', $errorPayload['message']);
        self::assertSame('***', $errorPayload['context']['pin']);
        self::assertSame('bob', $errorPayload['context']['user']);

        $logEvent = $provider->events[1];
        self::assertInstanceOf(LogEvent::class, $logEvent);
        /** @var LogEvent $logEvent */
        self::assertSame('Login failed with password=***', $logEvent->getMessage());
        self::assertSame('***', $logEvent->getContext()['password']);
        self::assertSame('***', $logEvent->getContext()['pin']);
        self::assertSame(2, $logEvent->getContext()['attempt']);

        $txPayload = $provider->events[2]->getPayload();
        self::assertSame('***', $txPayload['context']['password']);
        self::assertSame('/auth', $txPayload['context']['route']);
        self::assertSame('***', $txPayload['spans'][0]['data']['pin']);
        self::assertSame('users', $txPayload['spans'][0]['data']['table']);
    }

    private function throwWithSensitiveArgs(
        string $username,
        string $password,
        string $ssn,
        string $url
    ): Exception {
        $previous = new Exception('Root cause: api_key=sk_live_999 Authorization: Bearer secret-jwt');

        return new Exception('Auth failed for password=' . $password . ' and {"ssn": "' . $ssn . '"}', 0, $previous);
    }
}
