<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

return [

    // The API key from the web dashboard. Without one the app starts, and the first call to Beepy fails.
    'api_key' => env('BEEPY_API_KEY'),

    // The API address. Leave it empty; only change it for tests.
    'base_url' => env('BEEPY_API_URL'),

    // The time limit of one call, in seconds, and how often a call is tried in all.
    'timeout' => 15,
    'max_tries' => 3,

    // The ID of the channel for notifications that name none. Leave it empty to use the default channel of the key.
    'channel_id' => env('BEEPY_CHANNEL'),

    // The signing secret of your webhook endpoint, and how many seconds the time of an event may be off.
    'webhook_secret' => env('BEEPY_WEBHOOK_SECRET'),
    'webhook_tolerance' => 300,

];
