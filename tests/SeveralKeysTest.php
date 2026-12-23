<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Beepy as Client;
use Beepy\Exception\ConfigException;
use Beepy\Laravel\BeepyChannel;
use Beepy\Laravel\Facades\Beepy;
use Beepy\Laravel\Tests\Stub\Deploy;
use Beepy\Laravel\Tests\Stub\EventController;
use Beepy\Laravel\Tests\Stub\Ping;
use Beepy\Testing\SignedEvent;
use Beepy\Webhook;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;

/** One process with several keys: one for each tenant, or several apps. A post never goes out with the key of another. */
final class SeveralKeysTest extends TestCase
{
    /** Sends in each way there is: with the facade, with the client of the app and as a notification. */
    private static function send(Application $app, string $title): void
    {
        Beepy::posts()->create(['title' => $title]);
        self::sendWithoutFacade($app, $title);
    }

    private static function sendWithoutFacade(Application $app, string $title): void
    {
        $app->make(Deploy::class)->beepy->posts()->create(['title' => $title]);
        $app->make(ChannelManager::class)->sendNow((new AnonymousNotifiable())->route('beepy', null), new Ping(['title' => $title]));
    }

    /** @return list<string> The key and the title of each post that came. */
    private static function posts(Api $api): array
    {
        return array_map(static function (array $request): string {
            $title = is_array($request['json']) ? $request['json']['title'] : null;

            return substr($request['headers']['authorization'], strlen('Bearer ')) . ': ' . (is_string($title) ? $title : '');
        }, $api->requests());
    }

    /** @param  array<string, mixed>  $values */
    private static function set(Application $app, array $values): void
    {
        foreach ($values as $name => $value) {
            $app->make(Repository::class)->set("beepy.{$name}", $value);
        }
    }

    /** What the app answers to an event that is signed with this secret. */
    private static function deliver(Application $app, string $secret): int
    {
        $event = new SignedEvent($secret, 'ask.answered', []);
        $request = Request::create('/webhooks/beepy', 'POST', content: $event->payload);
        $request->headers->add($event->headers);

        return $app->make(Kernel::class)->handle($request)->getStatusCode();
    }

    private static function secret(string $letter): string
    {
        return 'whsec_' . base64_encode(str_repeat($letter, 32));
    }

    public function test_a_key_set_later_counts_from_the_next_call_on(): void
    {
        $api = $this->api();
        $app = $this->application();
        foreach (['bpy_test_one', 'bpy_test_two', 'bpy_test_one'] as $key) {
            self::set($app, ['api_key' => $key]);
            self::send($app, "for {$key}");
        }
        self::assertSame([
            ...array_fill(0, 3, 'bpy_test_one: for bpy_test_one'),
            ...array_fill(0, 3, 'bpy_test_two: for bpy_test_two'),
            ...array_fill(0, 3, 'bpy_test_one: for bpy_test_one'),
        ], self::posts($api));
    }

    public function test_without_a_key_nothing_goes_out_with_the_one_before(): void
    {
        $api = $this->api();
        self::send($this->application(), 'before');
        $this->configure(['api_key' => null]);
        foreach ([Beepy::posts(...), fn() => $this->application()->make(Client::class)] as $use) {
            try {
                $use();
                self::fail('no error');
            } catch (ConfigException) {
                self::assertCount(3, $api->requests());
            }
        }
    }

    /** @return iterable<array{class-string, string, mixed}> */
    public static function values(): iterable
    {
        yield from [[Client::class, 'api_key', 'bpy_test_other'], [Client::class, 'base_url', 'http://127.0.0.1:1'], [Client::class, 'timeout', 20], [Client::class, 'max_tries', 1]];
        yield from [[Webhook::class, 'webhook_secret', self::secret('b')], [Webhook::class, 'webhook_tolerance', 60]];
    }

