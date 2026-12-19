<?php

namespace EklundLabs\Monitoring;

/**
 * Collects traces and the spans inside them. Framework-agnostic: the service
 * provider feeds it from Laravel events. Traces nest on a stack, so a sync
 * job or a scheduled closure running inside a command gets its own trace.
 */
class Recorder
{
    /** @var array<int, array<string, mixed>> */
    private array $stack = [];

    /** @var array<int, array<string, mixed>> finished traces waiting to be sent */
    private array $buffer = [];

    private float $lastFlush;

    /** Log levels that are kept like exceptions: past the span limit and when sampling. */
    private const ERROR_LEVELS = ['error', 'critical', 'alert', 'emergency'];

    /** How many exceptions and error logs a trace may hold past the span limit. */
    private const ERRORS_PAST_LIMIT = 500;

    /** @var array<int, true> exceptions already recorded in the current trace */
    private array $seenExceptions = [];

    public function __construct(
        private Transport $transport,
        private string $app,
        private string $env,
        private float $sampleRate = 1.0,
        private float $alwaysKeepSlowerThanMs = 1000,
        private int $maxSpans = 2000,
        private int $batchSize = 50,
        private float $flushInterval = 2.0,
        private ?string $release = null,
        private ?string $sdk = null,
    ) {
        $this->lastFlush = microtime(true);
    }

    public static function newId(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public function current(): ?array
    {
        return $this->stack ? $this->stack[array_key_last($this->stack)] : null;
    }

    public function currentId(): ?string
    {
        return $this->current()['id'] ?? null;
    }

    public function isRecording(): bool
    {
        return (bool) $this->stack;
    }

    /** @param array<string, mixed> $meta */
    public function start(string $kind, string $name, ?float $startedAt = null, ?string $id = null, ?string $parentId = null, array $meta = []): string
    {
        $id ??= self::newId();
        $this->stack[] = [
            'id' => $id,
            'kind' => $kind,
            'name' => $name,
            'status' => null,
            'ts' => $startedAt ?? microtime(true),
            'duration_ms' => 0.0,
            'parent_id' => $parentId,
            'user' => null,
            'memory_mb' => null,
            'meta' => $meta,
            'spans' => [],
            'dropped_spans' => 0,
        ];
        return $id;
    }

    /** Update fields on the innermost trace (name, status, user, meta). */
    public function update(array $fields): void
    {
        if (! $this->stack) {
            return;
        }
        $i = array_key_last($this->stack);
        foreach ($fields as $k => $v) {
            if ($k === 'meta') {
                $this->stack[$i]['meta'] = array_merge($this->stack[$i]['meta'], $v);
            } else {
                $this->stack[$i][$k] = $v;
            }
        }
    }

    /**
     * Record something that happened inside the current trace. $endedAt
     * defaults to now; the span's start is derived from its duration because
     * Laravel reports most things after they have finished.
     *
     * @param array<string, mixed> $meta
     */
    public function span(string $type, string $name, float $durationMs = 0.0, array $meta = [], ?float $endedAt = null): void
    {
        if (! $this->stack) {
            return;
        }
        $i = array_key_last($this->stack);
        $count = count($this->stack[$i]['spans']);
        // a request that logs thousands of warnings must not hide its errors
        $limit = self::isError($type, $meta) ? $this->maxSpans + self::ERRORS_PAST_LIMIT : $this->maxSpans;
        if ($count >= $limit) {
            $this->stack[$i]['dropped_spans']++;
            return;
        }
        $end = $endedAt ?? microtime(true);
        $span = ['type' => $type, 'ts' => $end - $durationMs / 1000, 'duration_ms' => round($durationMs, 3), 'name' => $name];
        if ($meta) {
            $span['meta'] = $meta;
        }
        $this->stack[$i]['spans'][] = $span;
    }

    public function exception(\Throwable $e): void
    {
        if (! $this->stack) {
            return;
        }
        $key = spl_object_id($e);
        if (isset($this->seenExceptions[$key])) {
            return;
        }
        $this->seenExceptions[$key] = true;
        $this->span('exception', get_class($e), 0, [
            'message' => mb_substr($e->getMessage(), 0, 2000),
            'file' => self::relativePath($e->getFile()),
            'line' => $e->getLine(),
            'trace' => mb_substr(self::compactTrace($e), 0, 8000),
        ]);
    }

    /** Close the innermost trace and queue it for sending. */
    public function finish(?string $status = null): void
    {
        if (! $this->stack) {
            return;
        }
        $t = array_pop($this->stack);
        if ($status !== null) {
            $t['status'] = $status;
        }
        $t['duration_ms'] = round((microtime(true) - $t['ts']) * 1000, 3);
        $t['memory_mb'] ??= round(memory_get_peak_usage(true) / 1048576, 1);
        if ($t['dropped_spans']) {
            $t['meta']['dropped_spans'] = $t['dropped_spans'];
        }
        unset($t['dropped_spans']);
        if (! $t['meta']) {
            unset($t['meta']);
        }
        if (! $this->stack) {
            $this->seenExceptions = [];
        }

        if ($this->keep($t)) {
            $this->buffer[] = $t;
        }
    }

    /** Sample successful, fast requests; always keep failures and slow ones. */
    private function keep(array $t): bool
    {
        if ($this->sampleRate >= 1.0 || $t['kind'] !== 'request') {
            return true;
        }
        if ((int) $t['status'] >= 500 || $t['duration_ms'] >= $this->alwaysKeepSlowerThanMs) {
            return true;
        }
        foreach ($t['spans'] as $s) {
            if (self::isError($s['type'], $s['meta'] ?? [])) {
                return true;
            }
        }
        return mt_rand() / mt_getrandmax() < $this->sampleRate;
    }

    /** Send if the buffer is big or old enough (workers), or always ($force). */
    public function flush(bool $force = false): void
    {
        if (! $this->buffer) {
            return;
        }
        if (! $force && count($this->buffer) < $this->batchSize && microtime(true) - $this->lastFlush < $this->flushInterval) {
            return;
        }
        $traces = $this->buffer;
        $this->buffer = [];
        $this->lastFlush = microtime(true);
        $this->transport->send([
            'app' => $this->app,
            'env' => $this->env,
            'host' => gethostname() ?: null,
            'release' => $this->release,
            'sdk' => $this->sdk,
            'traces' => $traces,
        ]);
    }

    /** Drop the innermost trace without sending it (ignored paths). */
    public function discard(): void
    {
        array_pop($this->stack);
        if (! $this->stack) {
            $this->seenExceptions = [];
        }
    }

    /** Abandon everything in progress (e.g. Octane between requests). */
    public function reset(): void
    {
        $this->stack = [];
        $this->seenExceptions = [];
    }

    public function pending(): int
    {
        return count($this->buffer);
    }

    public static function relativePath(string $path): string
    {
        $base = function_exists('base_path') ? base_path() . DIRECTORY_SEPARATOR : '';
        return $base && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /** @param array<string, mixed> $meta */
    private static function isError(string $type, array $meta): bool
    {
        return $type === 'exception'
            || ($type === 'log' && in_array(strtolower((string) ($meta['level'] ?? '')), self::ERROR_LEVELS, true));
    }

    private static function compactTrace(\Throwable $e): string
    {
        $lines = [];
        foreach (array_slice($e->getTrace(), 0, 40) as $i => $f) {
            $where = isset($f['file']) ? self::relativePath($f['file']) . '(' . ($f['line'] ?? '?') . ')' : '[internal]';
            $call = ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '');
            $lines[] = "#$i $where: $call()";
        }
        return implode("\n", $lines);
    }
}
