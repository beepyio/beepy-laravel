<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel;

use Beepy\Beepy;
use Beepy\Exception\BeepyException;
use Beepy\Model\PostWriteResult;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Notifications\Notification;

/** The notification channel `beepy`: a notification that names it in `via()` is sent as a post. */
final class BeepyChannel
{
    /** @internal Laravel makes it, with the app that the notification is sent in. */
    public function __construct(private readonly Container $container) {}

    /**
     * Sends what the notification's `toBeepy($notifiable)` returns: a `BeepyMessage`, or an array as
     * `Beepy::posts()->create()` takes it.
     *
     * It goes to the channel the message names, else to the one of the notifiable (`routeNotificationForBeepy`), else to
     * `beepy.channel_id` in the config, else to the default channel of the key.
     *
     * @throws BeepyException
     */
    public function send(object $notifiable, Notification $notification): PostWriteResult
    {
        $message = method_exists($notification, 'toBeepy') ? $notification->toBeepy($notifiable) : null;
        $post = $message instanceof BeepyMessage ? $message->toArray() : $message;
        if (! is_array($post)) {
            throw new \RuntimeException($notification::class . '::toBeepy() must return a BeepyMessage or an array.');
        }
        /** @var array<string, mixed> $post */
        $post['channel_id'] = self::first(
            $post['channel_id'] ?? null,
            method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('beepy', $notification) : null,
            $this->container->make(Repository::class)->get('beepy.channel_id'),
        );
        if ($post['channel_id'] === null) {
            unset($post['channel_id']);
        }

        // Laravel gives a notification one ID for each notifiable, and a queued one keeps it on every try.
        $key = $message instanceof BeepyMessage ? $message->ownIdempotencyKey() : null;

        // Laravel keeps this object, so the client is asked for at each send: the key may be another now, or a fake in its place.
        return $this->container->make(Beepy::class)->posts()->create($post, $key ?? $notification->id);
    }

    /** The first one that is there. An empty text counts as none: it is what an empty line in `.env` gives. */
    private static function first(mixed ...$channels): mixed
    {
        foreach ($channels as $channel) {
            if ($channel !== null && $channel !== '') {
                return $channel;
            }
        }

        return null;
    }
}
