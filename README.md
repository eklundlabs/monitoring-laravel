# Eklund Labs Monitoring for Laravel

Sends requests, jobs, commands, scheduled tasks, queries, cache calls, outgoing
HTTP, mail, notifications, events, logs and exceptions from a Laravel app to
[Eklund Labs Monitoring](https://monitoring.eklundlabs.dev).

Works with Laravel 10 to 13 on PHP 8.1 or newer.

## Install

```sh
composer require eklundlabs/monitoring-laravel
```

Add a site in Eklund Labs Monitoring. Its setup page has a prompt to paste
into a coding agent, which installs the package and connects it with a
one-time setup code:

```sh
php artisan eklundlabs-monitoring:install elms_…
```

The command trades the code for the site's key, writes the key to `.env`, adds
the variable to `.env.example` and sends a test ping.

To set it up by hand instead, copy the site's key into `.env`:

```env
EKLUNDLABS_MONITORING_KEY=elm_…
```

Then check the connection:

```sh
php artisan eklundlabs-monitoring:test
```

`eklundlabs-monitoring:test` sends a ping with the key and tells you what's wrong if it
fails: wrong key, unreachable server, or a cached config that still has old
values. The site's page in the dashboard switches to "Connection established"
as soon as the ping or the first data arrives.

## Settings

| Variable | Default | What it does |
| --- | --- | --- |
| `EKLUNDLABS_MONITORING_URL` | `https://monitoring.eklundlabs.dev` | Where to report. Only needed for a local copy of Monitoring |
| `EKLUNDLABS_MONITORING_KEY` | none | The site's key. It decides which site the data belongs to |
| `EKLUNDLABS_MONITORING_ENV` | `APP_ENV` | Tells production, staging and local apart within one site |
| `EKLUNDLABS_MONITORING_RELEASE` | none | The version of your code, such as a git sha. Monitoring creates the release the first time it sees it |
| `EKLUNDLABS_MONITORING_SAMPLE_RATE` | `1.0` | Share of successful requests to keep. Failed, slow and exception-throwing requests are always kept |
| `EKLUNDLABS_MONITORING_ENABLED` | `true` | Turns the package off without uninstalling it |

For everything else (what is captured, ignored paths and commands, timeouts),
publish the config file:

```sh
php artisan vendor:publish --tag=eklundlabs-monitoring-config
```

## What the package does to your app

- Hooks into Laravel's own events. No middleware, no code changes.
- Sends after the response has gone to the user, gzip-compressed, with a
  1 s connect and 2 s total timeout. Queue workers send in batches.
- If the server is unreachable, sending pauses for 30 s across all PHP
  processes, so an unreachable Monitoring costs your app nothing.
- Never throws: every listener is wrapped.
- Query bindings are not sent by default, because they can hold personal data.
  Only the SQL with `?` placeholders leaves your app.
- Outgoing HTTP URLs are sent without their query string.
- An exception is sent with the lines of your code it passed: for up to eight
  places in its stack trace, the line and the five on each side, so the issue
  shows what failed. Code in `vendor/` is not sent.

## Working on the package

To try changes against a local app, point that app at your checkout with a
path repository instead:

```json
{ "type": "path", "url": "../eklundlabs-monitoring" }
```
