<?php

declare(strict_types=1);

namespace DuckBug\Integrations\Laravel;

use DuckBug\Duck;
use DuckBug\Integrations\ErrorHandlerIntegration;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * @psalm-suppress UndefinedClass
 */
final class DuckBugServiceProvider extends ServiceProvider
{
    private const MAX_QUERY_LENGTH = 2000;

    public function boot(): void
    {
        try {
            $duck = Duck::get();
        } catch (Throwable $exception) {
            return;
        }

        (new ErrorHandlerIntegration($duck->getClient()))->register();
        $this->logSlowQueries($duck);
    }

    /**
     * Sends the text of a slow query with its placeholders; the bound values are never read.
     */
    private function logSlowQueries(Duck $duck): void
    {
        $threshold = $this->app->make('config')->get('duckbug.slow_query_ms');

        if (!is_numeric($threshold) || $threshold <= 0 || !$this->app->bound('db')) {
            return;
        }

        $this->app->make('db')->listen(static function ($query) use ($duck, $threshold): void {
            if ($query->time < $threshold) {
                return;
            }

            $text = trim((string)preg_replace('/\s+/', ' ', $query->sql));
            $duck->log('WARN', 'Slow query: ' . mb_substr($text, 0, self::MAX_QUERY_LENGTH), [
                'durationMs' => $query->time,
                'thresholdMs' => (float)$threshold,
                'connection' => $query->connectionName,
            ]);
        });
    }
}
