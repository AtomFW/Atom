<?php

declare(strict_types=1);

/**
 * Small HTTP/1.1 server for `HttpClient` tests. Unlike `php -S` it serves many connections at once,
 * so tests can prove that requests really run in parallel. Prints its port and ends when its standard input closes
 * or after two minutes.
 */

$server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $error) ?: exit(1);
\stream_set_blocking($server, false);
echo \substr((string) \strrchr((string) \stream_socket_get_name($server, false), ':'), 1), "\n";

$clients = [];
$connections = 0;
$running = 0;
$peak = 0;
$counters = [];
$started = \microtime(true);

$send = static function (int $id, int $status, array $headers, string $body, bool $close = false) use (&$clients): void {
    $head = "HTTP/1.1 {$status} X\r\n";
    foreach ($headers as $name => $values) {
        foreach ((array) $values as $value) {
            $head .= "{$name}: {$value}\r\n";
        }
    }
    $clients[$id]['out'] .= $head . 'Content-Length: ' . \strlen($body) . "\r\n\r\n" . $body;
    $clients[$id]['close'] = $close;
};

$handle = static function (int $id, string $method, string $target, array $headers, string $body) use (&$clients, &$connections, &$running, &$peak, &$counters, $send): void {
    $path = (string) \parse_url($target, \PHP_URL_PATH);
    \parse_str((string) \parse_url($target, \PHP_URL_QUERY), $query);
    $json = ['Content-Type' => 'application/json'];
    $key = (string) ($query['key'] ?? 'default');
    $timers = &$clients[$id]['timers'];

    switch ($path) {
        case '/echo':
            $send($id, 200, $json, (string) \json_encode([
                'method' => $method, 'target' => $target, 'query' => $query, 'headers' => $headers,
                'body' => \base64_encode($body), 'connection' => $clients[$id]['number'],
            ]));
            break;
        case '/slow':
            $running++;
            $peak = \max($peak, $running);
            $timers[] = [\microtime(true) + (float) ($query['s'] ?? 0.2), static function () use ($id, $send, $json, &$running, $query): void {
                $running--;
                $send($id, 200, $json, (string) \json_encode(['s' => $query['s'] ?? null]));
            }];
            break;
        case '/stats':
            $send($id, 200, $json, (string) \json_encode(['connections' => $connections, 'peak' => $peak, 'counters' => $counters]));
            $peak = 0;
            break;
        case '/flaky': // Fails `n` times, then succeeds
            $counters[$key] = ($counters[$key] ?? 0) + 1;
            $failing = $counters[$key] <= (int) ($query['n'] ?? 1);
            $send($id, $failing ? (int) ($query['status'] ?? 503) : 200, $failing && isset($query['after']) ? ['Retry-After' => $query['after']] : [], $failing ? 'busy' : 'done ' . $body);
            break;
        case '/drop': // Closes the connection without an answer `n` times
            $counters[$key] = ($counters[$key] ?? 0) + 1;
            $counters[$key] <= (int) ($query['n'] ?? 1) ? $clients[$id]['close'] = true : $send($id, 200, [], 'ok');
            break;
        case '/status':
            $send($id, (int) $query['code'], $json, '{"error":"status"}');
            break;
        case '/redirect':
            $send($id, (int) ($query['code'] ?? 302), ['Location' => $query['to']], 'moved');
            break;
        case '/loop':
            $send($id, 302, ['Location' => '/loop'], '');
            break;
        case '/set-cookie':
            $send($id, 200, ['Set-Cookie' => ['session=abc%201; Path=/; HttpOnly', 'theme=dark; Path=/echo', 'evil=1; Domain=example.com']], '');
            break;
        case '/big':
            $send($id, 200, ['Content-Type' => 'application/octet-stream'], \str_repeat('0123456789abcdef', \intdiv((int) $query['bytes'], 16)));
            break;
        case '/gzip':
            $send($id, 200, ['Content-Encoding' => 'gzip'], (string) \gzencode(\str_repeat('a', (int) $query['bytes'])));
            break;
        case '/digest':
            if (!\str_starts_with($headers['authorization'] ?? '', 'Digest ')) {
                $send($id, 401, ['WWW-Authenticate' => 'Digest realm="t", nonce="abc", qop="auth", algorithm=MD5'], 'login');
                break;
            }
            $send($id, 200, [], 'welcome');
            break;
        case '/sse':
            $clients[$id]['out'] .= "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n";
            $from = (int) ($headers['last-event-id'] ?? 0);
            foreach ([1, 2] as $step) {
                $number = $from + $step;
                $timers[] = [\microtime(true) + 0.03 * $step, static function () use ($id, &$clients, $number, $step): void {
                    $clients[$id]['out'] .= ": ping\nid: {$number}\nevent: tick\nretry: 20\ndata: {\"n\":{$number}}\ndata: \n\n";
                    $clients[$id]['close'] = $step === 2;
                }];
            }
            break;
        case '/lines':
            $clients[$id]['out'] .= "HTTP/1.1 200 OK\r\nContent-Type: application/x-ndjson\r\nTransfer-Encoding: chunked\r\n\r\n";
            foreach (["{\"a\":1}\n{\"a\"", ":2}\n", ''] as $i => $part) {
                $timers[] = [\microtime(true) + 0.05 * ($i + 1), static function () use ($id, &$clients, $part): void {
                    $clients[$id]['out'] .= \dechex(\strlen($part)) . "\r\n{$part}\r\n";
                }];
            }
            break;
        case '/stall': // Headers, one chunk, then silence
            $clients[$id]['out'] .= "HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\nstart";
            break;
        case '/job': // Ready after `n` questions
            $counters[$key] = ($counters[$key] ?? 0) + 1;
            $send($id, 200, $json, (string) \json_encode(['ready' => $counters[$key] > (int) ($query['n'] ?? 2), 'asked' => $counters[$key]]));
            break;
        default:
            $send($id, 404, $json, '{"error":"not found"}');
    }
};

