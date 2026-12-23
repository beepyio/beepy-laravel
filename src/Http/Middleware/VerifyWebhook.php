<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Http\Middleware;

use Beepy\Exception\BeepyException;
use Beepy\Exception\WebhookException;
use Beepy\Webhook;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The middleware `beepy.webhook`: only a request that Beepy signed gets to the route.
 *
 * The route finds the event, a `Beepy\WebhookEvent`, in `$request->attributes->get('beepy_event')`. Any other request is
 * answered with an empty `400`. Beepy may send an event more than once: skip one whose `$id` you have already handled.
 */
final class VerifyWebhook
{
    /** @internal Laravel makes it, with the app that the request came to. */
    public function __construct(private readonly Container $container) {}

    /**
     * Without a usable `beepy.webhook_secret` in the config every request fails with that error, and none gets to the route.
     *
     * @param  \Closure(Request): mixed  $next
     *
     * @throws BeepyException
     */
    public function handle(Request $request, \Closure $next): mixed
    {
        // Not in the constructor: Laravel makes this object once more after the answer, and would fail there again.
        $webhook = $this->container->make(Webhook::class);
        try {
            $event = $webhook->verify($request->getContent(), $request->headers->all());
        } catch (WebhookException) {
            return new Response(status: 400);
        }
        $request->attributes->set('beepy_event', $event);

        return $next($request);
    }
}
