<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

use Beepy\Webhook;
use Beepy\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/** The middleware `beepy.webhook`, in front of a route. */
final class WebhookTest extends TestCase
{
    private const string BODY = '{"type":"ask.answered","timestamp":"2026-12-03T04:22:40Z","data":{"ask":{"status":"answered"}}}';

    /** What the route was given. Null while no request got there. */
    private mixed $event = null;

    protected function defineRoutes($router): void
    {
        Route::post('/webhooks/beepy', function (Request $request): string {
            $this->event = $request->attributes->get('beepy_event');

            return 'handled';
        })->middleware('beepy.webhook');
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function deliver(string $body, array $headers): TestResponse
    {
        $this->event = null;
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(strtr($name, '-', '_'))] = $value;
        }

        return $this->call('POST', '/webhooks/beepy', server: $server, content: $body);
    }

    /** @return array<string, string> */
    private static function signed(string $body, ?int $time = null): array
    {
        $time ??= time();
        $signature = base64_encode(hash_hmac('sha256', "msg_example.{$time}.{$body}", self::SECRET_BYTES, true));

        return ['webhook-id' => 'msg_example', 'webhook-timestamp' => (string) $time, 'webhook-signature' => "v1,{$signature}"];
    }

    /** @param  array<string, string>  $headers */
    private function assertRefused(string $body, array $headers): void
    {
        $response = $this->deliver($body, $headers);
        $response->assertStatus(400);
        self::assertSame('', $response->getContent());
        self::assertNull($this->event);
    }

    public function test_a_signed_event_gets_to_the_route(): void
    {
        $this->configure(['webhook_secret' => 'whsec_' . base64_encode(self::SECRET_BYTES)]);
        $this->deliver(self::BODY, self::signed(self::BODY))->assertOk()->assertSee('handled');
        self::assertInstanceOf(WebhookEvent::class, $this->event);
        self::assertSame(['msg_example', 'ask.answered', 'answered'], [$this->event->id, $this->event->type, $this->event->ask?->status]);
    }

    /** The answer may come to a route long after the ask was sent, so the route looks at what the ask showed. */
    public function test_the_ask_of_an_event_shows_what_its_yes_is_for(): void
    {
        $this->configure(['webhook_secret' => base64_encode(self::SECRET_BYTES)]);
        $ask = ['status' => 'answered', 'answer' => ['answers' => ['confirm' => ['options' => ['approve']]]], 'details' => ['runs' => 'make deploy', 'where' => null]];
        $counts = function (array $ask): ?bool {
            $body = json_encode(['type' => 'ask.answered', 'data' => ['ask' => $ask]], JSON_THROW_ON_ERROR);
            $this->deliver($body, self::signed($body))->assertOk();
            self::assertInstanceOf(WebhookEvent::class, $this->event);

            return $this->event->ask?->approvedFor('make deploy');
        };
        self::assertTrue($counts($ask));
        self::assertFalse($counts([...$ask, 'details' => ['runs' => 'make deploy ', 'where' => null]]));
        self::assertFalse($counts([...$ask, 'details' => ['runs' => 'make deploy', 'where' => 'api-prod']]));
        self::assertFalse($counts([...$ask, 'details' => null]));
        self::assertFalse($counts([...$ask, 'changed' => ['at' => '2026-12-03T04:25:00Z', 'now' => 'make clean', 'ask_id' => 'ask-2']]));
        self::assertNull($counts([...$ask, 'changed' => 'yes'])); // an ask that cannot be read is none
    }

    public function test_any_other_request_gets_an_empty_400(): void
    {
        $this->configure(['webhook_secret' => base64_encode(self::SECRET_BYTES), 'app.debug' => true]);
        $this->assertRefused(self::BODY . ' ', self::signed(self::BODY));
        $this->assertRefused(self::BODY, []);
        $this->assertRefused(self::BODY, self::signed(self::BODY, time() - 400));
        $this->assertRefused('[]', self::signed('[]'));
    }

    public function test_the_tolerance_comes_from_the_config(): void
    {
        $this->configure(['webhook_secret' => base64_encode(self::SECRET_BYTES), 'webhook_tolerance' => '900']);
        $this->deliver(self::BODY, self::signed(self::BODY, time() - 400))->assertOk();
    }

    /** @return iterable<array{mixed}> */
    public static function unusable(): iterable
    {
        yield from [[null], [''], ['not base64!']];
    }

    /** It is the app that is wrong here and not the request, so Laravel reports it like any other error. */
    #[DataProvider('unusable')]
    public function test_without_a_usable_secret_nothing_gets_to_the_route(mixed $secret): void
    {
        $this->configure(['webhook_secret' => $secret]);
        $this->deliver(self::BODY, self::signed(self::BODY))->assertStatus(500);
        self::assertNull($this->event);
    }

    public function test_every_vector_of_the_kit(): void
    {
        $file = self::kitFile('webhook/vectors.json');
        self::assertIsArray($file);
        /** @var list<array<string, mixed>> $vectors */
        $vectors = $file['vectors'];
        $passed = 0;
        $refused = 0;
        foreach ($vectors as $vector) {
            /** @var list<array<string, mixed>> $steps */
            $steps = $vector['steps'] ?? [[]];
            foreach ($steps as $step) {
                /** @var array{id: string, secret: string, tolerance_s: int, now: float, headers: array<string, string>, payload: string, expect: array{ok: bool, result?: array<string, mixed>, error?: array{type: string, reason?: string}}} $case */
                $case = [...$vector, ...$step];
                $name = $case['id'] . ': ' . (is_string($step['title'] ?? null) ? $step['title'] : '');
                $this->configure(['webhook_secret' => $case['secret'], 'webhook_tolerance' => $case['tolerance_s']]);
                $this->application()->forgetInstance(Webhook::class);
                $this->application()->afterResolving(Webhook::class, static function (Webhook $webhook) use ($case): void {
                    (new \ReflectionProperty($webhook, 'now'))->setValue($webhook, static fn(): float => $case['now']);
                });
                $response = $this->deliver($case['payload'], $case['headers']);
                if ($case['expect']['ok']) {
                    $passed++;
                    self::assertSame(200, $response->getStatusCode(), $name);
                    self::assertInstanceOf(WebhookEvent::class, $this->event, $name);
                    self::assertSame($case['expect']['result']['id'] ?? null, $this->event->id, $name);
                    self::assertSame($case['expect']['result']['type'] ?? null, $this->event->type, $name);
                } else {
                    $refused++;
                    $error = $case['expect']['error'] ?? [];
                    $isOurs = ($error['type'] ?? '') === 'config' || ($error['reason'] ?? '') === 'bad_secret';
                    self::assertSame($isOurs ? 500 : 400, $response->getStatusCode(), $name);
                    self::assertNull($this->event, $name);
                    if (! $isOurs) {
                        self::assertSame('', $response->getContent(), $name);
                    }
                }
            }
        }
        self::assertCount(18, $vectors);
        self::assertGreaterThan(20, $passed);
        self::assertGreaterThan(20, $refused);
    }
}
