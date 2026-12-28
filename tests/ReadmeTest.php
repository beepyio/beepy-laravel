<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Laravel\Tests\Stub\EventController;
use Beepy\WaitResult;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The code blocks of the README, word for word, in the files an app would have them in. They run in an app against a
 * stand-in for the API, and PHPStan accepts them.
 */
final class ReadmeTest extends TestCase
{
    private static string $folder;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$folder = sys_get_temp_dir() . '/beepy-readme-' . bin2hex(random_bytes(6));
        mkdir(self::$folder);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (new \FilesystemIterator(self::$folder) as $file) {
            unlink((string) $file);
        }
        rmdir(self::$folder);
        parent::tearDownAfterClass();
    }

    /** @return array<string, string> The PHP blocks by the heading above them. */
    private static function blocks(string $readme = __DIR__ . '/../README.md'): array
    {
        $readme = (string) file_get_contents($readme);
        preg_match_all('/^##+ ([^\n]+)\n(?:(?!^##+ ).)*?^```php\n(.*?)^```$/ms', $readme, $found);
        self::assertSame(substr_count($readme, '```php'), count($found[0]), 'a part with two blocks, or a block without a heading');

        return array_combine($found[1], $found[2]);
    }

    /** @return array{string, string} The notification, and the line that sends it. An app has them in two files. */
    private static function firstPost(): array
    {
        $parts = explode("\n}\n\n", self::blocks()['First post']);
        self::assertCount(2, $parts);

        return ["{$parts[0]}\n}\n", $parts[1]];
    }

    /** The block, with the ask of the PHP SDK's README in the place of its `[...]`, as the README says. */
    private static function ask(): string
    {
        $php = self::blocks(__DIR__ . '/../vendor/beepyio/beepy/README.md')['Ask and wait for the answer'];
        $ask = preg_match('/createAndWait\((\[.*\]), timeout: /s', $php, $found) === 1 ? $found[1] : self::fail('no ask in the README of the PHP SDK');
        $block = self::blocks()['Ask and wait for the answer'];
        self::assertSame(1, substr_count($block, '[...]'));

        return str_replace('[...]', $ask, $block);
    }

    /** A file of the app. */
    private static function file(string $code, string $before): string
    {
        $file = self::$folder . '/' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n{$before}\n\n{$code}");

        return $file;
    }

    /** The method of the block in a test class of the app, and the command that it calls. */
    private static function readersTest(): string
    {
        $file = self::file(
            "final class DeployTest extends TestCase\n{\n" . self::blocks()['Test your code'] . <<<'PHP'

                protected function setUp(): void
                {
                    parent::setUp();
                    Artisan::command('deploy {tag}', function (string $tag): void {
                        if (Beepy::asks()->createAndWait([...Deploy::ASK, 'title' => "Ship {$tag}?"])->approved()) {
                            Beepy::posts()->create(['title' => "{$tag} is live"]);
                        }
                    });
                }
            }

            PHP,
            "use Beepy\\Laravel\\Facades\\Beepy;\nuse Beepy\\Laravel\\Tests\\Stub\\Deploy;\nuse Beepy\\Laravel\\Tests\\TestCase;\nuse Illuminate\\Support\\Facades\\Artisan;",
        );
        rename($file, self::$folder . '/DeployTest.php');

        return self::$folder . '/DeployTest.php';
    }

    /** @return array<string, string> The files that the blocks make. */
    private static function files(): array
    {
        [$notification, $send] = self::firstPost();

        return [
            'notification' => self::file($notification, "use Beepy\\Laravel\\BeepyMessage;\nuse Illuminate\\Notifications\\Notification;"),
            'send' => self::file($send, "use Illuminate\\Support\\Facades\\Notification;\n\n\$channelId = 'channel-1';"),
            'ask' => self::file(self::ask() . "\nreturn \$result;\n", 'use Beepy\Laravel\Facades\Beepy;'),
            'details' => self::file(self::blocks()['Show exactly what a yes starts'] . "\nreturn [\$result, \$command, \$where];\n", 'use Beepy\Laravel\Facades\Beepy;'),
            'test' => self::readersTest(),
            'route' => self::file(self::blocks()['Check a webhook signature'], 'use ' . EventController::class . " as BeepyWebhookController;\nuse Illuminate\\Support\\Facades\\Route;"),
        ];
    }

    public function test_every_block_is_tested(): void
    {
        self::assertSame(['First post', 'Ask and wait for the answer', 'Show exactly what a yes starts', 'Check a webhook signature', 'Test your code'], array_keys(self::blocks()));
    }

    public function test_first_post(): void
    {
        $api = $this->api();
        $files = self::files();
        require $files['notification'];
        require $files['send'];
        self::assertSame([['title' => 'Deploy finished', 'text' => 'api v2.4.1 is live', 'channel_id' => 'channel-1']], $api->bodies());
    }

    /** @return iterable<array{string, bool}> */
    public static function answers(): iterable
    {
        yield from [['approve', true], ['deny', false]];
    }

    #[DataProvider('answers')]
    public function test_ask_and_wait_for_the_answer(string $option, bool $approved): void
    {
        $questions = [['key' => 'confirm', 'options' => [['key' => 'approve', 'label' => 'Approve'], ['key' => 'deny', 'label' => 'Deny']]]];
        $ask = ['id' => '0193f0a9-1111-7aaa-8bbb-000000000001', 'title' => 'Ship v2.4.1 to production?', 'questions' => $questions, 'status' => 'pending'];
        $answered = [...$ask, 'status' => 'answered', 'answer' => ['answers' => ['confirm' => ['options' => [$option]]]]];
        $api = $this->api([201, $ask], [200, $answered]);
        $result = require self::files()['ask'];
        self::assertInstanceOf(WaitResult::class, $result);
        self::assertSame($approved, $result->approved());
        self::assertCount(2, $api->requests());
        self::assertStringStartsWith('POST /v1/asks ', $api->requests()[0]['line']);
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function shown(): iterable
    {
        yield 'a yes' => ['approve', [], true];
        yield 'a no' => ['deny', [], false];
        yield 'a yes to another command' => ['approve', ['runs' => './deploy.sh --env staging'], false];
    }

    /** @param  array<string, string>  $other */
    #[DataProvider('shown')]
    public function test_show_exactly_what_a_yes_starts(string $option, array $other, bool $approved): void
    {
        $questions = [['key' => 'confirm', 'options' => [['key' => 'approve', 'label' => 'Approve'], ['key' => 'deny', 'label' => 'Deny']]]];
        $details = ['runs' => './deploy.sh --env production', 'runs_kind' => 'command', 'where' => 'api-prod · /srv/api', 'tied' => true];
        $ask = ['id' => '0193f0a9-1111-7aaa-8bbb-000000000001', 'title' => 'Deploy to production?', 'questions' => $questions, 'status' => 'pending', 'details' => $details];
        $answered = [...$ask, 'status' => 'answered', 'answer' => ['answers' => ['confirm' => ['options' => [$option]]]], 'details' => [...$details, ...$other]];
        $api = $this->api([201, $ask], [200, $answered]);
        $returned = require self::files()['details'];
        self::assertIsArray($returned);
        [$result, $command, $where] = $returned;
        self::assertInstanceOf(WaitResult::class, $result);
        self::assertIsString($command);
        self::assertIsString($where);
        self::assertSame($approved, $result->approvedFor($command, $where));
        $sent = $api->bodies()[0];
        self::assertIsArray($sent);
        self::assertSame($details, $sent['details']);
    }

    public function test_check_a_webhook_signature(): void
    {
        $this->configure(['webhook_secret' => 'whsec_' . base64_encode(self::SECRET_BYTES)]);
        require self::files()['route'];
        $body = '{"type":"ask.answered","timestamp":"2026-12-03T04:22:40Z","data":{}}';
        $time = time();
        $signature = base64_encode(hash_hmac('sha256', "msg_example.{$time}.{$body}", self::SECRET_BYTES, true));
        $headers = ['HTTP_WEBHOOK_ID' => 'msg_example', 'HTTP_WEBHOOK_TIMESTAMP' => (string) $time, 'HTTP_WEBHOOK_SIGNATURE' => "v1,{$signature}"];
        $this->call('POST', '/webhooks/beepy', server: $headers, content: $body)->assertOk()->assertSee('msg_example ask.answered');
        $this->call('POST', '/webhooks/beepy', server: $headers, content: "{$body} ")->assertStatus(400);
    }

    /** @return iterable<string, array{string, string}> What stands in the place of `deny()`, and what PHPUnit prints. */
    public static function scripts(): iterable
    {
        yield 'as it is' => ['deny()', 'OK (1 test, 2 assertions)'];
        yield 'somebody approves' => ['approve()', 'Posts sent: 1, expected: 0. Sent: "v2.4.1 is live".'];
        yield 'nobody was told how to answer' => ['sent()', 'Nobody was told how to answer the ask "Ship v2.4.1?".'];
    }

    public function test_a_forgotten_answer_shows_although_the_code_catches_everything(): void
    {
        $file = self::readersTest();
        $code = (string) file_get_contents($file);
        $ask = "Beepy::asks()->createAndWait([...Deploy::ASK, 'title' => \"Ship {\$tag}?\"])->approved()";
        self::assertSame([1, 1], [substr_count($code, $ask), substr_count($code, '->deny()')]);
        file_put_contents($file, str_replace([$ask, '->deny()'], ["rescue(fn() => {$ask}, false)", ''], $code));
        [$exit, $printed] = self::runReadersTest($file);
        self::assertNotSame(0, $exit, $printed);
        self::assertStringContainsString('Nobody was told how to answer the ask "Ship v2.4.1?".', $printed);
    }

    #[DataProvider('scripts')]
    public function test_test_your_code(string $line, string $expected): void
    {
        $file = self::readersTest();
        $code = (string) file_get_contents($file);
        self::assertSame(1, substr_count($code, '->deny()'));
        file_put_contents($file, str_replace('->deny()', "->{$line}", $code));
        [$exit, $printed] = self::runReadersTest($file);
        self::assertSame($line === 'deny()', $exit === 0, $printed);
        self::assertStringContainsString($expected, $printed);
    }

    /** @return array{int, string} The exit code of PHPUnit and what it prints. */
    private static function runReadersTest(string $file): array
    {
        $command = [PHP_BINARY, __DIR__ . '/../vendor/bin/phpunit', '--no-configuration', '--bootstrap', __DIR__ . '/../vendor/autoload.php', $file];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::$folder);
        self::assertIsResource($process);
        $printed = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [proc_close($process), $printed];
    }

    public function test_the_names_for_env_are_those_of_the_config(): void
    {
        $config = (string) file_get_contents(__DIR__ . '/../config/beepy.php');
        preg_match_all('/\bBEEPY_\w+/', (string) file_get_contents(__DIR__ . '/../README.md'), $found);
        self::assertContains('BEEPY_API_KEY', $found[0]);
        foreach ($found[0] as $name) {
            self::assertStringContainsString("env('{$name}')", $config);
        }
    }

    /** Level 5: from 6 on, PHPStan asks for the comments with types that a short example leaves out. */
    public function test_phpstan_accepts_every_block(): void
    {
        $command = [PHP_BINARY, __DIR__ . '/../vendor/bin/phpstan', 'analyse', '--no-progress', '--level=5', '--error-format=raw', '--memory-limit=1G', '--configuration', __DIR__ . '/../phpstan.neon.dist', ...array_values(self::files())];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $printed = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $printed);
    }
}
