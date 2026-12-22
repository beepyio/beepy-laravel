<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Illuminate\Notifications\Notification;

/** It names the channel and has nothing to say there. */
final class Mute extends Notification
{
    /** @return list<string> */
    public function via(): array
    {
        return ['beepy'];
    }
}
