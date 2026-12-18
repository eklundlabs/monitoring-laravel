<?php

namespace EklundLabs\Monitoring\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class InstallCommand extends Command
{
    protected $signature = 'eklundlabs-monitoring:install
        {code : The setup code from the site\'s page in Eklund Labs Monitoring}
        {--url= : Where Monitoring runs, if not at the default address}';

    protected $description = 'Connect this app to a site in Eklund Labs Monitoring with a one-time setup code';

    public function handle(): int
    {
        $default = 'https://monitoring.eklundlabs.dev';
        $url = rtrim((string) ($this->option('url') ?: config('eklundlabs-monitoring.url', $default)), '/');

        try {
            $response = Http::acceptJson()->timeout(10)->post($url . '/ingest/setup', [
                'code' => (string) $this->argument('code'),
            ]);
        } catch (ConnectionException $e) {
            $this->components->error("Could not reach {$url}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $key = $response->json('key');

        if (! $response->successful() || ! is_string($key) || $key === '') {
            $this->components->error($response->status() === 404
                ? 'The setup code is unknown, used or expired. Copy a new prompt from the site\'s page in Monitoring.'
                : "Monitoring answered {$response->status()}. Try again in a moment.");

            return self::FAILURE;
        }

        $variables = ['EKLUNDLABS_MONITORING_KEY' => $key];
        if ($url !== $default) {
            $variables['EKLUNDLABS_MONITORING_URL'] = $url;
        }

        $this->writeEnv(base_path('.env'), $variables, create: true);
        $this->writeEnv(base_path('.env.example'), array_map(fn () => '', $variables), create: false, keepValues: true);

        $site = (string) $response->json('site.name', 'the site');
        $this->components->info("Connected to \"{$site}\". The key is in .env.");

        if (app()->configurationIsCached()) {
            $this->components->warn('Your config is cached. Run php artisan config:clear, then php artisan eklundlabs-monitoring:test.');

            return self::SUCCESS;
        }

        config([
            'eklundlabs-monitoring.token' => $key,
            'eklundlabs-monitoring.url' => $url,
        ]);

        return $this->call('eklundlabs-monitoring:test');
    }

    /**
     * Set each variable in an env file, replacing a line that already sets it.
     *
     * @param  array<string, string>  $variables
     */
    private function writeEnv(string $path, array $variables, bool $create, bool $keepValues = false): void
    {
        if (! is_file($path) && ! $create) {
            return;
        }

        $contents = is_file($path) ? (string) file_get_contents($path) : '';
        $missing = [];

        foreach ($variables as $name => $value) {
            $line = "{$name}={$value}";
            $pattern = '/^' . preg_quote($name, '/') . '=.*$/m';

            if (! preg_match($pattern, $contents)) {
                $missing[] = $line;
            } elseif (! $keepValues) {
                $contents = (string) preg_replace_callback($pattern, fn () => $line, $contents);
            }
        }

        if ($missing !== []) {
            $contents = rtrim($contents, "\n") . ($contents === '' ? '' : "\n\n") . implode("\n", $missing) . "\n";
        }

        file_put_contents($path, $contents);
    }
}