$stdin = \STDIN;
while (\microtime(true) - $started < 120) {
    $read = [$server];
    $write = [];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
        if ($client['out'] !== '') {
            $write[] = $client['socket'];
        }
    }
    $except = null;
    \stream_select($read, $write, $except, 0, 4000);

    while (($socket = @\stream_socket_accept($server, 0)) !== false) {
        \stream_set_blocking($socket, false);
        $clients[(int) $socket] = ['socket' => $socket, 'in' => '', 'out' => '', 'close' => false, 'timers' => [], 'number' => ++$connections];
    }

    foreach ($clients as $id => $_) {
        foreach ($clients[$id]['timers'] as $i => [$at, $callback]) {
            if ($at <= \microtime(true)) {
                unset($clients[$id]['timers'][$i]);
                $callback();
            }
        }

        $data = @\fread($clients[$id]['socket'], 262144);
        if ($data === false || ($data === '' && \feof($clients[$id]['socket']))) {
            foreach ($clients[$id]['timers'] as [, $callback]) {
                $callback(); // Keeps the number of running requests right after a cancelled one
            }
            @\fclose($clients[$id]['socket']);
            unset($clients[$id]);
            continue;
        }
        $clients[$id]['in'] .= $data;

        while (($end = \strpos($clients[$id]['in'], "\r\n\r\n")) !== false) {
            $lines = \explode("\r\n", \substr($clients[$id]['in'], 0, $end));
            [$method, $target] = \explode(' ', (string) \array_shift($lines));
            $headers = [];
            foreach ($lines as $line) {
                [$name, $value] = \explode(':', $line, 2);
                $headers[\strtolower($name)] = \trim($value);
            }

            $rest = \substr($clients[$id]['in'], $end + 4);
            if (\strtolower($headers['transfer-encoding'] ?? '') === 'chunked') {
                if (!\str_ends_with($rest, "0\r\n\r\n")) {
                    break;
                }
                $body = '';
                while (\preg_match('/^([0-9a-f]+)\r\n/i', $rest, $size) === 1 && \hexdec($size[1]) > 0) {
                    $body .= \substr($rest, \strlen($size[0]), (int) \hexdec($size[1]));
                    $rest = \substr($rest, \strlen($size[0]) + (int) \hexdec($size[1]) + 2);
                }
                $clients[$id]['in'] = '';
            } else {
                $length = (int) ($headers['content-length'] ?? 0);
                if (\strlen($rest) < $length) {
                    break;
                }
                $body = \substr($rest, 0, $length);
                $clients[$id]['in'] = \substr($rest, $length);
            }
            $handle($id, $method, $target, $headers, $body);
        }

        if ($clients[$id]['out'] !== '') {
            $written = @\fwrite($clients[$id]['socket'], $clients[$id]['out']);
            $clients[$id]['out'] = \substr($clients[$id]['out'], (int) $written);
        }
        if ($clients[$id]['out'] === '' && $clients[$id]['close']) {
            @\fclose($clients[$id]['socket']);
            unset($clients[$id]);
        }
    }
}
