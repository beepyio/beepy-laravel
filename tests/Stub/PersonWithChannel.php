<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Illuminate\Notifications\Notifiable;

/** Somebody whose model names a channel. */
final class PersonWithChannel
{
    use Notifiable;

    public function __construct(private readonly mixed $channelId) {}

    public function routeNotificationForBeepy(): mixed
    {
        return $this->channelId;
    }
}
