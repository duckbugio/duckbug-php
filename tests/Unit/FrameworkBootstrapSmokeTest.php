<?php

declare(strict_types=1);

namespace Drupal\Core\Site {
    final class Settings
    {
        /** @var array<string, mixed> */
        public static $values = [];

        /**
         * @param mixed $default
         * @return mixed
         */
        public static function get(string $key, $default = null)
        {
            return \array_key_exists($key, self::$values) ? self::$values[$key] : $default;
        }
    }
}

namespace Drupal\Core\Session {
    interface AccountInterface
    {
    }

    interface AccountProxyInterface extends AccountInterface
    {
    }
}

namespace DuckBug\Tests\Unit {
    use Drupal\Core\Session\AccountProxyInterface;
    use Drupal\Core\Site\Settings;
    use DuckBug\Core\Event;
    use DuckBug\Core\LogEvent;
    use DuckBug\Core\Provider;
    use DuckBug\Core\ProviderSetup;
    use DuckBug\Duck;
    use DuckBug\Integrations\Drupal\DrupalBootstrap;
    use DuckBug\Integrations\Drupal\DuckBugLogger;
    use DuckBug\Integrations\Drupal7\Drupal7Bootstrap;
    use DuckBug\Integrations\WordPress\WordPressBootstrap;
    use PHPUnit\Framework\TestCase;
    use ReflectionClass;
    use ReflectionException;
    use Symfony\Component\HttpFoundation\RequestStack;

    /**
     * @internal
     */
    final class FrameworkBootstrapSmokeTest extends TestCase
    {
        /**
         * @throws ReflectionException
         */
        protected function tearDown(): void
        {
            $this->resetDuckState();
            Settings::$values = [];
            restore_error_handler();
            restore_exception_handler();
        }

        /**
         * @throws ReflectionException
         */
        public function testWordPressBootstrapBootsFromOverrides(): void
        {
            $this->resetDuckState();

            $duck = WordPressBootstrap::boot([
                'dsn' => 'https://duckbug.io',
                'service' => 'wordpress-app',
                'environment' => 'production',
                'release' => 'wp@1.2.3',
            ]);

            self::assertInstanceOf(Duck::class, $duck);
            self::assertSame('wordpress-app', $duck->getScope()->getService());
            self::assertSame('production', $duck->getScope()->getEnvironment());
            self::assertSame('wp@1.2.3', $duck->getScope()->getRelease());
            self::assertSame('duckbug-wordpress', $duck->getScope()->getSDK()['name']);
            self::assertSame('wordpress', $duck->getScope()->getRuntime()['framework']);
        }

        /**
         * @throws ReflectionException
         */
        public function testDrupalBootstrapBootsFromSettings(): void
        {
            $this->resetDuckState();
            Settings::$values['duckbug'] = [
                'dsn' => 'https://duckbug.io',
                'service' => 'drupal-app',
                'environment' => 'stage',
            ];

            $duck = DrupalBootstrap::boot();

            self::assertInstanceOf(Duck::class, $duck);
            self::assertSame('drupal-app', $duck->getScope()->getService());
            self::assertSame('stage', $duck->getScope()->getEnvironment());
            self::assertSame('duckbug-drupal', $duck->getScope()->getSDK()['name']);
            self::assertSame('drupal', $duck->getScope()->getRuntime()['framework']);
        }

        /**
         * @throws ReflectionException
         */
        public function testDrupal7BootstrapBootsFromOverrides(): void
        {
            $this->resetDuckState();

            $duck = Drupal7Bootstrap::boot([
                'dsn' => 'https://duckbug.io',
                'service' => 'drupal7-app',
                'environment' => 'legacy',
            ]);

            self::assertInstanceOf(Duck::class, $duck);
            self::assertSame('drupal7-app', $duck->getScope()->getService());
            self::assertSame('legacy', $duck->getScope()->getEnvironment());
            self::assertSame('duckbug-drupal7', $duck->getScope()->getSDK()['name']);
            self::assertSame('drupal7', $duck->getScope()->getRuntime()['framework']);
        }

        /**
         * @throws ReflectionException
         */
        public function testDrupalLoggerMapsNumericRfc5424LevelsAndStringLevels(): void
        {
            $this->resetDuckState();
            Settings::$values['duckbug'] = [
                'dsn' => 'https://duckbug.io',
                'service' => 'drupal-app',
            ];

            $provider = new class() implements Provider {
                /** @var Event[] */
                public $events = [];

                public function captureEvent(Event $event): void
                {
                    $this->events[] = $event;
                }
            };

            Duck::wake([new ProviderSetup($provider)]);

            $currentUser = new class() implements AccountProxyInterface {
                public function id(): int
                {
                    return 0;
                }

                public function isAuthenticated(): bool
                {
                    return false;
                }
            };

            $logger = new DuckBugLogger(new RequestStack(), $currentUser);

            $expectedLevels = [
                [0, 'FATAL'],
                [1, 'FATAL'],
                [2, 'FATAL'],
                [3, 'ERROR'],
                [4, 'WARN'],
                [5, 'INFO'],
                [6, 'INFO'],
                [7, 'DEBUG'],
                ['3', 'ERROR'],
                ['warning', 'WARN'],
                ['WARN', 'WARN'],
                ['FATAL', 'FATAL'],
            ];

            foreach ($expectedLevels as $case) {
                $logger->log($case[0], 'drupal message', ['channel' => 'system']);
            }

            $logger->log(8, 'out of range level');
            $logger->log(-1, 'negative level');

            self::assertCount(\count($expectedLevels), $provider->events);

            foreach ($expectedLevels as $index => $case) {
                self::assertInstanceOf(LogEvent::class, $provider->events[$index]);
                /** @var LogEvent $logEvent */
                $logEvent = $provider->events[$index];
                self::assertSame($case[1], $logEvent->getLevel());
            }
        }

        /**
         * @throws ReflectionException
         */
        private function resetDuckState(): void
        {
            $reflection = new ReflectionClass(Duck::class);

            foreach (['duck', 'pond'] as $propertyName) {
                $property = $reflection->getProperty($propertyName);
                $property->setAccessible(true);
                $property->setValue(null, null);
            }
        }
    }
}