    /** @param  class-string  $class */
    #[DataProvider('values')]
    public function test_a_new_object_is_made_only_for_a_new_value(string $class, string $name, mixed $value): void
    {
        $this->configure(['api_key' => self::KEY, 'webhook_secret' => self::secret('a')]);
        $app = $this->application();
        $first = $app->make($class);
        $this->configure(['channel_id' => 'channel-2']);
        self::assertSame($first, $app->make($class));
        $this->configure([$name => $value]);
        $second = $app->make($class);
        self::assertNotSame($first, $second);
        self::assertSame($second, $app->make($class));
    }

    public function test_a_webhook_secret_set_later_counts_from_the_next_event_on(): void
    {
        $app = $this->application();
        $app->make(Router::class)->post('/webhooks/beepy', EventController::class)->middleware('beepy.webhook');
        foreach (['a', 'b', 'a'] as $tenant) {
            self::set($app, ['webhook_secret' => self::secret($tenant)]);
            self::assertSame(200, self::deliver($app, self::secret($tenant)));
            self::assertSame(400, self::deliver($app, self::secret($tenant === 'a' ? 'b' : 'a')));
        }
    }

    public function test_two_apps_keep_their_own_key_and_secret(): void
    {
        $api = $this->api();
        $apps = ['a' => $this->application(), 'b' => $this->createApplication()];
        foreach ($apps as $name => $app) {
            self::set($app, ['api_key' => "bpy_test_{$name}", 'base_url' => $api->url, 'webhook_secret' => self::secret($name)]);
            $app->make(Router::class)->post('/webhooks/beepy', EventController::class)->middleware('beepy.webhook');
        }
        foreach (['a', 'b', 'a'] as $name) {
            self::sendWithoutFacade($apps[$name], "of {$name}");
            // So does Laravel when a notification names the class of the channel.
            $apps[$name]->make(BeepyChannel::class)->send(new AnonymousNotifiable(), new Ping(['title' => "of {$name}"]));
        }
        self::assertSame([
            ...array_fill(0, 3, 'bpy_test_a: of a'),
            ...array_fill(0, 3, 'bpy_test_b: of b'),
            ...array_fill(0, 3, 'bpy_test_a: of a'),
        ], self::posts($api));
        self::assertSame([200, 400], [self::deliver($apps['a'], self::secret('a')), self::deliver($apps['a'], self::secret('b'))]);
        self::assertSame([400, 200], [self::deliver($apps['b'], self::secret('a')), self::deliver($apps['b'], self::secret('b'))]);
    }

    /** Octane answers each request with a copy of the app that has a copy of the config. */
    public function test_a_request_of_octane_has_the_key_of_its_own_copy_of_the_app(): void
    {
        $api = $this->api();
        $app = $this->application();
        self::send($app, 'at the start');
        foreach (['bpy_test_one', null, 'bpy_test_two', null] as $key) {
            $copy = clone $app;
            $copy->instance('app', $copy);
            $copy->instance(\Illuminate\Container\Container::class, $copy);
            $copy->instance('config', clone $app->make(Repository::class));
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($copy);
            $copy->make(ChannelManager::class)->setContainer($copy)->forgetDrivers();
            if ($key !== null) {
                self::set($copy, ['api_key' => $key]);
            }
            self::send($copy, 'in a request');
        }
        self::assertSame([
            ...array_fill(0, 3, self::KEY . ': at the start'),
            ...array_fill(0, 3, 'bpy_test_one: in a request'),
            ...array_fill(0, 3, self::KEY . ': in a request'),
            ...array_fill(0, 3, 'bpy_test_two: in a request'),
            ...array_fill(0, 3, self::KEY . ': in a request'),
        ], self::posts($api));
    }

    public function test_the_fake_stays_through_another_key_and_from_job_to_job(): void
    {
        $api = $this->api();
        $app = $this->application();
        self::send($app, 'before');
        $fake = Beepy::fake();
        foreach (['bpy_test_one', 'bpy_test_two'] as $key) {
            // What a queue worker does before each job.
            $app->forgetScopedInstances();
            Facade::clearResolvedInstances();
            self::set($app, ['api_key' => $key]);
            self::send($app, $key);
        }
        self::assertCount(3, $api->requests());
        self::assertCount(6, $fake->sentPosts());
        Beepy::assertPostSent(6);
    }
}
