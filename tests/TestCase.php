<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;

/** An app that knows this package only from its `composer.json`, as an app that installed it does. */
abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected const string KEY = 'bpy_test_example';

    protected const string SECRET_BYTES = 'example-key-not-a-real-one';

    protected $enablesPackageDiscoveries = true;

    protected function application(): Application
    {
        return $this->app ?? throw new \LogicException('there is no app yet');
    }

    /** @param  array<string, mixed>  $values */
    protected function configure(array $values): void
    {
        $config = $this->application()->make(Repository::class);
        foreach ($values as $name => $value) {
            $config->set("beepy.{$name}", $value);
        }
    }

    /** @param  array{int, mixed}  ...$answers */
    protected function api(array ...$answers): Api
    {
        $api = new Api(...$answers);
        $this->configure(['api_key' => self::KEY, 'base_url' => $api->url]);

        return $api;
    }

    protected static function kit(): string
    {
        $kit = (string) getenv('BEEPY_KIT_DIR');

        return $kit !== '' ? $kit : self::markTestSkipped('needs the kit');
    }

    protected static function kitFile(string $name): mixed
    {
        return json_decode((string) file_get_contents(self::kit() . "/{$name}"), true, 512, JSON_THROW_ON_ERROR);
    }
}
