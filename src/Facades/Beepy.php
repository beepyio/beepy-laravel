<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Facades;

use Beepy\Testing\FakeBeepy;
use Illuminate\Support\Facades\Facade;

/**
 * The Beepy API with the key of `config/beepy.php`. Every method is one of the PHP SDK.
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

    protected static function getFacadeAccessor(): string
    {
        return \Beepy\Beepy::class;
    }
}
