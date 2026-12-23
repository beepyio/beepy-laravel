<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Beepy as Client;
use Beepy\Exception\ApiException;
use Beepy\Laravel\Facades\Beepy;
use Beepy\Laravel\Tests\Stub\Deploy;
use Beepy\Laravel\Tests\Stub\Person;
use Beepy\Laravel\Tests\Stub\Ping;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;

/** `Beepy::assertPostSent()`, `assertAskSent()` and `assertNothingSent()`: when they pass, and what they say when they do not. */
final class AssertionsTest extends TestCase
{
    private const string NOT_FAKED = 'Beepy is not faked in this test. Call Beepy::fake() before your code runs.';

    /** @param  \Closure(): mixed  $check */
    private static function assertFails(string $message, \Closure $check): void
    {
        try {
            $check();
        } catch (AssertionFailedError $failure) {
            self::assertSame($message, explode("\n", $failure->getMessage())[0]);

            return;
        }
        self::fail("It passed, and should have said: {$message}");
    }

    /** @return iterable<string, array{string, \Closure(callable|int|null=): void, \Closure(string): mixed}> */
    public static function kinds(): iterable
    {
        yield 'posts' => ['post', Beepy::assertPostSent(...), static fn(string $title): mixed => Beepy::posts()->create(['title' => $title])];
        yield 'asks' => ['ask', Beepy::assertAskSent(...), static fn(string $title): mixed => Beepy::asks()->create([...Deploy::ASK, 'title' => $title])];
    }

    /**
     * @param  \Closure(callable|int|null=): void  $check
     * @param  \Closure(string): mixed  $send
     */
    #[DataProvider('kinds')]
    public function test_one_was_sent(string $kind, \Closure $check, \Closure $send): void
    {
        Beepy::fake();
        self::assertFails("No {$kind} was sent.", static fn() => $check());
        $send('One');
        $check();
        $send('Two');
        $check();
    }

    /**
     * @param  \Closure(callable|int|null=): void  $check
     * @param  \Closure(string): mixed  $send
     */
    #[DataProvider('kinds')]
    public function test_a_number_were_sent(string $kind, \Closure $check, \Closure $send): void
    {
        Beepy::fake();
        $check(0);
        self::assertFails(ucfirst("{$kind}s sent: 0, expected: 1. Sent: nothing."), static fn() => $check(1));
        $send('One');
        $check(1);
        self::assertFails(ucfirst("{$kind}s sent: 1, expected: 0. Sent: \"One\"."), static fn() => $check(0));
        $send('Two');
        $check(2);
        self::assertFails(ucfirst("{$kind}s sent: 2, expected: 1. Sent: \"One\", \"Two\"."), static fn() => $check(1));
        self::assertFails(ucfirst("{$kind}s sent: 2, expected: 3. Sent: \"One\", \"Two\"."), static fn() => $check(3));
    }

    /**
     * @param  \Closure(callable|int|null=): void  $check
     * @param  \Closure(string): mixed  $send
     */
    #[DataProvider('kinds')]
    public function test_the_callback_finds_one(string $kind, \Closure $check, \Closure $send): void
    {
        Beepy::fake();
        self::assertFails("The callback returned true for no {$kind}. Sent: nothing.", static fn() => $check(static fn(): bool => true));
        $send('One');
        $send('Two');
        $check(static fn(array $sent): bool => $sent['title'] === 'One');
        $check(static fn(array $sent): bool => $sent['title'] === 'Two');
        $check(static fn(array $sent): string => 'any true value');
        $none = "The callback returned true for no {$kind}. Sent: \"One\", \"Two\".";
        self::assertFails($none, static fn() => $check(static fn(array $sent): bool => $sent['title'] === 'Three'));
        self::assertFails($none, static fn() => $check(static function (array $sent): void {
            $isIt = $sent['title'] === 'One'; // and no `return`
        }));
    }

    public function test_the_callback_gets_the_fields_as_they_were_sent(): void
    {
        $fake = Beepy::fake();
        $seen = [];
        $see = static function (array $fields) use (&$seen): bool {
            $seen[] = $fields;

            return true;
        };
        Beepy::posts()->create(['title' => 'Ping', 'text' => null, 'new_field' => ['a' => 1]]);
        Beepy::asks()->create(Deploy::ASK);
        Beepy::assertPostSent($see);
        Beepy::assertAskSent($see);
        self::assertSame([['title' => 'Ping', 'text' => null, 'new_field' => ['a' => 1]], Deploy::ASK], $seen);
        self::assertSame([...$fake->sentPosts(), ...$fake->sentAsks()], $seen);
    }

    public function test_a_post_and_an_ask_are_not_mixed_up(): void
    {
        Beepy::fake();
        Beepy::posts()->create(['title' => 'Ping']);
        Beepy::assertAskSent(0);
        Beepy::asks()->create(Deploy::ASK);
        Beepy::assertPostSent(1);
        Beepy::assertAskSent(1);
    }

