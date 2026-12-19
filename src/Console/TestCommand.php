<?php

namespace EklundLabs\Monitoring\Console;

use EklundLabs\Monitoring\MonitoringServiceProvider;
use EklundLabs\Monitoring\Transport;
use Illuminate\Console\Command;

class TestCommand extends Command
{
    protected $signature = 'eklundlabs-monitoring:test';

    protected $description = 'Check that this app can reach Eklund Labs Monitoring with its site key';

    public function handle(): int
    {
        $config = (array) config('eklundlabs-monitoring');
        $url = (string) ($config['url'] ?? '');
        $key = (string) ($config['token'] ?? '');

        if ($url === '') {
            return $this->failWith('EKLUNDLABS_MONITORING_URL is not set. Add the address of your Eklund Labs Monitoring server to .env.');
        }
        if ($key === '') {
            return $this->failWith('EKLUNDLABS_MONITORING_KEY is not set. Copy the key from the site\'s page in the dashboard into .env.');
        }
        if (! ($config['enabled'] ?? true)) {
            $this->components->warn('Monitoring is turned off (EKLUNDLABS_MONITORING_ENABLED=false). Testing the connection anyway.');
        }

        $this->components->info('Sending a test ping to ' . rtrim($url, '/'));

        $transport = new Transport($url, $key, 3.0, 6.0);
        $result = $transport->ping([
            'app' => (string) config('app.name'),
            'env' => (string) ($config['env'] ?? app()->environment()),
            'host' => gethostname() ?: null,
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'sdk' => MonitoringServiceProvider::sdk(),
        ]);

        $status = $result['status'];
        $message = $result['body']['error'] ?? null;

        if ($status >= 200 && $status < 300) {
            $site = $result['body']['site']['name'] ?? 'your site';
            $this->components->info("Connection established. This app reports to the site \"{$site}\".");

            return self::SUCCESS;
        }

        if ($status === 0) {
            return $this->failWith("Could not reach {$url}" . ($result['error'] ? ": {$result['error']}" : '') . '. Check EKLUNDLABS_MONITORING_URL and that it is running.');
        }
        if ($status === 401) {
            return $this->failWith('Eklund Labs Monitoring rejected the key. Copy it again from the site\'s page in the dashboard.');
        }

        return $this->failWith("Eklund Labs Monitoring answered {$status}" . ($message ? ": {$message}" : '') . '.');
    }

    private function failWith(string $message): int
    {
        $this->components->error($message);
        if (app()->configurationIsCached()) {
            $this->line('  Your config is cached. If you just changed .env, run <comment>php artisan config:clear</comment> first.');
        }

        return self::FAILURE;
    }
}
