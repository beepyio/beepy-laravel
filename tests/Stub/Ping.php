<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Illuminate\Notifications\Notification;

final class Ping extends Notification
{
    public function __construct(private readonly mixed $message = ['title' => 'Ping']) {}

    /** @return list<string> */
    public function via(): array
    {
        return ['beepy'];
    }

    public function toBeepy(): mixed
    {
        return $this->message;
    }
}
