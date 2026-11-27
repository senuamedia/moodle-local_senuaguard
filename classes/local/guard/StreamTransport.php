<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * One request, on a connection kept open between requests where PHP keeps one (a web server's worker process holds
 * a persistent socket to the instance, so only a worker's first request pays for the connection and the TLS
 * handshake): TLS with the peer's certificate and name verified, the request written as built, the answer's head
 * read and its body read through, the connection left open for the worker's next request. A connection is kept only
 * after an answer read whole that does not ask for it to be closed; after anything else it is closed. A kept
 * connection the instance closed meanwhile is the one case a request is sent again, once, on a new connection:
 * nothing of an answer had been read. Every wait shares one deadline. PHP warnings from the socket layer are kept
 * out of the visitor's page.
 */
final class StreamTransport implements TransportInterface
{
    /** an instance's answer head is a few hundred bytes; past this the answer is malformed */
    private const HEAD_CAP = 16384;

    /** an answer's body is read through to keep the connection only up to this; a longer one closes it */
    private const BODY_CAP = 65536;

    /** the kept connection had been closed by the instance: nothing of an answer was read */
    private const STALE = "\0stale";

    /**
     * @return Head|string
     */
    public function exchange(Config $config, string $request, float $deadline)
    {
        $answer = $this->once($config, $request, $deadline);
        if ($answer === self::STALE) {
            $answer = $this->once($config, $request, $deadline);
        }
        return $answer === self::STALE ? Reading::UNJUDGED_CONNECT : $answer;
    }

    /**
     * @return Head|string
     */
    private function once(Config $config, string $request, float $deadline)
    {
        $left = $deadline - microtime(true);
        if ($left <= 0) {
            return Reading::UNJUDGED_TIMEOUT;
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $config->host,
                'SNI_enabled' => true,
                'allow_self_signed' => false,
                'disable_compression' => true,
            ],
        ]);
        $remote = ($config->tls ? 'tls://' : 'tcp://') . $config->host . ':' . $config->port;

        $errno = 0;
        $errstr = '';
        $start = microtime(true);
        $flags = STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT;
        $socket = @stream_socket_client($remote, $errno, $errstr, $left, $flags, $context);
        if ($socket === false) {
            return $this->connectFailure((int) $errno, (string) $errstr, microtime(true) - $start >= $left);
        }
        // a persistent socket that has carried bytes before is one this worker kept
        $reused = @ftell($socket) !== 0;

        $keep = false;
        try {
            stream_set_blocking($socket, true);
            $written = 0;
            $length = strlen($request);
            while ($written < $length) {
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    return Reading::UNJUDGED_TIMEOUT;
                }
                stream_set_timeout($socket, (int) $left, (int) (($left - (int) $left) * 1e6));
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a network socket
                $n = @fwrite($socket, substr($request, $written));
                if ($n === false || $n === 0) {
                    $meta = stream_get_meta_data($socket);
                    if ($meta['timed_out']) {
                        return Reading::UNJUDGED_TIMEOUT;
                    }
                    return $reused ? self::STALE : Reading::UNJUDGED_CONNECT;
                }
                $written += $n;
            }

            $buf = '';
            for (;;) {
                $head = null;
                $state = Contract::parseHead($buf, $head);
                if ($state === 1 && $head !== null && $head->status < 200) {
                    $buf = (string) substr($buf, $head->length);
                    continue;
                }
                if ($state === 1 && $head !== null) {
                    $keep = $this->bodyRead($socket, $head, strlen($buf) - $head->length, $deadline);
                    return $head;
                }
                if ($state === -1 || strlen($buf) >= self::HEAD_CAP) {
                    return Reading::UNJUDGED_ANSWER;
                }
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    return Reading::UNJUDGED_TIMEOUT;
                }
                stream_set_timeout($socket, (int) $left, (int) (($left - (int) $left) * 1e6));
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- a network socket
                $chunk = @fread($socket, self::HEAD_CAP - strlen($buf));
                if ($chunk === false || $chunk === '') {
                    $meta = stream_get_meta_data($socket);
                    if ($meta['timed_out']) {
                        return Reading::UNJUDGED_TIMEOUT;
                    }
                    return $reused && $buf === '' ? self::STALE : Reading::UNJUDGED_CONNECT;
                }
                $buf .= $chunk;
            }
        } finally {
            if (!$keep) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a network socket
                @fclose($socket);
            }
        }
    }

    /**
     * The answer's body read through, so the connection's next bytes are the next answer's: true when the connection
     * may be kept (the answer does not close it, its length is stated and within BODY_CAP, and every byte of it was
     * read inside the deadline with nothing after it). $have: the body's bytes already read with the head.
     *
     * @param resource $socket
     */
    private function bodyRead($socket, Head $head, int $have, float $deadline): bool
    {
        if ($head->close || $head->chunked || $head->contentLength < 0 || $head->contentLength > self::BODY_CAP) {
            return false;
        }
        if ($have > $head->contentLength) {
            return false;
        }
        $need = $head->contentLength - $have;
        while ($need > 0) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return false;
            }
            stream_set_timeout($socket, (int) $left, (int) (($left - (int) $left) * 1e6));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- a network socket
            $chunk = @fread($socket, $need);
            if ($chunk === false || $chunk === '') {
                return false;
            }
            $need -= strlen($chunk);
        }
        return true;
    }

    private function connectFailure(int $errno, string $errstr, bool $outOfTime): string
    {
        if ($outOfTime || stripos($errstr, 'timed out') !== false) {
            return Reading::UNJUDGED_TIMEOUT;
        }
        if ($errno !== 0 || stripos($errstr, 'getaddrinfo') !== false || stripos($errstr, 'resolve') !== false) {
            return Reading::UNJUDGED_CONNECT;
        }
        // stream_socket_client fails with errno 0 when the TCP connection opened and the TLS handshake failed
        return Reading::UNJUDGED_TLS;
    }
}
