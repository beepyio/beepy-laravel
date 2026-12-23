<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests\Stub;

use Beepy\Beepy;

/** A class of the app that Laravel gives the client to. */
final readonly class Deploy
{
    public const array ASK = [
        'title' => 'Ship v2.4.1?',
        'questions' => [['key' => 'confirm', 'options' => [['key' => 'approve', 'label' => 'Approve'], ['key' => 'deny', 'label' => 'Deny']]]],
    ];

    public function __construct(public Beepy $beepy) {}

    public function isApproved(): bool
    {
        return $this->beepy->asks()->createAndWait(self::ASK)->approved();
    }
}
