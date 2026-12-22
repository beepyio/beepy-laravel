<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

// The program behind `Api`: php serve.php <log file> <the answers as JSON>
// It gives one answer to each connection, and the last one again and again.

$log = $argv[1] ?? '';
/** @var non-empty-list<array{int, mixed}> $answers */
$answers = json_decode($argv[2] ?? '', true, 512, JSON_THROW_ON_ERROR);
$listener = stream_socket_server('tcp://127.0.0.1:0');
if ($listener === false) {
    exit(1);
}
echo stream_socket_get_name($listener, false), "\n";

while ($connection = @stream_socket_accept($listener, 60)) {
    $request = '';
    $length = null; // of the whole request, known once its head is there
    while (($length === null || strlen($request) < $length) && ($more = fread($connection, 65_536)) !== false && $more !== '') {
        $request .= $more;
        $head = strpos($request, "\r\n\r\n");
        if ($length === null && $head !== false) {
            $length = $head + 4 + (preg_match('/^content-length: ([0-9]+)/im', $request, $found) === 1 ? (int) $found[1] : 0);
        }
    }
    file_put_contents($log, base64_encode($request) . "\n", FILE_APPEND);
    [$status, $body] = count($answers) > 1 ? array_shift($answers) : $answers[0];
    $body = json_encode($body, JSON_THROW_ON_ERROR);
    fwrite($connection, "HTTP/1.1 {$status} Answer\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
    fclose($connection);
}
