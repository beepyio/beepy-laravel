<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel;

use Beepy\Beepy;
use Beepy\Exception\ConfigException;
use Beepy\Laravel\Http\Middleware\VerifyWebhook;
use Beepy\Webhook;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Laravel finds it by itself. It gives the app one `Beepy\Beepy` and one `Beepy\Webhook` with the values of
 * `config/beepy.php`, the notification channel `beepy` and the middleware `beepy.webhook`.
 *
 * A value set later, as `config(['beepy.api_key' => $key])` for each tenant, counts from the next call of the facade, the next
 * notification and the next webhook event on. In a queue worker the value stays for the jobs after it, so set it in every job.
 * Set the key first, then take the client with the facade or `app(Beepy::class)`: a client that Laravel passed to `handle()` or
 * to a constructor before keeps its key.
 */
final class BeepyServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__ . '/../config/beepy.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'beepy');

        // Both are made on first use: an app without a key still starts.
        $this->app->bind(Beepy::class, self::sameWhile(['api_key', 'base_url', 'timeout', 'max_tries'], self::client(...)));
        $this->app->bind(Webhook::class, self::sameWhile(['webhook_secret', 'webhook_tolerance'], self::webhook(...)));
        $this->callAfterResolving(ChannelManager::class, function (ChannelManager $channels): void {
            $channels->extend('beepy', fn(Container $app): BeepyChannel => new BeepyChannel($app));
        });
    }

    public function boot(): void
    {
        $this->publishes([self::CONFIG => $this->app->configPath('beepy.php')], 'beepy-config');
        $this->callAfterResolving('router', function (Router $router): void {
            $router->aliasMiddleware('beepy.webhook', VerifyWebhook::class);
        });
    }

    /**
     * Gives the same object again as long as these values of the config are the same, and never one made from other values: with
     * it, a post would go out with the key of another tenant.
     *
     * @template T of object
     *
     * @param  list<string>  $names
     * @param  \Closure(Application): T  $make
     * @return \Closure(Application): T
     */
    private static function sameWhile(array $names, \Closure $make): \Closure
    {
        $last = null;

        return static function (Application $app) use ($names, $make, &$last): object {
            $config = $app->make(Repository::class);
            $values = array_map(static fn(string $name): mixed => $config->get("beepy.{$name}"), $names);
            if ($last === null || $last[0] !== $values) {
                $last = [$values, $make($app)];
            }

            return $last[1];
        };
    }

    private static function client(Application $app): Beepy
    {
        $config = $app->make(Repository::class);
        $apiKey = self::text($config, 'api_key') ?? throw new ConfigException('no API key: set BEEPY_API_KEY in .env');
        $options = ['userAgent' => 'beepy-laravel/' . Version::VERSION];
        $baseUrl = self::text($config, 'base_url');
        if ($baseUrl !== null) {
            $options['baseUrl'] = $baseUrl;
        }

        return new Beepy(
            $apiKey,
            ...$options,
            timeout: self::number($config, 'timeout', 15),
            maxTries: (int) self::number($config, 'max_tries', 3),
        );
    }

    private static function webhook(Application $app): Webhook
    {
        $config = $app->make(Repository::class);

        return new Webhook(self::text($config, 'webhook_secret') ?? false, self::number($config, 'webhook_tolerance', 300));
    }

    /** The text without white space around it. Null when there is none. */
    private static function text(Repository $config, string $name): ?string
    {
        $value = $config->get("beepy.{$name}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** A number, also one written as text, as `env()` gives it. */
    private static function number(Repository $config, string $name, float $default): float
    {
        $value = $config->get("beepy.{$name}") ?? $default;

        return is_numeric($value) ? (float) $value : throw new ConfigException("beepy.{$name} must be a number");
    }
}
