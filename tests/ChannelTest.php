<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Beepy;
use Beepy\Exception\ApiException;
use Beepy\Laravel\BeepyMessage;
use Beepy\Laravel\Tests\Stub\Mute;
use Beepy\Laravel\Tests\Stub\Person;
use Beepy\Laravel\Tests\Stub\PersonWithChannel;
use Beepy\Laravel\Tests\Stub\Ping;
use Beepy\Laravel\Tests\Stub\QueuedPing;
use Beepy\Model\PostWriteResult;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the notification channel sends, where it goes, and its idempotency key. */
final class ChannelTest extends TestCase
{
    private const string UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

    public function test_a_message_with_every_field(): void
    {
        $api = $this->api();
        $message = BeepyMessage::create('API error rate 7%')
            ->text('checkout, since 04:20')
            ->channel('channel-1')
            ->priority('urgent')
            ->url('https://example.com/graph')
            ->links([['url' => 'https://example.com/log', 'label' => 'Log']])
            ->event('errors.high')
            ->tags(['api', 'production'])
            ->tone('error')
            ->collapseKey('errors:api')
            ->expiresIn(3600)
            ->body(['rate' => 0.07])
            ->bodyType('json')
            ->language('php')
            ->idempotencyKey('errors-api-1');
        $post = [
            'title' => 'API error rate 7%',
            'text' => 'checkout, since 04:20',
            'channel_id' => 'channel-1',
            'priority' => 'urgent',
            'url' => 'https://example.com/graph',
            'links' => [['url' => 'https://example.com/log', 'label' => 'Log']],
            'event' => 'errors.high',
            'tags' => ['api', 'production'],
            'tone' => 'error',
            'collapse_key' => 'errors:api',
            'expires_in' => 3600,
            'body' => ['rate' => 0.07],
            'body_type' => 'json',
            'language' => 'php',
        ];
        self::assertSame($post, $message->toArray());

        (new Person())->notify(new Ping($message));
        self::assertSame('POST /v1/posts HTTP/1.1', $api->requests()[0]['line']);
        self::assertEquals([$post], $api->bodies());
        self::assertSame(['errors-api-1'], $api->keys());
    }

    public function test_tags_and_links_with_gaps_are_lists(): void
    {
        // array_filter() keeps the keys, and PHP writes an array with a missing key as an object, which is no list to the API.
        $post = BeepyMessage::create('Deployed')
            ->tags(array_filter(['', 'api', '', 'live']))
            ->links(array_filter([null, ['url' => 'https://example.com/a']]))
            ->toArray();

        self::assertSame(['title' => 'Deployed', 'tags' => ['api', 'live'], 'links' => [['url' => 'https://example.com/a']]], $post);
    }

    public function test_an_array_goes_out_as_it_is(): void
    {
        $api = $this->api();
        (new Person())->notify(new Ping(['title' => 'Ping', 'text' => null, 'new_field' => 1]));
        self::assertSame([['title' => 'Ping', 'text' => null, 'new_field' => 1]], $api->bodies());
        self::assertMatchesRegularExpression(self::UUID, $api->keys()[0]);
    }

    /** @return iterable<string, array{mixed, mixed, mixed, mixed}> The message, the notifiable, the config, and what is sent. */
    public static function places(): iterable
    {
        yield 'the message first' => ['message', 'notifiable', 'config', 'message'];
        yield 'then the notifiable' => [null, 'notifiable', 'config', 'notifiable'];
        yield 'then the config' => [null, null, 'config', 'config'];
        yield 'an empty text is none' => ['', '', 'config', 'config'];
        yield 'an empty line in .env is none' => [null, null, '', null];
        yield 'nothing: the default channel of the key' => [null, null, null, null];
        yield 'a wrong type is for the API to refuse' => [null, ['a', 'b'], 'config', ['a', 'b']];
    }

