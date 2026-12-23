<?php

declare(strict_types=1);

/*
 * A scripted webhook receiver for tests. The path says how it behaves.
 *
 *     php server.php <directory> <address> [certificate]
 *
 * It writes its port to "<directory>/port" and every request it understands to
 * "<directory>/requests.jsonl". With a certificate file (certificate and key in
 * one PEM) it speaks TLS. One process per connection, so a slow answer never
 * holds up the next test. It stops when the process that started it is gone.
 */

$arguments = $_SERVER['argv'] ?? null;
assert(is_array($arguments));
[$directory, $address, $certificate] = array_map(
    static fn (mixed $argument): string => is_string($argument) ? $argument : '',
    array_values(array_slice($arguments, 1, 3)),
) + ['', '', ''];

$context = stream_context_create($certificate === '' ? [] : ['ssl' => ['local_cert' => $certificate]]);
$host = str_contains($address, ':') ? "[{$address}]" : $address;
$server = stream_socket_server("tcp://{$host}:0", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "Cannot listen: {$error}\n");
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
file_put_contents($directory.'/port.tmp', substr($name, (int) strrpos($name, ':') + 1));
rename($directory.'/port.tmp', $directory.'/port');

$parent = posix_getppid();
pcntl_signal(SIGCHLD, SIG_IGN);

while (posix_getppid() === $parent) {
    $connection = @stream_socket_accept($server, 1);

    if ($connection === false) {
        continue;
    }

    if (pcntl_fork() === 0) {
        serve($connection, $directory, $certificate !== '');
        // Not exit(): the child must not run the parent's cleanup.
        posix_kill((int) getmypid(), SIGKILL);
    }

    fclose($connection);
}

/**
 * @param  resource  $connection
 */
function serve($connection, string $directory, bool $tls): void
{
    // Taken before TLS starts, while the stream is still a plain socket.
    $socket = socket_import_stream($connection);
    stream_set_timeout($connection, 10);

    if ($tls && @stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        return;
    }

    $head = '';

    while (! str_contains($head, "\r\n\r\n")) {
        $chunk = fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            return;
        }

        $head .= $chunk;

        // A TLS greeting sent to a plain server: answer like one, with an error.
        if ($head[0] === "\x16") {
            fwrite($connection, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\n\r\n");

            return;
        }
    }

    [$head, $body] = explode("\r\n\r\n", $head, 2);
    $lines = explode("\r\n", $head);
    [$method, $target] = explode(' ', (string) array_shift($lines)) + ['', '/'];
    $headers = [];

    foreach ($lines as $line) {
        [$header, $value] = explode(':', $line, 2) + ['', ''];
        $headers[strtolower($header)] = trim($value);
    }

    while (strlen($body) < (int) ($headers['content-length'] ?? 0)) {
        $chunk = fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            break;
        }

        $body .= $chunk;
    }

    file_put_contents($directory.'/requests.jsonl', json_encode([
        'method' => $method,
        'target' => $target,
        'headers' => $headers,
        'body' => base64_encode($body),
    ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

    $path = (string) parse_url($target, PHP_URL_PATH);
    parse_str((string) parse_url($target, PHP_URL_QUERY), $parameters);
    $query = static fn (string $key, string $default = ''): string => isset($parameters[$key]) && is_string($parameters[$key])
        ? $parameters[$key]
        : $default;

    if (preg_match('/\A\/status\/(\d{3})\z/', $path, $match) === 1) {
        $extra = $query('retry_after') === '' ? [] : ['Retry-After: '.$query('retry_after')];
        respond($connection, (int) $match[1], $query('body', "status {$match[1]}"), $extra);

        return;
    }

    switch ($path) {
        case '/redirect':
            respond($connection, (int) $query('status', '302'), '', ['Location: '.$query('to', '/landed')]);
            break;
        case '/slow':
            sleep((int) $query('seconds', '5'));
            respond($connection, 200, 'late');
            break;
        case '/slow-body':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 10\r\nConnection: close\r\n\r\nhalf-");
            sleep((int) $query('seconds', '5'));
            fwrite($connection, 'done!');
            break;
        case '/huge':
            $bytes = (int) $query('bytes', '1000000');
            fwrite($connection, "HTTP/1.1 {$query('status', '200')} X\r\nContent-Length: {$bytes}\r\nConnection: close\r\n\r\n");
            pour($connection, $bytes);
            break;
        case '/gzip':
            // A small compressed body that becomes a large one for whoever unpacks it.
            $packed = (string) gzencode(str_repeat('a', (int) $query('bytes', '20000000')), 9);
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: ".strlen($packed)."\r\nConnection: close\r\n\r\n".$packed);
            break;
        case '/endless':
            // No length: the body ends only when someone hangs up.
            fwrite($connection, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n");
            pour($connection, 500_000_000);
            break;
        case '/fail-once':
            $marker = $directory.'/failed-'.preg_replace('/[^a-z0-9-]/', '', $headers['webhook-delivery-id'] ?? '');
            $first = ! file_exists($marker);
            touch($marker);
            respond($connection, $first ? 503 : 200, $first ? 'not yet' : 'ok');
            break;
        case '/echo':
            // Sends back everything it was told, as a careless receiver might in an error page.
            respond($connection, (int) $query('status', '500'), $query('text').' '.json_encode($headers, JSON_THROW_ON_ERROR));
            break;
        case '/close':
            break;
        case '/reset':
            if ($socket !== false) {
                socket_set_option($socket, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
                socket_close($socket);
            }
            break;
        case '/partial':
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 100\r\nConnection: close\r\n\r\nshort");
            break;
        case '/garbage':
            fwrite($connection, "this is not HTTP\r\n\r\n");
            break;
        case '/switch-protocols':
            fwrite($connection, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: x\r\nConnection: Upgrade\r\n\r\n");
            break;
        default:
            respond($connection, 200, 'ok');
    }
}

/**
 * @param  resource  $connection
 * @param  list<string>  $headers
 */
function respond($connection, int $status, string $body, array $headers = []): void
{
    $headers = ["HTTP/1.1 {$status} Scripted", ...$headers, 'Content-Length: '.strlen($body), 'Connection: close'];
    fwrite($connection, implode("\r\n", $headers)."\r\n\r\n".$body);
}

/**
 * @param  resource  $connection
 */
function pour($connection, int $bytes): void
{
    while ($bytes > 0) {
        $written = @fwrite($connection, str_repeat('a', min($bytes, 8192)));

        if ($written === false || $written === 0) {
            return;
        }

        $bytes -= $written;
    }
}
