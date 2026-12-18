<?php

namespace EklundLabs\Monitoring;

/**
 * Delivers batches to the Eklund Labs Monitoring server. Never throws: monitoring must never be
 * the reason an app fails. When the server can't be reached, sending pauses
 * for a while (shared across PHP processes through a small marker file), so a
 * dead Eklund Labs Monitoring server doesn't hold every PHP worker for the connect timeout.
 */
class Transport
{
    public function __construct(
        private string $url,
        private ?string $token,
        private float $connectTimeout = 1.0,
        private float $timeout = 2.0,
        private int $backoffSeconds = 30,
        private ?string $backoffFile = null,
    ) {
        $this->url = rtrim($this->url, '/') . '/ingest';
        $this->backoffFile ??= sys_get_temp_dir() . '/eklundlabs-monitoring-backoff-' . substr(md5($this->url), 0, 8);
    }

    /** @param array<string, mixed> $batch */
    public function send(array $batch): bool
    {
        if (! $this->token || empty($batch['traces'])) {
            return false;
        }
        try {
            if ($this->inBackoff()) {
                return false;
            }
            $json = json_encode($batch, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($json === false) {
                return false;
            }
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->token,
                'User-Agent: eklundlabs-monitoring/0.4',
            ];
            if (function_exists('gzencode') && strlen($json) > 1024) {
                $gz = gzencode($json, 6);
                if ($gz !== false) {
                    $json = $gz;
                    $headers[] = 'Content-Encoding: gzip';
                }
            }

            $status = function_exists('curl_init')
                ? $this->viaCurl($json, $headers)
                : $this->viaStream($json, $headers);

            if ($status >= 200 && $status < 300) {
                return true;
            }
            // 4xx means our payload or token is wrong; backing off won't fix it,
            // but it stops us hammering the server with the same mistake.
            $this->startBackoff();
            return false;
        } catch (\Throwable) {
            $this->startBackoff();
            return false;
        }
    }

    /**
     * Ask the server whether this key works. Used by `php artisan eklundlabs-monitoring:test`,
     * so it waits longer than normal sends and reports what went wrong.
     *
     * @param  array<string, mixed>  $info
     * @return array{status: int, body: ?array, error: ?string}
     */
    public function ping(array $info): array
    {
        $url = $this->url . '/ping';
        $json = (string) json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
            'User-Agent: eklundlabs-monitoring/0.4',
        ];
        $status = 0;
        $error = null;
        $body = false;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
                CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
                CURLOPT_NOSIGNAL => true,
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($body === false) {
                $error = curl_error($ch);
            }
        } else {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $json,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ]]);
            $body = @file_get_contents($url, false, $ctx);
            if ($body === false || empty($http_response_header[0])) {
                $error = error_get_last()['message'] ?? 'connection failed';
            } elseif (preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
                $status = (int) $m[1];
            }
        }

        if ($status >= 200 && $status < 300) {
            // the server is reachable again: don't wait out an old pause
            @unlink($this->backoffFile);
        }

        $decoded = is_string($body) ? json_decode($body, true) : null;

        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null, 'error' => $error];
    }

    private function viaCurl(string $body, array $headers): int
    {
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            CURLOPT_NOSIGNAL => true,
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $status;
    }

    private function viaStream(string $body, array $headers): int
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
        ]]);
        $result = @file_get_contents($this->url, false, $ctx);
        if ($result === false || empty($http_response_header[0])) {
            return 0;
        }
        return preg_match('#\s(\d{3})\s#', $http_response_header[0], $m) ? (int) $m[1] : 0;
    }

    private function inBackoff(): bool
    {
        $mtime = @filemtime($this->backoffFile);
        return $mtime !== false && time() - $mtime < $this->backoffSeconds;
    }

    private function startBackoff(): void
    {
        @touch($this->backoffFile);
    }
}
