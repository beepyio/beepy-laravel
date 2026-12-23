<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Facades;

use Beepy\Testing\FakeBeepy;
use Beepy\Testing\SentRequest;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Assert;

/**
 * The Beepy API with the key that `beepy.api_key` has in the config at each call. Every method is one of the PHP SDK.
 *
 * @method static \Beepy\Resource\Key key() The key itself: what it may do, and how to revoke it.
 * @method static \Beepy\Resource\Posts posts() Send, read, resolve and retract posts.
 * @method static \Beepy\Resource\Asks asks() Send asks and wait for their answers.
 * @method static \Beepy\Resource\Runs runs() Report the progress of a job.
 * @method static \Beepy\Resource\Channels channels() The channels this key reaches.
 * @method static \Beepy\RawResponse request(string $method, string $path, array<string, mixed> $query = [], mixed $json = null, ?string $idempotencyKey = null) Calls any operation of the API, also one this release has no method for.
 *
 * @see \Beepy\Beepy
 */
final class Beepy extends Facade
{
    /** The app keeps the client, and makes another one when the config has another key. */
    protected static $cached = false;

    /**
     * Beepy for your own tests: no network, no API key and no real wait. Call it before your code runs, and say on what it
     * returns what the person answers.
     *
     * This facade, every `Beepy\Beepy` that Laravel hands out from now on, and the notification channel `beepy` send to the
     * fake until the test ends. A second call starts with an empty one.
     */
    public static function fake(): FakeBeepy
    {
        $fake = new FakeBeepy();
        self::swap($fake->client);
        self::$app?->instance(FakeBeepy::class, $fake);

        return $fake;
    }

    /**
     * Fails the test unless a post was sent to the fake, also by a notification. A post that the API refused counts too.
     *
     * @param  (callable(array<string, mixed>): mixed)|int|null  $expected  A callback that gets the fields of a post as they were
     *                                                                      sent and returns true for the one you look for, or how
     *                                                                      many posts there must be: `0` for none.
     */
    public static function assertPostSent(callable|int|null $expected = null): void
    {
        self::assertSent('post', self::fakeInPlace()->sentPosts(), $expected);
    }

    /**
     * Fails the test unless an ask was sent to the fake. An ask that the API refused counts too.
     *
     * @param  (callable(array<string, mixed>): mixed)|int|null  $expected  A callback that gets the fields of an ask as they were
     *                                                                      sent and returns true for the one you look for, or how
     *                                                                      many asks there must be: `0` for none.
     */
    public static function assertAskSent(callable|int|null $expected = null): void
    {
        self::assertSent('ask', self::fakeInPlace()->sentAsks(), $expected);
    }

    /** Fails the test when anything was sent to the fake: a post, an ask, a run or a change of one. */
    public static function assertNothingSent(): void
    {
        $sent = array_map(static fn(SentRequest $request): string => "{$request->method} {$request->path}", self::fakeInPlace()->sent());
        Assert::assertSame([], $sent, 'Something was sent: ' . implode(', ', $sent) . '.');
    }

    protected static function getFacadeAccessor(): string
    {
        return \Beepy\Beepy::class;
    }

    /** The fake, when the client of the app is still the one of the fake. */
    private static function fakeInPlace(): FakeBeepy
    {
        if (self::$app?->bound(FakeBeepy::class) === true) {
            $fake = self::$app->make(FakeBeepy::class);
            if (self::$app->make(self::getFacadeAccessor()) === $fake->client) {
                return $fake;
            }
        }
        Assert::fail('Beepy is not faked in this test. Call Beepy::fake() before your code runs.');
    }

    /** @param  list<array<string, mixed>>  $sent */
    private static function assertSent(string $kind, array $sent, callable|int|null $expected): void
    {
        $titles = array_map(static fn(array $fields): string => is_string($fields['title'] ?? null) ? "\"{$fields['title']}\"" : 'one without a title', $sent);
        $all = 'Sent: ' . ($titles === [] ? 'nothing' : implode(', ', $titles)) . '.';
        if ($expected === null) {
            Assert::assertNotSame([], $sent, "No {$kind} was sent.");
        } elseif (is_int($expected)) {
            Assert::assertCount($expected, $sent, ucfirst("{$kind}s sent: ") . count($sent) . ", expected: {$expected}. {$all}");
        } else {
            $found = array_filter($sent, static fn(array $fields): bool => (bool) $expected($fields));
            Assert::assertNotSame([], $found, "The callback returned true for no {$kind}. {$all}");
        }
    }
}
