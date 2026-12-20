<?php

namespace EklundLabs\Monitoring;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class MonitoringServiceProvider extends ServiceProvider
{
    private const LOG_LEVELS = ['debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3, 'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/eklundlabs-monitoring.php', 'eklundlabs-monitoring');

        $this->app->singleton(Recorder::class, function ($app) {
            $c = $app['config']['eklundlabs-monitoring'];
            $t = $c['transport'] ?? [];
            return new Recorder(
                new Transport(
                    $c['url'],
                    $c['token'],
                    (float) ($t['connect_timeout'] ?? 1.0),
                    (float) ($t['timeout'] ?? 2.0),
                    (int) ($t['backoff_seconds'] ?? 30),
                ),
                (string) $c['app'],
                (string) $c['env'],
                (float) ($c['sample_rate'] ?? 1.0),
                (float) ($c['always_keep_slower_than_ms'] ?? 1000),
                (int) ($c['max_spans_per_trace'] ?? 2000),
                (int) ($t['batch_size'] ?? 50),
                (float) ($t['flush_interval'] ?? 2.0),
                release: is_scalar($c['release'] ?? null) && (string) $c['release'] !== '' ? (string) $c['release'] : null,
                sdk: self::sdk(),
            );
        });
    }

    /**
     * This package and its installed version, as Composer recorded it, such
     * as monitoring-laravel@0.5.0. Monitoring shows it on the site.
     */
    public static function sdk(): string
    {
        $version = \Composer\InstalledVersions::isInstalled('eklundlabs/monitoring-laravel')
            ? (string) \Composer\InstalledVersions::getPrettyVersion('eklundlabs/monitoring-laravel')
            : 'unknown';

        return 'monitoring-laravel@' . ltrim($version, 'v');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/eklundlabs-monitoring.php' => config_path('eklundlabs-monitoring.php')], 'eklundlabs-monitoring-config');
            // registered before the checks below, so it can explain a missing key
            $this->commands([Console\TestCommand::class, Console\InstallCommand::class]);
        }

        $config = $this->app['config']['eklundlabs-monitoring'];
        if (! ($config['enabled'] ?? false) || empty($config['token'])) {
            return;
        }

