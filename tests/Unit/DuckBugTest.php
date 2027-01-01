<?php

declare(strict_types=1);

namespace Unit;

use DuckBug\Core\Client;
use DuckBug\Core\ErrorEvent;
use DuckBug\Core\Event;
use DuckBug\Core\LogEvent;
use DuckBug\Core\Provider;
use DuckBug\Core\ProviderSetup;
use DuckBug\Core\Sanitizer;
use DuckBug\Duck;
use DuckBug\HttpClient\HttpClientInterface;
use DuckBug\HttpClient\TransportResult;
use DuckBug\Providers\DuckBugProvider;
use Exception;
use InvalidArgumentException;
use JsonSerializable;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use stdClass;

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

        $extraObject = new stdClass();
        $extraObject->password = 'obj-secret';
        $extraObject->safe = 'visible';

        $dtoObject = new class() implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return [
                    'token' => 'dto-token',
                    'safe' => 'ok',
                ];
            }
        };

        $duck = Duck::wake([new ProviderSetup($provider)], ['ssn', 'credit_card']);
        $duck
            ->setTag('password', 'scope-pass')
            ->setTag('module', 'billing')
            ->setUser(['id' => 7, 'email' => 'user@example.com', 'token' => 'user-token', 'ssn' => '123-45-6789'])
            ->setExtra(['api_key' => 'extra-key', 'nested' => ['credit_card' => '4111-1111'], 'obj' => $extraObject, 'safe' => 'ok'])
            ->addBreadcrumb(['message' => 'Submit payment', 'data' => ['password' => 'crumb-pass', 'step' => 1]]);

        $duck->quack(new Exception('Payment failed'), [
            'password' => 'ctx-pass',
            'credit_card' => '4111-2222',
            'nested' => ['ssn' => '999-99-9999', 'token' => 'ctx-token', 'safe' => 'keep'],
            'dto' => $dtoObject,
            'tags' => ['secret' => 'tag-secret', 'region' => 'eu'],
            'dTags' => ['ssn:direct-ssn', 'password:inline-pass'],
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
        self::assertContains('ssn:***', $errorEvent->getContext()['dTags']);
        self::assertNotContains('ssn:direct-ssn', $errorEvent->getContext()['dTags']);
        self::assertContains('password:***', $errorEvent->getContext()['dTags']);
        self::assertNotContains('password:inline-pass', $errorEvent->getContext()['dTags']);

        self::assertSame('***', $payload['context']['password']);
        self::assertSame('***', $payload['context']['credit_card']);
        self::assertSame('***', $payload['context']['dto']['token']);
        self::assertSame('ok', $payload['context']['dto']['safe']);
        self::assertContains('ssn:***', $payload['context']['dTags']);
        self::assertNotContains('ssn:direct-ssn', $payload['context']['dTags']);
        self::assertContains('password:***', $payload['context']['dTags']);
        self::assertNotContains('password:inline-pass', $payload['context']['dTags']);
        self::assertSame('***', $payload['user']['token']);
        self::assertSame('***', $payload['user']['ssn']);
        self::assertSame('user@example.com', $payload['user']['email']);
        self::assertSame('***', $payload['extra']['api_key']);
        self::assertSame('***', $payload['extra']['nested']['credit_card']);
        self::assertSame('***', $payload['extra']['obj']['password']);
        self::assertSame('visible', $payload['extra']['obj']['safe']);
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

        $encodedPayload = json_encode($payload);
        self::assertIsString($encodedPayload);
        self::assertStringNotContainsString('obj-secret', $encodedPayload);
        self::assertStringNotContainsString('dto-token', $encodedPayload);
        self::assertStringNotContainsString('direct-ssn', $encodedPayload);
        self::assertStringNotContainsString('inline-pass', $encodedPayload);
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
            'token=tok_sec'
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
        self::assertStringNotContainsString('tok_sec', $traceString);
        self::assertStringContainsString('throwWithSensitiveArgs(', $traceString);
        self::assertStringContainsString('***', $traceString);

        if (!$this->isExceptionArgsIgnored()) {
            self::assertStringContainsString("'alice'", $traceString);
            self::assertStringContainsString("'token=***'", $traceString);
        }
    }

    public function testTraceArgumentsMaskNamedVariadicArgsAndHandlePhp84Closures(): void
    {
        $client = new Client();
        $sanitizer = new Sanitizer(['password', 'token']);
        $method = new ReflectionMethod(Client::class, 'formatTraceArguments');
        $method->setAccessible(true);

        $variadicResult = $method->invoke(
            $client,
            ['class' => self::class, 'function' => 'throwWithVariadicArgs'],
            ['login', 'password' => 'variadic-secret', 'note' => 'token=tok_sec'],
            $sanitizer
        );

        self::assertSame("'login', ***, 'token=***'", $variadicResult);

        $closureResult = $method->invoke(
            $client,
            ['class' => self::class, 'function' => '{closure:/path/file.php:123}'],
            ['alice', 'token=tok_sec'],
            $sanitizer
        );

        self::assertSame("'alice', 'token=***'", $closureResult);

        if (version_compare(PHP_VERSION, '8.0.0', '>=') && !$this->isExceptionArgsIgnored()) {
            $provider = new class() implements Provider {
                /** @var Event|null */
                public $event;

                public function captureEvent(Event $event): void
                {
                    $this->event = $event;
                }
            };

            $duck = Duck::wake([new ProviderSetup($provider)]);
            /** @var Exception $exception */
            $exception = \call_user_func_array(
                [$this, 'throwWithVariadicArgs'],
                ['login', 'password' => 'variadic-secret', 'note' => 'safe']
            );
            $duck->quack($exception);

            self::assertInstanceOf(ErrorEvent::class, $provider->event);
            /** @var ErrorEvent $errorEvent */
            $errorEvent = $provider->event;
            $traceString = $errorEvent->getStacktraceAsString();

            self::assertStringNotContainsString('variadic-secret', $traceString);
            self::assertStringContainsString("'login'", $traceString);
            self::assertStringContainsString("'safe'", $traceString);
            self::assertStringContainsString('***', $traceString);
        }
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
        $duck->setTransaction('GET /reset?token=scope-token');
        $duck->captureError(E_USER_WARNING, 'Invalid pin=9876', __FILE__, __LINE__, ['pin' => '9876', 'user' => 'bob']);
        $duck->error('Login failed with password=secret-pw', [
            'password' => 'secret-pw',
            'pin' => '9876',
            'attempt' => 2,
            'dTags' => ['pin:9876', 'module:auth'],
        ]);

        $transaction = $duck->startTransaction('POST /auth?token=tx-token', 'http.server');
        $transaction->setContext(['password' => 'tx-secret', 'route' => '/auth']);
        $span = $transaction->startChild('db.query', "SELECT * FROM users WHERE password = 'db-secret' AND pin = '9876'");
        $span->setData(['pin' => '9876', 'table' => 'users']);
        $span->finish('ok');
        $httpSpan = $transaction->startChild('http.client', 'GET https://api.test/users?token=span-tok&page=1');
        $httpSpan->finish('ok');
        $transaction->finish('ok');
        $duck->captureTransaction($transaction);

        self::assertCount(3, $provider->events);

        $errorPayload = $provider->events[0]->getPayload();
        self::assertSame('Invalid pin=***', $errorPayload['message']);
        self::assertSame('GET /reset?token=***', $errorPayload['transaction']);
        self::assertSame('***', $errorPayload['context']['pin']);
        self::assertSame('bob', $errorPayload['context']['user']);

        $logEvent = $provider->events[1];
        self::assertInstanceOf(LogEvent::class, $logEvent);
        /** @var LogEvent $logEvent */
        self::assertSame('Login failed with password=***', $logEvent->getMessage());
        self::assertSame('GET /reset?token=***', $logEvent->getPayload()['transaction']);
        self::assertSame('***', $logEvent->getContext()['password']);
        self::assertSame('***', $logEvent->getContext()['pin']);
        self::assertSame(2, $logEvent->getContext()['attempt']);
        self::assertContains('pin:***', $logEvent->getContext()['dTags']);
        self::assertNotContains('pin:9876', $logEvent->getContext()['dTags']);
        self::assertContains('pin:***', $logEvent->getPayload()['context']['dTags']);
        self::assertNotContains('pin:9876', $logEvent->getPayload()['context']['dTags']);

        $txPayload = $provider->events[2]->getPayload();
        self::assertSame('POST /auth?token=***', $txPayload['transaction']);
        self::assertSame('***', $txPayload['context']['password']);
        self::assertSame('/auth', $txPayload['context']['route']);
        self::assertSame("SELECT * FROM users WHERE password = '***' AND pin = '***'", $txPayload['spans'][0]['description']);
        self::assertSame('***', $txPayload['spans'][0]['data']['pin']);
        self::assertSame('users', $txPayload['spans'][0]['data']['table']);
        self::assertSame('GET https://api.test/users?token=***&page=1', $txPayload['spans'][1]['description']);
    }

    public function testPasswordAndTokenAreMaskedInBreadcrumbsLogsTransactionsSpansAndUrl(): void
    {
        /** @var HttpClientInterface|MockObject $httpClient */
        $httpClient = $this->createMock(HttpClientInterface::class);
        /** @var array<string, array<string, mixed>> $sentByType */
        $sentByType = [];

        $httpClient->expects(self::exactly(3))
            ->method('send')
            ->willReturnCallback(static function (string $dsn, string $type, array $data) use (&$sentByType): TransportResult {
                $sentByType[$type] = $data;

                return new TransportResult(202);
            });

        $provider = DuckBugProvider::create('https://duckbug.io', false, true, 1, 1, 1);
        $reflection = new ReflectionClass($provider);
        $clientProperty = $reflection->getProperty('client');
        $clientProperty->setAccessible(true);
        $clientProperty->setValue($provider, $httpClient);

        $duck = Duck::wake([new ProviderSetup($provider)]);
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest(
            'POST',
            'https://example.com/auth?password=url-pass-1&token=url-tok-1&page=2#token=url-frag-tok-1&password=url-frag-pass-1'
        );

        $pond = Duck::getPond();
        $pond->setRequest($request);

        try {
            $duck->addBreadcrumb([
                'category' => 'http.client',
                'message' => 'POST https://api.example.com/login?password=crumb-msg-pass&token=crumb-msg-tok',
                'data' => [
                    'password' => 'crumb-data-pass',
                    'token' => 'crumb-data-tok',
                    'nested' => [
                        'password' => 'crumb-nested-pass',
                        'token' => 'crumb-nested-tok',
                    ],
                    'step' => 1,
                ],
            ]);

            $duck->quack(new Exception('Checkout failed'), [
                'password' => 'err-ctx-pass',
                'token' => 'err-ctx-tok',
                'safe' => 'err-ok',
            ]);

            $duck->error('Log auth failure', [
                'password' => 'log-ctx-pass',
                'token' => 'log-ctx-tok',
                'nested' => [
                    'password' => 'log-nested-pass',
                    'token' => 'log-nested-tok',
                ],
                'dTags' => ['password:log-tag-pass', 'token:log-tag-tok', 'module:auth'],
                'attempt' => 3,
            ]);

            $transaction = $duck->startTransaction('POST /auth?password=tx-name-pass&token=tx-name-tok', 'http.server');
            $transaction->setContext([
                'password' => 'tx-ctx-pass',
                'token' => 'tx-ctx-tok',
                'nested' => [
                    'password' => 'tx-nested-pass',
                    'token' => 'tx-nested-tok',
                ],
                'dTags' => ['password:tx-tag-pass', 'token:tx-tag-tok', 'module:auth'],
                'route' => '/auth',
            ]);

            $span = $transaction->startChild(
                'http.client',
                'POST https://api.example.com/token?password=span-desc-pass&token=span-desc-tok&page=1'
            );
            $span->setData([
                'password' => 'span-data-pass',
                'token' => 'span-data-tok',
                'nested' => [
                    'password' => 'span-nested-pass',
                    'token' => 'span-nested-tok',
                ],
                'service' => 'auth',
            ]);
            $span->finish('ok');
            $transaction->finish('ok');
            $duck->captureTransaction($transaction);
        } finally {
            $pond->clearRequest();
        }

        self::assertArrayHasKey(Event::TYPE_ERROR, $sentByType);
        self::assertArrayHasKey(Event::TYPE_LOG, $sentByType);
        self::assertArrayHasKey(Event::TYPE_TRANSACTION, $sentByType);

        $expectedUrl = 'https://example.com/auth?password=***&token=***&page=2#token=***&password=***';
        $allSecrets = [
            'url-pass-1',
            'url-tok-1',
            'url-frag-tok-1',
            'url-frag-pass-1',
            'crumb-msg-pass',
            'crumb-msg-tok',
            'crumb-data-pass',
            'crumb-data-tok',
            'crumb-nested-pass',
            'crumb-nested-tok',
            'err-ctx-pass',
            'err-ctx-tok',
            'log-ctx-pass',
            'log-ctx-tok',
            'log-nested-pass',
            'log-nested-tok',
            'log-tag-pass',
            'log-tag-tok',
            'tx-name-pass',
            'tx-name-tok',
            'tx-ctx-pass',
            'tx-ctx-tok',
            'tx-nested-pass',
            'tx-nested-tok',
            'tx-tag-pass',
            'tx-tag-tok',
            'span-desc-pass',
            'span-desc-tok',
            'span-data-pass',
            'span-data-tok',
            'span-nested-pass',
            'span-nested-tok',
        ];

        foreach ($sentByType as $type => $payload) {
            self::assertSame($expectedUrl, $payload['url'], $type);
            self::assertSame(
                'POST https://api.example.com/login?password=***&token=***',
                $payload['breadcrumbs'][0]['message'],
                $type
            );
            self::assertSame('***', $payload['breadcrumbs'][0]['data']['password'], $type);
            self::assertSame('***', $payload['breadcrumbs'][0]['data']['token'], $type);
            self::assertSame('***', $payload['breadcrumbs'][0]['data']['nested']['password'], $type);
            self::assertSame('***', $payload['breadcrumbs'][0]['data']['nested']['token'], $type);
            self::assertSame(1, $payload['breadcrumbs'][0]['data']['step'], $type);

            $encoded = json_encode($payload);
            self::assertIsString($encoded);
            foreach ($allSecrets as $secret) {
                self::assertStringNotContainsString($secret, $encoded, sprintf('Secret "%s" leaked in %s payload', $secret, $type));
            }
        }

        $logPayload = $sentByType[Event::TYPE_LOG];
        self::assertSame('***', $logPayload['context']['password']);
        self::assertSame('***', $logPayload['context']['token']);
        self::assertSame('***', $logPayload['context']['nested']['password']);
        self::assertSame('***', $logPayload['context']['nested']['token']);
        self::assertSame(3, $logPayload['context']['attempt']);
        self::assertContains('password:***', $logPayload['context']['dTags']);
        self::assertContains('token:***', $logPayload['context']['dTags']);
        self::assertContains('module:auth', $logPayload['context']['dTags']);

        $txPayload = $sentByType[Event::TYPE_TRANSACTION];
        self::assertSame('POST /auth?password=***&token=***', $txPayload['transaction']);
        self::assertSame('***', $txPayload['context']['password']);
        self::assertSame('***', $txPayload['context']['token']);
        self::assertSame('***', $txPayload['context']['nested']['password']);
        self::assertSame('***', $txPayload['context']['nested']['token']);
        self::assertSame('/auth', $txPayload['context']['route']);
        self::assertContains('password:***', $txPayload['context']['dTags']);
        self::assertContains('token:***', $txPayload['context']['dTags']);
        self::assertSame(
            'POST https://api.example.com/token?password=***&token=***&page=1',
            $txPayload['spans'][0]['description']
        );
        self::assertSame('***', $txPayload['spans'][0]['data']['password']);
        self::assertSame('***', $txPayload['spans'][0]['data']['token']);
        self::assertSame('***', $txPayload['spans'][0]['data']['nested']['password']);
        self::assertSame('***', $txPayload['spans'][0]['data']['nested']['token']);
        self::assertSame('auth', $txPayload['spans'][0]['data']['service']);
    }

    public function testThrowableInLogContextAndExtraDoesNotLeakTraceArguments(): void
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
            'token=tok_sec'
        );

        $duck->setExtra(['cause' => $exception]);
        $duck->error('Auth request failed', ['exception' => $exception]);

        self::assertInstanceOf(LogEvent::class, $provider->event);
        /** @var LogEvent $logEvent */
        $logEvent = $provider->event;
        $payload = $logEvent->getPayload();

        self::assertIsArray($payload['context']['exception']);
        self::assertSame(Exception::class, $payload['context']['exception']['type']);
        self::assertSame(
            'Auth failed for password=*** and {"ssn": "***"}',
            $payload['context']['exception']['message']
        );
        self::assertIsArray($payload['context']['exception']['previous']);
        self::assertSame(
            'Root cause: api_key=*** Authorization: ***',
            $payload['context']['exception']['previous']['message']
        );
        self::assertIsArray($payload['extra']['cause']);
        self::assertSame(
            'Auth failed for password=*** and {"ssn": "***"}',
            $payload['extra']['cause']['message']
        );

        $encodedPayload = json_encode($payload);
        self::assertIsString($encodedPayload);
        self::assertStringNotContainsString('super-secret-pass', $encodedPayload);
        self::assertStringNotContainsString('super-secret-pa', $encodedPayload);
        self::assertStringNotContainsString('123-45-6789', $encodedPayload);
        self::assertStringNotContainsString('tok_sec', $encodedPayload);
        self::assertStringNotContainsString('sk_live_999', $encodedPayload);
        self::assertStringNotContainsString('secret-jwt', $encodedPayload);
        self::assertStringNotContainsString('throwWithSensitiveArgs', $encodedPayload);
    }

    public function testEmptyExceptionMessageFallsBackToExceptionClassName(): void
    {
        foreach (['', '   '] as $emptyMessage) {
            $provider = new class() implements Provider {
                /** @var Event|null */
                public $event;

                public function captureEvent(Event $event): void
                {
                    $this->event = $event;
                }
            };

            $duck = Duck::wake([new ProviderSetup($provider)]);
            $duck->quack(new RuntimeException($emptyMessage));

            self::assertInstanceOf(ErrorEvent::class, $provider->event);
            /** @var ErrorEvent $errorEvent */
            $errorEvent = $provider->event;
            self::assertSame(RuntimeException::class, $errorEvent->getMessage());
            self::assertSame(RuntimeException::class, $errorEvent->getPayload()['message']);
        }
    }

    public function testLogAcceptsCanonicalWarnAndFatalLevels(): void
    {
        $cases = [
            'WARN' => ['flag' => 'enabledWarning', 'normalized' => 'WARN'],
            'warn' => ['flag' => 'enabledWarning', 'normalized' => 'WARN'],
            'FATAL' => ['flag' => 'enabledCritical', 'normalized' => 'FATAL'],
            'fatal' => ['flag' => 'enabledAlert', 'normalized' => 'FATAL'],
            ' FATAL ' => ['flag' => 'enabledEmergency', 'normalized' => 'FATAL'],
        ];

        foreach ($cases as $inputLevel => $expected) {
            $provider = new class() implements Provider {
                /** @var Event|null */
                public $event;

                public function captureEvent(Event $event): void
                {
                    $this->event = $event;
                }
            };

            $setup = new ProviderSetup(
                $provider,
                false,
                false,
                false,
                false,
                $expected['flag'] === 'enabledWarning',
                false,
                $expected['flag'] === 'enabledCritical',
                $expected['flag'] === 'enabledAlert',
                $expected['flag'] === 'enabledEmergency'
            );

            $duck = Duck::wake([$setup]);
            $duck->log($inputLevel, 'spec level message');

            self::assertInstanceOf(LogEvent::class, $provider->event, sprintf('Expected level %s to be captured', $inputLevel));
            /** @var LogEvent $logEvent */
            $logEvent = $provider->event;
            self::assertSame($expected['normalized'], $logEvent->getLevel());
            self::assertSame($expected['normalized'], $logEvent->getPayload()['level']);
        }
    }

    public function testCanonicalWarnAndFatalRespectDisabledFlags(): void
    {
        $warnProvider = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $duck = Duck::wake([
            new ProviderSetup($warnProvider, true, true, true, true, false, true, true, true, true),
        ]);
        $duck->log('WARN', 'disabled warning');
        self::assertNull($warnProvider->event);

        $fatalProvider = new class() implements Provider {
            /** @var Event|null */
            public $event;

            public function captureEvent(Event $event): void
            {
                $this->event = $event;
            }
        };

        $duck = Duck::wake([
            new ProviderSetup($fatalProvider, true, true, true, true, true, true, false, false, false),
        ]);
        $duck->log('FATAL', 'disabled fatal');
        self::assertNull($fatalProvider->event);
    }

    public function testWakeRejectsAnythingButProviderSetups(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('element "0" is stdClass');

        /** @psalm-suppress InvalidArgument */
        Duck::wake([new stdClass()]);
    }

    private function isExceptionArgsIgnored(): bool
    {
        $value = ini_get('zend.exception_ignore_args');

        return $value !== false && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param mixed ...$rest
     */
    private function throwWithVariadicArgs(string $action, ...$rest): Exception
    {
        return new Exception('Variadic failure for ' . $action . ' (' . \count($rest) . ')');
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
