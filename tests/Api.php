<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

namespace Beepy\Laravel\Tests;

/** A stand-in for the API on this computer. It stops when nobody holds this object any more. */
final class Api
{
    public const array POST = ['id' => '0193f0a9-2222-7aaa-8bbb-000000000001', 'title' => 'Deploy finished', 'status' => 'open'];

    public readonly string $url;

    private readonly string $log;

    /** @var resource */
    private $process;

    /** @param  array{int, mixed}  ...$answers  The status and the body of each answer. The last one comes again and again. */
    public function __construct(array ...$answers)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'beepy');
        $answers = $answers === [] ? [[201, self::POST]] : array_values($answers);
        $process = proc_open([PHP_BINARY, __DIR__ . '/serve.php', $this->log, json_encode($answers, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new \RuntimeException('the server did not start');
        }
        $this->process = $process;
        $this->url = 'http://' . trim((string) fgets($pipes[1]));
    }

    public function __destruct()
    {
        proc_terminate($this->process);
        proc_close($this->process);
        unlink($this->log);
    }

    /** @return list<array{line: string, headers: array<string, string>, json: mixed}> The requests that came. */
    public function requests(): array
    {
        $requests = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$head, $body] = explode("\r\n\r\n", base64_decode($line), 2);
            $lines = explode("\r\n", $head);
            $first = (string) array_shift($lines);
            $headers = [];
            foreach ($lines as $header) {
                [$name, $value] = explode(': ', $header, 2);
                $headers[strtolower($name)] = $value;
            }
            $requests[] = ['line' => $first, 'headers' => $headers, 'json' => $body === '' ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
        }

        return $requests;
    }

    /** @return list<mixed> The body of each request that came. */
    public function bodies(): array
    {
        return array_column($this->requests(), 'json');
    }

    /** @return list<string> The idempotency key of each request that came. */
    public function keys(): array
    {
        return array_map(static fn(array $request): string => $request['headers']['idempotency-key'] ?? '', $this->requests());
    }
}
