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
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Laravel finds it by itself. It gives the app one `Beepy\Beepy` and one `Beepy\Webhook` with the values of
 * `config/beepy.php`, the notification channel `beepy` and the middleware `beepy.webhook`.
 */
final class BeepyServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__ . '/../config/beepy.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'beepy');

        // Both are made on first use: an app without a key still starts.
        $this->app->singleton(Beepy::class, self::client(...));
        $this->app->singleton(Webhook::class, self::webhook(...));
        $this->callAfterResolving(ChannelManager::class, function (ChannelManager $channels): void {
            $channels->extend('beepy', fn(): BeepyChannel => new BeepyChannel());
        });
    }

    public function boot(): void
    {
        $this->publishes([self::CONFIG => $this->app->configPath('beepy.php')], 'beepy-config');
        $this->callAfterResolving('router', function (Router $router): void {
            $router->aliasMiddleware('beepy.webhook', VerifyWebhook::class);
        });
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
