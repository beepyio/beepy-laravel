<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Beepy;
use Beepy\Exception\ApiException;
use Beepy\Exception\ConfigException;
use Beepy\Laravel\BeepyChannel;
use Beepy\Laravel\BeepyMessage;
use Beepy\Laravel\BeepyServiceProvider;
use Beepy\Laravel\Facades;
use Beepy\Laravel\Http\Middleware\VerifyWebhook;
use Beepy\Webhook;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/** Discovery, the config, the client and the facade. */
final class PackageTest extends TestCase
{
    public function test_laravel_finds_the_package(): void
    {
        $app = $this->application();
        self::assertContains(BeepyServiceProvider::class, $app->make(PackageManifest::class)->providers());
        self::assertArrayHasKey(BeepyServiceProvider::class, $app->getLoadedProviders());
        self::assertSame(Facades\Beepy::class, $app->make(PackageManifest::class)->aliases()['Beepy'] ?? null);
        self::assertTrue(is_a('Beepy', Facades\Beepy::class, true));
        self::assertSame(VerifyWebhook::class, $app->make(Router::class)->getMiddleware()['beepy.webhook'] ?? null);
        self::assertInstanceOf(BeepyChannel::class, $app->make(ChannelManager::class)->driver('beepy'));
    }

    public function test_the_config_can_be_published(): void
    {
        $files = ServiceProvider::pathsToPublish(BeepyServiceProvider::class, 'beepy-config');
        self::assertSame([$this->application()->configPath('beepy.php')], array_values($files));
        self::assertFileEquals(__DIR__ . '/../config/beepy.php', (string) array_key_first($files));
    }

    public function test_the_config_has_the_names_every_sdk_agreed_on(): void
    {
        $interface = self::kitFile('interface/interface.json');
        self::assertIsArray($interface);
        /** @var array{config: array{keys: list<array{name: string, env?: string, default?: int}>}} $laravel */
        $laravel = $interface['laravel'];
        $config = $this->application()->make(Repository::class)->get('beepy');
        self::assertIsArray($config);
        self::assertSame(array_column($laravel['config']['keys'], 'name'), array_keys($config));
        $file = (string) file_get_contents(__DIR__ . '/../config/beepy.php');
        foreach ($laravel['config']['keys'] as $key) {
            if (isset($key['env'])) {
                self::assertStringContainsString("'{$key['name']}' => env('{$key['env']}'),", $file);
            }
            if (isset($key['default'])) {
                self::assertSame($key['default'], $config[$key['name']]);
            }
        }
    }

    /** @return iterable<array{mixed}> */
    public static function missing(): iterable
    {
        yield from [[null], [''], [' ']];
    }

    #[DataProvider('missing')]
    public function test_a_missing_key_fails_on_first_use(mixed $apiKey): void
    {
        $this->configure(['api_key' => $apiKey]); // the app has already started without one
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('BEEPY_API_KEY');
        Facades\Beepy::posts();
    }

    public function test_the_app_has_one_client_and_one_webhook(): void
    {
        $this->configure(['api_key' => self::KEY, 'webhook_secret' => base64_encode(self::SECRET_BYTES)]);
        $app = $this->application();
        self::assertSame($app->make(Beepy::class), $app->make(Beepy::class));
        self::assertSame($app->make(Beepy::class), Facades\Beepy::getFacadeRoot());
        self::assertSame($app->make(Webhook::class), $app->make(Webhook::class));
    }

    #[DataProvider('missing')]
    public function test_without_an_address_the_client_has_that_of_the_sdk(mixed $baseUrl): void
    {
        $this->configure(['api_key' => self::KEY, 'base_url' => $baseUrl]);
        self::assertSame((new Beepy(self::KEY))->__debugInfo(), $this->application()->make(Beepy::class)->__debugInfo());
    }

    public function test_the_client_has_the_options_of_the_config(): void
    {
        $api = $this->api([500, ['title' => 'No.', 'status' => 500, 'code' => 'internal_error']]);
        $this->configure(['max_tries' => '1', 'timeout' => '5']); // numbers written as text, as env() gives them
        try {
            Facades\Beepy::request('GET', '/v1/key');
            self::fail('no error');
        } catch (ApiException $error) {
            self::assertSame(500, $error->status);
        }
        [$request] = $api->requests();
        self::assertSame('GET /v1/key HTTP/1.1', $request['line']);
        self::assertSame('Bearer ' . self::KEY, $request['headers']['authorization']);
        self::assertMatchesRegularExpression(
            '~^beepy-laravel/\d+\.\d+\.\d+ beepy-sdk-php/\d+\.\d+\.\d+ php/' . PHP_MAJOR_VERSION . '\.' . PHP_MINOR_VERSION . '$~',
            $request['headers']['user-agent'],
        );
        self::assertCount(1, $api->requests());
    }

    /** @return iterable<array{string, mixed}> */
    public static function badNumbers(): iterable
    {
        yield from [['timeout', 'soon'], ['timeout', 0], ['max_tries', 'often'], ['webhook_tolerance', 0], ['webhook_tolerance', []]];
    }

    #[DataProvider('badNumbers')]
    public function test_a_bad_number_in_the_config_is_an_error(string $name, mixed $value): void
    {
        $this->configure(['api_key' => self::KEY, 'webhook_secret' => base64_encode(self::SECRET_BYTES), $name => $value]);
        try {
            $this->application()->make($name === 'webhook_tolerance' ? Webhook::class : Beepy::class);
            self::fail('no error');
        } catch (ConfigException $error) {
            self::assertStringNotContainsString(self::KEY, (string) $error);
            self::assertStringNotContainsString(base64_encode(self::SECRET_BYTES), (string) $error);
        }
    }

    public function test_the_facade_names_every_method_of_the_client(): void
    {
        preg_match_all('/^ \* @method static \S+ (\w+)\((.*)\) /m', (string) (new \ReflectionClass(Facades\Beepy::class))->getDocComment(), $found);
        $methods = array_values(array_filter(
            (new \ReflectionClass(Beepy::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn(\ReflectionMethod $method): bool => ! $method->isStatic() && ! str_starts_with($method->getName(), '__'),
        ));
        self::assertEqualsCanonicalizing(array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $methods), $found[1]);
        foreach ($methods as $method) {
            $at = (int) array_search($method->getName(), $found[1], true);
            preg_match_all('/\$\w+/', $found[2][$at], $names);
            self::assertSame(array_map(static fn(\ReflectionParameter $parameter): string => "\${$parameter->getName()}", $method->getParameters()), $names[0]);
        }
    }

    public function test_the_message_has_the_names_every_sdk_agreed_on(): void
    {
        $interface = self::kitFile('interface/interface.json');
        self::assertIsArray($interface);
        /** @var array{classes: list<array{name: string, methods?: list<string>}>} $laravel */
        $laravel = $interface['laravel'];
        foreach ($laravel['classes'] as $class) {
            self::assertTrue(class_exists($class['name']), $class['name']);
        }
        $methods = array_column($laravel['classes'], 'methods', 'name')[BeepyMessage::class] ?? [];
        $ours = [];
        foreach ((new \ReflectionClass(BeepyMessage::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (! str_contains((string) $method->getDocComment(), '@internal')) {
                $ours[] = $method->getName();
            }
        }
        self::assertSame(['create', ...$methods], $ours);
    }
}
