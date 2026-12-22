<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Illuminate\Notifications\Notifiable;

/** Somebody without a channel of their own. */
final class Person
{
    use Notifiable;
}