    #[DataProvider('places')]
    public function test_where_a_post_goes(mixed $message, mixed $notifiable, mixed $config, mixed $expected): void
    {
        $api = $this->api();
        $this->configure(['channel_id' => $config]);
        $sent = $expected === null ? ['title' => 'Ping'] : ['title' => 'Ping', 'channel_id' => $expected];

        (new PersonWithChannel($notifiable))->notify(new Ping(['title' => 'Ping', 'channel_id' => $message]));
        self::assertSame([$sent], $api->bodies());

        $built = BeepyMessage::create('Ping');
        (new PersonWithChannel($notifiable))->notify(new Ping(is_string($message) ? $built->channel($message) : $built));
        self::assertSame([$sent, $sent], $api->bodies());
    }

    public function test_a_route_without_a_model(): void
    {
        $api = $this->api();
        Notification::route('beepy', 'channel-1')->notify(new Ping());
        self::assertSame([['title' => 'Ping', 'channel_id' => 'channel-1']], $api->bodies());
    }

    public function test_every_notifiable_gets_a_post_with_a_key_of_its_own(): void
    {
        $api = $this->api();
        $ping = new Ping();
        Notification::send([new PersonWithChannel('a'), new PersonWithChannel('b')], $ping);
        (new PersonWithChannel('a'))->notify($ping); // the same notification once more is another post
        self::assertSame(['a', 'b', 'a'], array_column($api->bodies(), 'channel_id'));
        self::assertCount(3, array_unique($api->keys()));
        foreach ($api->keys() as $key) {
            self::assertMatchesRegularExpression(self::UUID, $key);
        }
    }

    public function test_a_queued_notification_keeps_its_key_on_every_try(): void
    {
        $api = $this->api([422, ['title' => 'No.', 'status' => 422, 'code' => 'validation_failed']], [201, Api::POST]);
        Queue::fake();
        Notification::send([new PersonWithChannel('a'), new PersonWithChannel('b')], new QueuedPing());
        self::assertSame([], $api->requests());
        $jobs = Queue::pushed(SendQueuedNotifications::class)->all();
        $jobs = array_map(serialize(...), array_values($jobs));
        self::assertCount(2, $jobs);

        $work = function (string $job): void {
            $job = unserialize($job);
            self::assertInstanceOf(SendQueuedNotifications::class, $job);
            $job->handle($this->application()->make(ChannelManager::class));
        };
        try {
            $work($jobs[0]);
            self::fail('no error, so the queue would not try again');
        } catch (ApiException $error) {
            self::assertSame('validation_failed', $error->errorCode);
        }
        $work($jobs[0]);
        $work($jobs[1]);
        [$first, $again, $other] = $api->keys();
        self::assertSame($first, $again);
        self::assertNotSame($first, $other);
        self::assertMatchesRegularExpression(self::UUID, $first);
    }

    public function test_the_client_is_asked_for_at_each_send(): void
    {
        $first = $this->api();
        (new Person())->notify(new Ping());
        $second = new Api();
        $this->application()->instance(Beepy::class, new Beepy(self::KEY, $second->url));
        (new Person())->notify(new Ping());
        self::assertCount(1, $first->requests());
        self::assertCount(1, $second->requests());
    }

    public function test_the_event_of_laravel_has_the_post(): void
    {
        $api = $this->api();
        Event::fake([NotificationSent::class]);
        (new Person())->notify(new Ping());
        Event::assertDispatched(static fn(NotificationSent $event): bool => $event->channel === 'beepy'
            && $event->response instanceof PostWriteResult
            && $event->response->id === Api::POST['id']);
        self::assertCount(1, $api->requests());
    }

    /** @return iterable<array{\Illuminate\Notifications\Notification}> */
    public static function empty(): iterable
    {
        yield from [[new Mute()], [new Ping(null)], [new Ping('Ping')]];
    }

    #[DataProvider('empty')]
    public function test_a_notification_without_a_post_is_an_error(\Illuminate\Notifications\Notification $notification): void
    {
        $api = $this->api();
        try {
            (new Person())->notify($notification);
            self::fail('no error');
        } catch (\RuntimeException $error) {
            self::assertSame($notification::class . '::toBeepy() must return a BeepyMessage or an array.', $error->getMessage());
        }
        self::assertSame([], $api->requests());
    }
}