        try {
            $recorder = $this->app->make(Recorder::class);
            $events = $this->app->make(Dispatcher::class);

            $this->watchRequests($recorder, $events, $config);
            $this->watchQueue($recorder, $events);
            $this->watchConsole($recorder, $events, $config);
            $this->watchQueries($recorder, $events, $config);
            $this->watchEvents($recorder, $events, $config);
            $this->watchCache($recorder, $events, $config);
            $this->watchHttpClient($recorder, $events, $config);
            $this->watchMail($recorder, $events, $config);
            $this->watchLogs($recorder, $events, $config);
            $this->watchExceptions($recorder);

            // A run still open when the process ends never finished by itself:
            // PHP died of a fatal error, or the code called exit().
            register_shutdown_function(static function () use ($recorder) {
                try {
                    self::finishAtShutdown($recorder, error_get_last());
                } catch (\Throwable) {
                }
            });
        } catch (\Throwable) {
            // never let monitoring break the app
        }
    }

    /**
     * @param  array{type: int, message: string, file: string, line: int}|null  $error
     */
    private static function finishAtShutdown(Recorder $r, ?array $error): void
    {
        $fatal = $error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0;

        while ($current = $r->current()) {
            // Laravel reports a fatal error itself when it can; this is for when it could not
            if ($fatal && ! array_filter($current['spans'], fn ($s) => $s['type'] === 'exception')) {
                $r->span('exception', 'FatalError', 0, [
                    'message' => mb_substr((string) $error['message'], 0, 2000),
                    'file' => Recorder::relativePath((string) $error['file']),
                    'line' => (int) $error['line'],
                ]);
            }
            if ($current['kind'] === 'request') {
                if ($current['name'] === 'pending') {
                    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
                    $r->update(['name' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' unknown', 'meta' => array_filter(['url' => $path])]);
                }
                $code = $fatal ? 500 : (http_response_code() ?: 500);
                $r->finish((string) ($current['status'] ?? $code));
            } else {
                // 'exited': the code called exit(), and PHP does not say with which code
                $r->finish($fatal ? 'failed' : 'exited');
            }
        }
        $r->flush(true);
    }

    /** Run a listener, swallowing anything it throws. */
    private static function safe(callable $fn): \Closure
    {
        return static function (...$args) use ($fn) {
            try {
                $fn(...$args);
            } catch (\Throwable) {
            }
        };
    }

    // ------------------------------------------------------------ requests

    private function watchRequests(Recorder $r, Dispatcher $events, array $config): void
    {
        $startRequest = function ($request = null) use ($r) {
            $r->reset();
            $start = $request?->server('REQUEST_TIME_FLOAT')
                ?? ($_SERVER['REQUEST_TIME_FLOAT'] ?? (defined('LARAVEL_START') ? LARAVEL_START : microtime(true)));
            $r->start('request', 'pending', (float) $start);
        };

        if (! $this->app->runningInConsole()) {
            $startRequest();
        }

        // Octane keeps the app in memory: one trace per request
        if (class_exists(\Laravel\Octane\Events\RequestReceived::class)) {
            $events->listen(\Laravel\Octane\Events\RequestReceived::class, self::safe(fn ($e) => $startRequest($e->request)));
            $events->listen(\Laravel\Octane\Events\RequestTerminated::class, self::safe(function () use ($r) {
                $this->finishRequest($r);
            }));
        }

        $ignore = $config['ignore_paths'] ?? [];
        $events->listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, self::safe(function ($e) use ($r, $ignore) {
            $current = $r->current();
            if (! $current || $current['kind'] !== 'request') {
                return;
            }
            $request = $e->request;
            if ($ignore && $request->is(...$ignore)) {
                $r->discard();
                return;
            }
            $route = $request->route();
            $uri = $route ? '/' . ltrim($route->uri(), '/') : null;
            $meta = ['method' => $request->getMethod(), 'url' => '/' . ltrim($request->path(), '/')];
            if ($route && $route->getName()) {
                $meta['route_name'] = $route->getName();
            }
            if ($route && is_string($action = $route->getActionName()) && $action !== 'Closure') {
                $meta['action'] = $action;
            }
            $r->update([
                'name' => $request->getMethod() . ' ' . ($uri ?? 'unmatched route'),
                'status' => (string) $e->response->getStatusCode(),
                'user' => $this->userId(),
                'meta' => $meta,
            ]);
        }));

        // runs after the response has been sent to the browser (PHP-FPM)
        $this->app->terminating(self::safe(function () use ($r) {
            if (! $this->app->runningInConsole()) {
                $this->finishRequest($r);
            }
        }));
    }

    private function finishRequest(Recorder $r): void
    {
        $current = $r->current();
        if ($current && $current['kind'] === 'request') {
            if ($current['name'] === 'pending') {
                // the request never reached RequestHandled (fatal error, early exit)
                $r->update(['name' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' unknown', 'status' => $current['status'] ?? '500']);
            }
            $r->finish();
        }
        $r->flush(true);
    }

    private function userId(): ?string
    {
        try {
            $guard = $this->app['auth']->guard();
            // hasUser() avoids triggering a query just to find the id
            if (method_exists($guard, 'hasUser') && ! $guard->hasUser()) {
                return null;
            }
            $id = $guard->id();
            return $id === null ? null : (string) $id;
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------ queue

    private function watchQueue(Recorder $r, Dispatcher $events): void
    {
        // Stamp every pushed job with ids so its run links back to the
        // request (or job, or command) that dispatched it.
        \Illuminate\Queue\Queue::createPayloadUsing(function ($connection, $queue, $payload) use ($r) {
            try {
                $jobId = Recorder::newId();
                $r->span('job_queued', (string) ($payload['displayName'] ?? 'job'), 0, array_filter([
                    'queue' => $queue,
                    'connection' => $connection,
                    'job_trace_id' => $jobId,
                    'delay' => $payload['delay'] ?? null,
                ], fn ($v) => $v !== null));
                return ['eklundlabs-monitoring' => ['id' => $jobId, 'parent' => $r->currentId()]];
            } catch (\Throwable) {
                return [];
            }
        });

        $events->listen(\Illuminate\Queue\Events\JobProcessing::class, self::safe(function ($e) use ($r) {
            $payload = $e->job->payload();
            $attempt = $e->job->attempts();
            $id = $payload['eklundlabs-monitoring']['id'] ?? null;
            if ($id && $attempt > 1) {
                $id .= '-' . $attempt;
            }
            $r->start('job', $e->job->resolveName(), null, $id, $payload['eklundlabs-monitoring']['parent'] ?? $r->currentId(), [
                'queue' => $e->job->getQueue(),
                'connection' => $e->connectionName,
                'attempt' => $attempt,
            ]);
        }));

        $finishJob = function (string $status, ?\Throwable $ex = null) use ($r) {
            $current = $r->current();
            if (! $current || $current['kind'] !== 'job') {
                return;
            }
            if ($ex) {
                $r->exception($ex);
            }
            $r->finish($status);
            if (! $r->isRecording()) {
                $r->flush();
            }
        };

        $events->listen(\Illuminate\Queue\Events\JobProcessed::class, self::safe(fn ($e) => $finishJob($e->job->isReleased() ? 'released' : 'processed')));
        $events->listen(\Illuminate\Queue\Events\JobFailed::class, self::safe(fn ($e) => $finishJob('failed', $e->exception)));
        if (class_exists(\Illuminate\Queue\Events\JobReleasedAfterException::class)) {
            $events->listen(\Illuminate\Queue\Events\JobReleasedAfterException::class, self::safe(fn ($e) => $finishJob('released')));
        }
        $events->listen(\Illuminate\Queue\Events\JobExceptionOccurred::class, self::safe(fn ($e) => $r->exception($e->exception)));
        // The worker kills itself right after this, so the attempt is closed
        // here. When it was the last attempt, JobFailed has closed it already.
        if (class_exists(\Illuminate\Queue\Events\JobTimedOut::class)) {
            $events->listen(\Illuminate\Queue\Events\JobTimedOut::class, self::safe(function ($e) use ($r, $finishJob) {
                if (($r->current()['kind'] ?? null) !== 'job') {
                    return;
                }
                $r->update(['meta' => ['timed_out' => true]]);
                $finishJob('failed', class_exists(\Illuminate\Queue\TimeoutExceededException::class)
                    ? \Illuminate\Queue\TimeoutExceededException::forJob($e->job)
                    : null);
            }));
        }

        // idle workers still send what they have; stopping workers send everything
        $events->listen(\Illuminate\Queue\Events\Looping::class, self::safe(fn () => $r->isRecording() ?: $r->flush()));
        $events->listen(\Illuminate\Queue\Events\WorkerStopping::class, self::safe(fn () => $r->flush(true)));
    }

    // ------------------------------------------------------------ console

    private function watchConsole(Recorder $r, Dispatcher $events, array $config): void
    {
        // schedule:finish only reports a background task's result, which is recorded below
        $ignored = fn (?string $name) => ! $name || $name === 'schedule:finish' || Str::is($config['ignore_commands'] ?? [], $name);

        $events->listen(\Illuminate\Console\Events\CommandStarting::class, self::safe(function ($e) use ($r, $ignored) {
            if (! $ignored($e->command)) {
                $r->start('command', $e->command, null, null, $r->currentId());
            }
        }));
        $events->listen(\Illuminate\Console\Events\CommandFinished::class, self::safe(function ($e) use ($r, $ignored) {
            $current = $r->current();
            if ($ignored($e->command) || ! $current || $current['kind'] !== 'command') {
                return;
            }
            $r->update(['meta' => ['exit_code' => $e->exitCode]]);
            $r->finish($e->exitCode === 0 ? 'processed' : 'failed');
            // Laravel reports what a failed command threw after this event,
            // so the run waits for it and is sent when the process ends.
            if ($e->exitCode === 0 || ! $r->holdsLastFinished()) {
                $r->flush(true);
            }
        }));

        // the command as written in the schedule, without the "'php' 'artisan'" in front
        $taskName = fn ($task) => $task->description ?: ($task->command ? rtrim(ltrim(Str::after($task->command, 'artisan'), " '\"")) : 'Closure');
        $events->listen(\Illuminate\Console\Events\ScheduledTaskStarting::class, self::safe(function ($e) use ($r, $taskName) {
            $r->start('scheduled', $taskName($e->task), null, null, null, ['expression' => $e->task->expression]);
        }));
        $events->listen(\Illuminate\Console\Events\ScheduledTaskFinished::class, self::safe(function ($e) use ($r) {
            if (($r->current()['kind'] ?? null) !== 'scheduled') {
                return;
            }
            // a background task has only been started here: how it went is
            // known when schedule:finish reports it, below
            if ($e->task->runInBackground ?? false) {
                $r->discard();
                return;
            }
            $r->finish(($e->task->exitCode ?? 0) === 0 ? 'processed' : 'failed');
            $r->flush(true);
        }));
        if (class_exists(\Illuminate\Console\Events\ScheduledBackgroundTaskFinished::class)) {
            $events->listen(\Illuminate\Console\Events\ScheduledBackgroundTaskFinished::class, self::safe(function ($e) use ($r, $taskName) {
                $exitCode = $e->task->exitCode ?? 0;
                $r->start('scheduled', $taskName($e->task), null, null, null, ['expression' => $e->task->expression, 'background' => true, 'exit_code' => $exitCode]);
                $r->finish($exitCode === 0 ? 'processed' : 'failed');
                $r->flush(true);
            }));
        }
        $events->listen(\Illuminate\Console\Events\ScheduledTaskFailed::class, self::safe(function ($e) use ($r) {
            if (($r->current()['kind'] ?? null) === 'scheduled') {
                $r->exception($e->exception);
                $r->finish('failed');
                $r->flush(true);
            }
        }));
    }

    // ------------------------------------------------------------ queries

    private function watchQueries(Recorder $r, Dispatcher $events, array $config): void
    {
        if (! ($config['capture']['queries'] ?? true)) {
            return;
        }
        $withLocation = $config['capture']['query_location'] ?? true;
        $withBindings = $config['query_bindings'] ?? false;

        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, self::safe(function ($e) use ($r, $withLocation, $withBindings) {
            if (! $r->isRecording()) {
                return;
            }
            $meta = ['connection' => $e->connectionName];
            if ($withLocation && ($loc = self::callerLocation())) {
                [$meta['file'], $meta['line']] = $loc;
            }
            $sql = $withBindings ? self::interpolate($e->sql, $e->bindings) : $e->sql;
            $r->span('query', $sql, (float) $e->time, $meta);
        }));
    }

    /**
     * First stack frame outside vendor/: the line in your code that ran it,
     * and the function that line is in, such as App\Services\Sync::syncMany.
     *
     * @return array{0: string, 1: int, 2: ?string}|null
     */
    private static function callerLocation(): ?array
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60);
        foreach ($frames as $i => $f) {
            $file = $f['file'] ?? null;
            if ($file && ! str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) && ! str_starts_with($file, __DIR__)) {
                // a frame names the function it calls; the one it is in is named by the next frame
                return [Recorder::relativePath($file), $f['line'] ?? 0, Recorder::frameFunction($frames[$i + 1] ?? [])];
            }
        }
        return null;
    }

    private static function interpolate(string $sql, array $bindings): string
    {
        $i = 0;
        return preg_replace_callback('/\?/', function () use (&$i, $bindings) {
            if (! array_key_exists($i, $bindings)) {
                return '?';
            }
            $v = $bindings[$i++];
            return match (true) {
                $v === null => 'null',
                is_bool($v) => $v ? '1' : '0',
                is_int($v), is_float($v) => (string) $v,
                $v instanceof \DateTimeInterface => "'" . $v->format('Y-m-d H:i:s') . "'",
                default => "'" . str_replace("'", "''", (string) $v) . "'",
            };
        }, $sql);
    }

    // ------------------------------------------------------------ events

    private function watchEvents(Recorder $r, Dispatcher $events, array $config): void
    {
        if (! ($config['capture']['events'] ?? true)) {
            return;
        }
        $prefixes = $config['ignore_event_prefixes'] ?? [];
        $events->listen('*', self::safe(function (string $name) use ($r, $prefixes, $events) {
            if (! $r->isRecording()) {
                return;
            }
            foreach ($prefixes as $p) {
                if (str_starts_with($name, $p)) {
                    return;
                }
            }
            // the '*' wildcard listener (this one) is not counted
            $listeners = max(0, count($events->getListeners($name)) - 1);
            $r->span('event', $name, 0, ['listeners' => $listeners]);
        }));
    }

    // ------------------------------------------------------------ cache

    private function watchCache(Recorder $r, Dispatcher $events, array $config): void
    {
        if (! ($config['capture']['cache'] ?? true)) {
            return;
        }
        $map = [
            \Illuminate\Cache\Events\CacheHit::class => ['hit' => true],
            \Illuminate\Cache\Events\CacheMissed::class => ['hit' => false],
            \Illuminate\Cache\Events\KeyWritten::class => ['op' => 'write'],
            \Illuminate\Cache\Events\KeyForgotten::class => ['op' => 'forget'],
        ];
        foreach ($map as $class => $meta) {
            if (class_exists($class)) {
                $events->listen($class, self::safe(fn ($e) => $r->span('cache', (string) $e->key, 0, $meta)));
            }
        }
    }

    // ------------------------------------------------------------ outgoing http

    private function watchHttpClient(Recorder $r, Dispatcher $events, array $config): void
    {
        if (! ($config['capture']['http'] ?? true) || ! class_exists(\Illuminate\Http\Client\Events\ResponseReceived::class)) {
            return;
        }
        // query strings often carry keys and tokens; keep scheme, host and path only
        $describe = function ($request) {
            $url = $request->url();
            $parts = parse_url($url);
            $clean = isset($parts['host'])
                ? ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '')
                : strtok($url, '?');
            return $request->method() . ' ' . $clean;
        };
        // Laravel does not time a request that never got an answer, so the
        // time it was sent is kept until it is answered or fails.
        $sent = [];
        $key = fn ($request) => $request->method() . ' ' . $request->url();
        $waited = function ($request) use (&$sent, $key): ?float {
            $start = isset($sent[$k = $key($request)]) ? array_shift($sent[$k]) : null;
            if (isset($sent[$k]) && ! $sent[$k]) {
                unset($sent[$k]);
            }
            return $start === null ? null : (microtime(true) - $start) * 1000;
        };
        if (class_exists(\Illuminate\Http\Client\Events\RequestSending::class)) {
            $events->listen(\Illuminate\Http\Client\Events\RequestSending::class, self::safe(function ($e) use (&$sent, $key, $r) {
                if ($r->isRecording() && count($sent) < 500) {
                    $sent[$key($e->request)][] = microtime(true);
                }
            }));
        }
        $events->listen(\Illuminate\Http\Client\Events\ResponseReceived::class, self::safe(function ($e) use ($r, $describe, $waited) {
            $waitedMs = $waited($e->request);
            $seconds = $e->response->transferStats?->getTransferTime();
            $r->span('http', $describe($e->request), $seconds !== null ? $seconds * 1000 : ($waitedMs ?? 0), ['status' => $e->response->status()]);
        }));
        $events->listen(\Illuminate\Http\Client\Events\ConnectionFailed::class, self::safe(function ($e) use ($r, $describe, $waited) {
            $meta = ['status' => 0, 'error' => 'connection failed'];
            $reason = ($e->exception ?? null) instanceof \Throwable ? $e->exception->getMessage() : null;
            if ($reason) {
                // "cURL error 28: Operation timed out after 15002 milliseconds", without the URL and its query string
                $meta['reason'] = mb_substr(trim((string) preg_replace('/\s*(\(see https?:\S+\))?\s*for\s+https?:\S+$/', '', $reason)), 0, 300);
            }
            $r->span('http', $describe($e->request), $waited($e->request) ?? 0, $meta);
        }));
    }

    // ------------------------------------------------------------ mail & notifications

    private function watchMail(Recorder $r, Dispatcher $events, array $config): void
    {
        if ($config['capture']['mail'] ?? true) {
            $events->listen(\Illuminate\Mail\Events\MessageSent::class, self::safe(function ($e) use ($r) {
                $name = $e->data['__laravel_mailable'] ?? null;
                $meta = [];
                try {
                    $message = $e->message;
                    $name ??= $message->getSubject() ?: 'mail';
                    $meta['to_count'] = count($message->getTo());
                } catch (\Throwable) {
                }
                $r->span('mail', (string) ($name ?? 'mail'), 0, $meta);
            }));
        }
        if ($config['capture']['notifications'] ?? true) {
            $events->listen(\Illuminate\Notifications\Events\NotificationSent::class, self::safe(function ($e) use ($r) {
                $r->span('notification', get_class($e->notification), 0, ['channel' => is_string($e->channel) ? $e->channel : get_debug_type($e->channel)]);
            }));
        }
    }

    // ------------------------------------------------------------ logs & exceptions

    private function watchLogs(Recorder $r, Dispatcher $events, array $config): void
    {
        $min = $config['capture']['logs'] ?? 'warning';
        if (! $min) {
            return;
        }
        $threshold = self::LOG_LEVELS[$min] ?? 3;
        $events->listen(\Illuminate\Log\Events\MessageLogged::class, self::safe(function ($e) use ($r, $threshold) {
            if ((self::LOG_LEVELS[strtolower((string) $e->level)] ?? 0) < $threshold) {
                return;
            }
            $level = strtolower((string) $e->level);
            $exception = $e->context['exception'] ?? null;
            // An exception logged as an error is recorded as the exception it
            // is, once: Laravel's own reporting logs it this way too.
            if ($exception instanceof \Throwable && self::LOG_LEVELS[$level] >= self::LOG_LEVELS['error']) {
                $r->exception($exception);
                return;
            }
            $meta = ['level' => $level];
            if ($loc = self::callerLocation()) {
                [$meta['file'], $meta['line']] = $loc;
                if ($loc[2] !== null) {
                    $meta['function'] = $loc[2];
                }
            }
            $r->span('log', mb_substr((string) $e->message, 0, 1000), 0, $meta);
        }));
    }

    private function watchExceptions(Recorder $r): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        if (method_exists($handler, 'reportable')) {
            // returning nothing lets Laravel's own reporting continue as normal
            $handler->reportable(function (\Throwable $e) use ($r) {
                try {
                    $r->exception($e);
                } catch (\Throwable) {
                }
            });
        }
    }
}
