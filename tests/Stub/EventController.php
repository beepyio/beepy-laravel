<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Beepy\WebhookEvent;
use Illuminate\Http\Request;

/** The controller behind the webhook route of the README. */
final class EventController
{
    public function __invoke(Request $request): string
    {
        $event = $request->attributes->get('beepy_event');

        return $event instanceof WebhookEvent ? "{$event->id} {$event->type}" : 'no event';
    }
}
