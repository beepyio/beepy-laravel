<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel;

/** The post that a notification sends. `toBeepy` returns one. */
final class BeepyMessage
{
    private ?string $idempotencyKey = null;

    /** @param  array<string, mixed>  $post  As the API takes it. It holds only what was set. */
    private function __construct(private array $post) {}

    /** A post with this title. The title is all it needs. */
    public static function create(string $title): self
    {
        return new self(['title' => $title]);
    }

    /** The text under the title. */
    public function text(string $text): self
    {
        return $this->with('text', $text);
    }

    /** The ID of the channel it goes to. It wins over the notifiable's own and over `beepy.channel_id` in the config. */
    public function channel(string $channelId): self
    {
        return $this->with('channel_id', $channelId);
    }

    /** `low`, `normal` or `urgent`: how loud the post is. */
    public function priority(string $priority): self
    {
        return $this->with('priority', $priority);
    }

    /** The main link of the post. It starts with `https://`. */
    public function url(string $url): self
    {
        return $this->with('url', $url);
    }

    /**
     * More links, in this order.
     *
     * @param  array<int, array<string, string>>  $links  Arrays with `url` and, if you like, `label`.
     */
    public function links(array $links): self
    {
        return $this->with('links', array_values($links));
    }

    /** A free label for what happened, such as `deploy.finished`. */
    public function event(string $event): self
    {
        return $this->with('event', $event);
    }

    /** @param  array<int, string>  $tags  Words to find and filter posts by. */
    public function tags(array $tags): self
    {
        return $this->with('tags', array_values($tags));
    }

    /** What the post means, such as `success` or `error`. It never changes the delivery. */
    public function tone(string $tone): self
    {
        return $this->with('tone', $tone);
    }

    /** With the collapse key of an open post, this one updates that post instead of sending another. */
    public function collapseKey(string $collapseKey): self
    {
        return $this->with('collapse_key', $collapseKey);
    }

    /** For how many seconds the push may still be delivered. */
    public function expiresIn(int $seconds): self
    {
        return $this->with('expires_in', $seconds);
    }

    /** Data shown with the post: a text, or anything that can be written as JSON. */
    public function body(mixed $body): self
    {
        return $this->with('body', $body);
    }

    /** How the body is shown, such as `json`, `markdown` or `code`. Without it, Beepy looks at the body. */
    public function bodyType(string $bodyType): self
    {
        return $this->with('body_type', $bodyType);
    }

    /** The language of a body of the type `code`. */
    public function language(string $language): self
    {
        return $this->with('language', $language);
    }

    /**
     * The same key sends the same post only once. Without one, the ID of the notification is taken.
     *
     * A notification for several people calls `toBeepy` for each of them: give every one a key of their own.
     */
    public function idempotencyKey(string $idempotencyKey): self
    {
        $this->idempotencyKey = $idempotencyKey;

        return $this;
    }

    /**
     * The post as `Beepy::posts()->create()` takes it. The idempotency key is no part of a post, so it is not in it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->post;
    }

    /** @internal */
    public function ownIdempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    private function with(string $field, mixed $value): self
    {
        $this->post[$field] = $value;

        return $this;
    }
}
