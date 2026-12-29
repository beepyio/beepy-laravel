<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Beepy as Client;
use Beepy\Laravel\Facades\Beepy;
use Beepy\Laravel\Tests\Stub\Deploy;
use Beepy\Laravel\Tests\Stub\EventController;
use Beepy\Laravel\Tests\Stub\Person;
use Beepy\Laravel\Tests\Stub\PersonWithChannel;
use Beepy\Laravel\Tests\Stub\Ping;
use Beepy\Laravel\Tests\Stub\QueuedPing;
use Beepy\Testing\SignedEvent;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

/** `Beepy::fake()`: everything in the app that sends with Beepy sends to the fake. */
final class FakeTest extends TestCase
{
    public function test_the_facade_sends_to_the_fake(): void
    {
        $fake = Beepy::fake();
        $fake->approve();
        self::assertTrue(Beepy::asks()->createAndWait(Deploy::ASK)->approved());
        self::assertSame([Deploy::ASK], $fake->sentAsks());
        self::assertSame($fake->client, Beepy::getFacadeRoot());
    }

    public function test_a_yes_counts_for_what_the_ask_showed(): void
    {
        $fake = Beepy::fake();
        $fake->approve();
        $details = ['runs' => './deploy.sh --env production', 'where' => 'api-prod'];
        $result = Beepy::asks()->createAndWait([...Deploy::ASK, 'details' => $details]);
        self::assertTrue($result->approvedFor('./deploy.sh --env production', 'api-prod'));
        self::assertFalse($result->approvedFor('./deploy.sh --env production'));
        self::assertFalse($result->approvedFor('./deploy.sh --env staging', 'api-prod'));
        Beepy::assertAskSent(static fn(array $ask): bool => $ask['details'] === $details);
    }

    public function test_an_injected_client_is_that_of_the_fake(): void
    {
        $fake = Beepy::fake();
        $fake->approve();
        $fake->deny();
        $deploy = $this->application()->make(Deploy::class);
        self::assertSame($fake->client, $deploy->beepy);
        self::assertTrue($deploy->isApproved());

        Route::get('/deploy', static fn(Client $beepy): string => (new Deploy($beepy))->isApproved() ? 'yes' : 'no');
        $this->get('/deploy')->assertOk()->assertSee('no');
        self::assertCount(2, $fake->sentAsks());
    }

    public function test_after_real_posts_the_notifications_and_the_facade_go_to_the_fake(): void
    {
        $api = $this->api();
        $person = new PersonWithChannel('channel-1');
        $person->notify(new Ping());
        Beepy::posts()->create(['title' => 'Before']);
        self::assertCount(2, $api->requests());

        $fake = Beepy::fake();
        $this->configure(['channel_id' => 'channel-3']);
        $person->notify(new Ping());
        Notification::route('beepy', 'channel-2')->notify(new Ping());
        (new Person())->notify(new QueuedPing()); // the queue of a test works at once
        Beepy::posts()->create(['title' => 'After']);
        self::assertSame([
            ['title' => 'Ping', 'channel_id' => 'channel-1'],
            ['title' => 'Ping', 'channel_id' => 'channel-2'],
            ['title' => 'Ping', 'channel_id' => 'channel-3'],
            ['title' => 'After'],
        ], $fake->sentPosts());
        self::assertCount(4, array_unique(array_column($fake->sent(), 'idempotency_key')));
        self::assertCount(2, $api->requests());
    }

    public function test_it_needs_no_key_and_leaves_the_config_alone(): void
    {
        $api = new Api();
        $this->configure(['api_key' => null, 'base_url' => $api->url]);
        $fake = Beepy::fake();
        Beepy::posts()->create(['title' => 'Ping']);
        self::assertCount(1, $fake->sentPosts());
        self::assertSame([], $api->requests());
    }

    public function test_a_signed_event_passes_the_middleware(): void
    {
        $secret = 'whsec_' . base64_encode(self::SECRET_BYTES);
        $this->configure(['webhook_secret' => $secret]);
        Beepy::fake();
        Route::post('/webhooks/beepy', EventController::class)->middleware('beepy.webhook');
        $event = new SignedEvent($secret, 'ask.answered', ['ask' => ['id' => 'ask-1']]);
        $headers = $this->transformHeadersToServerVars($event->headers);
        $this->call('POST', '/webhooks/beepy', server: $headers, content: $event->payload)->assertOk()->assertSee('ask.answered');
        $this->call('POST', '/webhooks/beepy', server: $headers, content: "{$event->payload} ")->assertStatus(400);
    }

    public function test_a_second_fake_starts_empty(): void
    {
        $first = Beepy::fake();
        $first->approve();
        Beepy::posts()->create(['title' => 'Ping']);

        $second = Beepy::fake();
        self::assertSame([], $second->sent());
        $second->deny();
        self::assertFalse($this->application()->make(Deploy::class)->isApproved());
        self::assertCount(1, $first->sent());
    }

    public function test_the_fake_ends_with_the_app_of_the_test(): void
    {
        $fake = Beepy::fake();
        $this->refreshApplication();
        $api = $this->api();
        Beepy::posts()->create(['title' => 'Ping']);
        (new Person())->notify(new Ping());
        self::assertCount(2, $api->requests());
        self::assertSame([], $fake->sent());
    }

    /** An app in production has no PHPUnit, and the helper stays out of its way. */
    public function test_normal_use_loads_no_part_for_tests(): void
    {
        // A dot in the patterns stands for the slash, which is a backslash on Windows.
        $program = 'require $argv[1]; $app = new Illuminate\Container\Container();'
            . '$app->instance(Beepy\Beepy::class, new Beepy\Beepy("bpy_test_example"));'
            . 'Illuminate\Support\Facades\Facade::setFacadeApplication($app);'
            . 'Beepy\Laravel\Facades\Beepy::posts();'
            . 'echo count(preg_grep("~src.Testing.|Framework.Assert\.php~", get_included_files())), " ",'
            . 'count(preg_grep("~src.Facades.Beepy\.php~", get_included_files()));';
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, __DIR__ . '/../vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $printed = stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        self::assertSame('0 1', $printed);
    }
}
