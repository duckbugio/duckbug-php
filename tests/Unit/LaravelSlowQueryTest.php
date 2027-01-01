<?php

declare(strict_types=1);

namespace Illuminate\Support {
    if (!class_exists(ServiceProvider::class)) {
        abstract class ServiceProvider
        {
            protected $app;

            public function __construct($app)
            {
                $this->app = $app;
            }
        }
    }
}

namespace DuckBug\Tests\Unit {
    use DuckBug\Core\Event;
    use DuckBug\Core\Provider;
    use DuckBug\Core\ProviderSetup;
    use DuckBug\Duck;
    use DuckBug\Integrations\Laravel\DuckBugServiceProvider;
    use PHPUnit\Framework\TestCase;
    use ReflectionClass;

    /**
     * @internal
     */
    final class LaravelSlowQueryTest extends TestCase
    {
        protected function tearDown(): void
        {
            foreach (['duck', 'pond'] as $name) {
                $property = (new ReflectionClass(Duck::class))->getProperty($name);
                $property->setAccessible(true);
                $property->setValue(null, null);
            }
            restore_error_handler();
            restore_exception_handler();
        }

        public function testLogsOnlySlowQueriesAndNeverTheirValues(): void
        {
            $events = $this->eventsWithThreshold(500);

            self::assertCount(1, $events);
            $payload = (string)json_encode($events[0]->getPayload());
            self::assertStringContainsString('Slow query: select * from users where email = ?', $payload);
            self::assertStringContainsString('"durationMs":750.5', $payload);
            self::assertStringNotContainsString('hidden', $payload);
        }

        public function testIsOffWithoutThreshold(): void
        {
            self::assertSame([], $this->eventsWithThreshold(null));
        }

        /**
         * @param mixed $threshold
         * @return Event[]
         */
        private function eventsWithThreshold($threshold): array
        {
            $provider = new class() implements Provider {
                /** @var Event[] */
                public $events = [];

                public function captureEvent(Event $event): void
                {
                    $this->events[] = $event;
                }
            };
            Duck::wake([new ProviderSetup($provider)]);

            $database = new class() {
                /** @var callable[] */
                public $listeners = [];

                public function listen(callable $listener): void
                {
                    $this->listeners[] = $listener;
                }
            };
            $config = new class($threshold) {
                private $threshold;

                public function __construct($threshold)
                {
                    $this->threshold = $threshold;
                }

                public function get(string $key)
                {
                    return $key === 'duckbug.slow_query_ms' ? $this->threshold : null;
                }
            };
            $app = new class(['db' => $database, 'config' => $config]) {
                private $services;

                public function __construct(array $services)
                {
                    $this->services = $services;
                }

                public function bound(string $name): bool
                {
                    return isset($this->services[$name]);
                }

                public function make(string $name)
                {
                    return $this->services[$name];
                }
            };
            (new DuckBugServiceProvider($app))->boot();

            foreach ([12.0, 750.5] as $time) {
                foreach ($database->listeners as $listener) {
                    $listener((object)[
                        'sql' => "select *\n from users where email = ?",
                        'bindings' => ['hidden'],
                        'time' => $time,
                        'connectionName' => 'mysql',
                    ]);
                }
            }

            return $provider->events;
        }
    }
}
