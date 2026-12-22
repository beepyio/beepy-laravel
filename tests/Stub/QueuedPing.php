<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Beepy\Laravel\BeepyMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class QueuedPing extends Notification implements ShouldQueue
{
    use Queueable;

    /** @return list<string> */
    public function via(): array
    {
        return ['beepy'];
    }

    public function toBeepy(): BeepyMessage
    {
        return BeepyMessage::create('Ping');
    }
}
