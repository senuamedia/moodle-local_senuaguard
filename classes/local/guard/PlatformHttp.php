<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The built request handed to a platform's own HTTP client.
 *
 * A platform sends every request to Senua Guard through its own HTTP client
 * (Drupal's http_client, Joomla's HttpFactory, Moodle's curl), so the site's
 * proxy settings, its certificate store and its blocked hosts apply to it.
 * What the contract needs that such a client does not do by itself is set
 * through cURL's own options, which each of them passes through: the address
 * as built (no dot segment removed), exactly the built request's fields in
 * their order (a field the client or cURL adds on its own switched off), and
 * the wait left before the deadline in milliseconds. A redirect is never
 * followed. This class takes the built request apart, gives those options and
 * reads a failure; the platform's transport sends it.
 */
final class PlatformHttp
{
    /**
     * The fields an HTTP client or cURL sends of its own.
     *
     * Switched off when the built request does not carry them.
     */
    public const ADDED = ['User-Agent', 'Accept', 'Accept-Encoding', 'Content-Type', 'Expect', 'Connection'];

    /**
     * The built request's parts.
     *
     * @param string $request
     *   The request as the core built it.
     *
     * @return array{0: string, 1: string, 2: list<array{0: string, 1: string}>, 3: string}|null
     *   The method, the target, the fields in their order and the body; null
     *   for bytes the core never builds.
     */
    public static function parts(string $request): ?array
    {
        $end = strpos($request, "\r\n\r\n");
        if ($end === false) {
            return null;
        }
        $lines = explode("\r\n", substr($request, 0, $end));
        $first = (string) array_shift($lines);
        if (preg_match('/^([A-Z]{1,16}) (\/[^ ]*) HTTP\/1\.1$/', $first, $m) !== 1) {
            return null;
        }
        $fields = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                return null;
            }
            $value = substr($line, $colon + 1);
            $fields[] = [substr($line, 0, $colon), str_starts_with($value, ' ') ? substr($value, 1) : $value];
        }
        return [$m[1], $m[2], $fields, substr($request, $end + 4)];
    }

    /**
     * The address the request goes to.
     *
     * @param Config $config
     *   The configuration.
     * @param string $target
     *   The built request's target.
     *
     * @return string
     *   The scheme, the API's host and the target as built.
     */
    public static function url(Config $config, string $target): string
    {
        return ($config->tls ? 'https://' : 'http://') . $config->apiHost . $target;
    }

    /**
     * The fields as a client's header map takes them.
     *
     * For a client sending without cURL's options: one entry a name, the
     * lines of a repeated name joined with ", " (as CONTRACT.md allows), Host
     * and Content-Length left to the client (the same values: the address's
     * host and the body's length).
     *
     * @param list<array{0: string, 1: string}> $fields
     *   The built request's fields.
     *
     * @return array<string, string>
     *   The header map.
     */
    public static function headers(array $fields): array
    {
        $out = [];
        $names = [];
        foreach ($fields as $f) {
            $k = strtolower($f[0]);
            if ($k === 'host' || $k === 'content-length') {
                continue;
            }
            if (isset($names[$k])) {
                $out[$names[$k]] .= ', ' . $f[1];
            } else {
                $names[$k] = $f[0];
                $out[$f[0]] = $f[1];
            }
        }
        return $out;
    }

    /**
     * The fields as cURL takes them.
     *
     * The built request's lines in their order (an empty value written
     * "Name;", which is how cURL sends one), Content-Length left to cURL (the
     * same length: it frames the same body), and every field of ADDED the
     * request does not carry switched off ("Name:").
     *
     * @param list<array{0: string, 1: string}> $fields
     *   The built request's fields.
     *
     * @return list<string>
     *   The lines for CURLOPT_HTTPHEADER.
     */
    public static function curlFields(array $fields): array
    {
        $out = [];
        $have = [];
        foreach ($fields as $f) {
            $have[strtolower($f[0])] = true;
            if (strtolower($f[0]) === 'content-length') {
                continue;
            }
            $out[] = $f[1] === '' ? $f[0] . ';' : $f[0] . ': ' . $f[1];
        }
        foreach (self::ADDED as $name) {
            if (!isset($have[strtolower($name)])) {
                $out[] = $name . ':';
            }
        }
        return $out;
    }

    /**
     * The cURL options that keep the contract, by their constants' names.
     *
     * A client given them by name (Moodle's curl) takes them as they are; one
     * given them by number takes curlOptions(). None without cURL.
     *
     * @param string $url
     *   The address, from url().
     * @param list<array{0: string, 1: string}> $fields
     *   The built request's fields.
     * @param float $deadline
     *   The microtime(true) by which the exchange ends.
     *
     * @return array<string, mixed>
     *   CURLOPT_URL, CURLOPT_PATH_AS_IS where cURL has it,
     *   CURLOPT_HTTPHEADER, CURLOPT_NOSIGNAL, CURLOPT_TIMEOUT_MS,
     *   CURLOPT_CONNECTTIMEOUT_MS and CURLOPT_FOLLOWLOCATION off.
     */
    public static function curlOptionsByName(string $url, array $fields, float $deadline): array
    {
        if (!defined('CURLOPT_URL')) {
            return [];
        }
        $ms = max(1, (int) ceil(($deadline - microtime(true)) * 1000));
        $out = ['CURLOPT_URL' => $url];
        if (defined('CURLOPT_PATH_AS_IS')) {
            $out['CURLOPT_PATH_AS_IS'] = true;
        }
        return $out + [
            'CURLOPT_HTTPHEADER' => self::curlFields($fields),
            'CURLOPT_NOSIGNAL' => true,
            'CURLOPT_TIMEOUT_MS' => $ms,
            'CURLOPT_CONNECTTIMEOUT_MS' => $ms,
            'CURLOPT_FOLLOWLOCATION' => false,
        ];
    }

    /**
     * The same options by their constants' values.
     *
     * @param string $url
     *   The address, from url().
     * @param list<array{0: string, 1: string}> $fields
     *   The built request's fields.
     * @param float $deadline
     *   The microtime(true) by which the exchange ends.
     *
     * @return array<int, mixed>
     *   The options, for curl_setopt_array or a client passing them on.
     */
    public static function curlOptions(string $url, array $fields, float $deadline): array
    {
        $out = [];
        foreach (self::curlOptionsByName($url, $fields, $deadline) as $name => $value) {
            $number = constant($name);
            if (is_int($number)) {
                $out[$number] = $value;
            }
        }
        return $out;
    }

    /**
     * The unjudged reading of a request the client could not complete.
     *
     * Past the deadline, or cURL's timeout, is a timeout; cURL's TLS errors,
     * and a certificate or handshake failure, are TLS; an answer cURL could
     * not read is a bad answer; anything else (refused, no such name, a host
     * the platform blocks, closed early) is a failed connection.
     *
     * @param string $message
     *   The client's error message.
     * @param float $deadline
     *   The exchange's deadline.
     * @param int $code
     *   cURL's error number when the client gives it, 0 when not.
     *
     * @return string
     *   The reading.
     */
    public static function failure(string $message, float $deadline, int $code = 0): string
    {
        $m = strtolower($message);
        if ($code === 0 && preg_match('/curl error:? ?([0-9]+)/', $m, $c) === 1) {
            $code = (int) $c[1];
        }
        if (microtime(true) >= $deadline || str_contains($m, 'timed out') || $code === 28) {
            return Reading::UNJUDGED_TIMEOUT;
        }
        if ($code !== 0) {
            if (in_array($code, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true)) {
                return Reading::UNJUDGED_TLS;
            }
            return $code === 8 ? Reading::UNJUDGED_ANSWER : Reading::UNJUDGED_CONNECT;
        }
        if (str_contains($m, 'certificate') || str_contains($m, 'handshake') || str_contains($m, 'ssl operation failed')) {
            return Reading::UNJUDGED_TLS;
        }
        return Reading::UNJUDGED_CONNECT;
    }

    /**
     * An answer's head, from its status and a way to read its fields.
     *
     * @param int $status
     *   The answer's status code.
     * @param callable(string): ?string $field
     *   The first value of a field by its lower-case name, null when absent.
     *
     * @return Head|string
     *   The head, or the unjudged reading of a status no HTTP answer has.
     */
    public static function head(int $status, callable $field)
    {
        if ($status < 100) {
            return Reading::UNJUDGED_ANSWER;
        }
        $head = new Head($status, 0);
        $head->verdict = self::trimmed($field('x-senua-verdict'));
        $head->positions = self::trimmed($field('x-senua-positions'));
        $head->declared = self::trimmed($field('x-senua-declared'));
        return $head;
    }

    /**
     * A field's value without its outer spaces and tabs.
     *
     * @param mixed $v
     *   The value, null when the field was absent.
     *
     * @return string|null
     *   The value trimmed, or null.
     */
    private static function trimmed($v): ?string
    {
        return is_string($v) ? trim($v, " \t") : null;
    }
}