    public function test_a_post_counts_once_also_when_it_was_refused(): void
    {
        Beepy::fake()->fail(503, 'unavailable');
        try {
            Beepy::posts()->create(['title' => 'Ping']);
            self::fail('no error');
        } catch (ApiException $error) {
            self::assertSame(503, $error->status);
        }
        Beepy::assertPostSent(1);
    }

    public function test_a_post_without_a_title_has_a_name_too(): void
    {
        Beepy::fake();
        Beepy::posts()->create(['text' => 'only this']);
        self::assertFails('Posts sent: 1, expected: 0. Sent: one without a title.', static fn() => Beepy::assertPostSent(0));
    }

    public function test_nothing_was_sent(): void
    {
        Beepy::fake();
        Beepy::assertNothingSent();
        $run = Beepy::runs()->start(['title' => 'Import', 'run_key' => 'import:1']);
        Beepy::assertPostSent(0);
        Beepy::assertAskSent(0);
        self::assertFails('Something was sent: POST /v1/runs.', static fn() => Beepy::assertNothingSent());
        Beepy::posts()->resolve('post-1');
        self::assertFails('Something was sent: POST /v1/runs, POST /v1/posts/post-1/resolve.', static fn() => Beepy::assertNothingSent());
        self::assertNotSame('', $run->id);
    }

    public function test_a_notification_counts_when_it_goes_through_the_channel(): void
    {
        Beepy::fake();
        (new Person())->notify(new Ping());
        Beepy::assertPostSent(static fn(array $post): bool => $post['title'] === 'Ping');

        Notification::fake();
        Notification::route('beepy', 'channel-1')->notify(new Ping());
        Beepy::assertPostSent(1);
    }

    /** @return iterable<string, array{\Closure(): void}> */
    public static function checks(): iterable
    {
        yield 'a post' => [static fn() => Beepy::assertPostSent()];
        yield 'no post' => [static fn() => Beepy::assertPostSent(0)];
        yield 'a post like this' => [static fn() => Beepy::assertPostSent(static fn(): bool => true)];
        yield 'an ask' => [static fn() => Beepy::assertAskSent()];
        yield 'no ask' => [static fn() => Beepy::assertAskSent(0)];
        yield 'an ask like this' => [static fn() => Beepy::assertAskSent(static fn(): bool => true)];
        yield 'nothing' => [static fn() => Beepy::assertNothingSent()];
    }

    /** @param  \Closure(): void  $check */
    #[DataProvider('checks')]
    public function test_without_a_fake_every_check_fails(\Closure $check): void
    {
        self::assertFails(self::NOT_FAKED, $check);
        $this->configure(['api_key' => self::KEY]);
        self::assertFails(self::NOT_FAKED, $check);
    }

    /** @param  \Closure(): void  $check */
    #[DataProvider('checks')]
    public function test_a_fake_that_was_replaced_is_none(\Closure $check): void
    {
        Beepy::fake();
        $this->application()->instance(Client::class, new Client(self::KEY));
        self::assertFails(self::NOT_FAKED, $check);
    }

    /** @param  \Closure(): void  $check */
    #[DataProvider('checks')]
    public function test_the_fake_of_an_earlier_app_is_none(\Closure $check): void
    {
        Beepy::fake();
        $this->refreshApplication();
        self::assertFails(self::NOT_FAKED, $check);
    }

    /** @param  \Closure(): void  $check */
    #[DataProvider('checks')]
    public function test_no_check_passes_over_a_mistake_in_the_script(\Closure $check): void
    {
        Beepy::fake();
        try {
            Beepy::asks()->createAndWait(Deploy::ASK);
        } catch (\Throwable) {
            // code of the app that catches everything
        }
        $this->expectException(\AssertionError::class);
        $this->expectExceptionMessage('Nobody was told how to answer the ask "Ship v2.4.1?".');
        $check();
    }

    public function test_after_a_second_fake_the_checks_start_again(): void
    {
        Beepy::fake();
        Beepy::posts()->create(['title' => 'Ping']);
        Beepy::fake();
        Beepy::assertNothingSent();
        Beepy::assertPostSent(0);
    }

    public function test_the_facade_has_the_names_every_sdk_agreed_on(): void
    {
        $interface = self::kitFile('interface/interface.json');
        self::assertIsArray($interface);
        /** @var array{testing: array{methods: list<array{name: string}>}} $laravel */
        $laravel = $interface['laravel'];
        $ours = [];
        foreach ((new \ReflectionClass(Beepy::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === Beepy::class) {
                $ours[] = $method->getName();
            }
        }
        self::assertSame(array_column($laravel['testing']['methods'], 'name'), $ours);
    }
}
