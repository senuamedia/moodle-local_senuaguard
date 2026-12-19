<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The form lock's token, the same in every Senua Guard client.
 *
 * A post without a valid one is refused before it lands.
 *
 * "<unix seconds>.<nonce>.<mac>": the nonce 16 random bytes in hex; the mac
 * the first 16 bytes, in hex, of HMAC-SHA-256 under the site's secret over
 * "<time>.<nonce>.<label>", where the label is the first 16 bytes, in hex, of
 * HMAC-SHA-256 under the secret over the visitor's address, a newline and
 * their browser's User-Agent. A token proves that the page asked the site for
 * it, recently, from this visitor; it is spent on use. The trap field's name
 * is "sg_" and the first 10 hex digits of HMAC-SHA-256 under the secret over
 * "honeypot".
 *
 * Where the platform's setting "let a visitor through when their address
 * changed" is on (off by default), a token has a fourth part,
 * "<unix seconds>.<nonce>.<mac>.<mac2>": the same mac over the browser's label
 * alone (HMAC-SHA-256 under the secret over a zero byte, "browser", a newline
 * and the User-Agent). A post whose token fails on the address alone is then
 * MOVED, not FORGED, when the request's cookie holds the same token.
 */
final class Token
{
    /**
     * The posted field, the request header and the cookie a token travels in.
     *
     * Then the page's declared-fields list.
     */
    public const FIELD = '_senua_guard_token';
    public const HEADER = 'X-Senua-Guard-Token';
    public const COOKIE = '__senua_guard';
    public const SENSITIVE = '_senua_guard_sensitive';

    /**
     * The outcomes of a check.
     */
    public const OK = 'ok';
    public const MISSING = 'missing';
    public const MALFORMED = 'malformed';
    public const FORGED = 'forged';
    public const EXPIRED = 'expired';
    public const REPLAYED = 'replayed';

    /**
     * Good but for the visitor's address, which changed since it was opened.
     *
     * An outcome only where the platform's setting asks for it (issue() and
     * check() with $moved). The platform lets the post through and says so.
     */
    public const MOVED = 'moved';

    /**
     * A new site secret.
     *
     * @return string
     *   32 random bytes in hex.
     */
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * The trap field's name for the site: stable for it, unguessable across.
     *
     * @param string $secret
     *   The site's secret.
     *
     * @return string
     *   The name.
     */
    public static function honeypotName(string $secret): string
    {
        return 'sg_' . substr(hash_hmac('sha256', 'honeypot', $secret), 0, 10);
    }

    /**
     * The keyed label of a visitor's address and browser.
     *
     * @param string $secret
     *   The site's secret.
     * @param string $address
     *   The visitor's address.
     * @param string $userAgent
     *   The visitor's User-Agent.
     *
     * @return string
     *   The label.
     */
    public static function label(string $secret, string $address, string $userAgent): string
    {
        return substr(hash_hmac('sha256', $address . "\n" . $userAgent, $secret), 0, 32);
    }

    /**
     * The mac over a token's time and nonce for a label.
     *
     * @param string $secret
     *   The site's secret.
     * @param string $time
     *   The token's time.
     * @param string $nonce
     *   The token's nonce.
     * @param string $label
     *   The visitor's label.
     *
     * @return string
     *   The mac.
     */
    public static function mac(string $secret, string $time, string $nonce, string $label): string
    {
        return substr(hash_hmac('sha256', $time . '.' . $nonce . '.' . $label, $secret), 0, 32);
    }

    /**
     * The keyed label of a visitor's browser alone.
     *
     * No address can begin with a zero byte: never a visitor's label.
     *
     * @param string $secret
     *   The site's secret.
     * @param string $userAgent
     *   The visitor's User-Agent.
     *
     * @return string
     *   The label.
     */
    public static function browserLabel(string $secret, string $userAgent): string
    {
        return substr(hash_hmac('sha256', "\0browser\n" . $userAgent, $secret), 0, 32);
    }

    /**
     * A token for this visitor at $now.
     *
     * With $moved (the setting "let a visitor through when their address
     * changed", off by default) the token carries a fourth part, the same mac
     * over the browser's label alone.
     *
     * @param string $secret
     *   The site's secret.
     * @param string $address
     *   The visitor's address.
     * @param string $userAgent
     *   The visitor's User-Agent.
     * @param int $now
     *   The time, Unix seconds.
     * @param string|null $nonce
     *   The nonce (32 lower-case hex digits: the tests' vector), or null for a
     *   fresh one.
     * @param bool $moved
     *   Whether the token carries the browser's mac.
     *
     * @return string
     *   The token.
     */
    public static function issue(
        string $secret,
        string $address,
        string $userAgent,
        int $now,
        ?string $nonce = null,
        bool $moved = false
    ): string {
        $t = (string) $now;
        $n = $nonce ?? bin2hex(random_bytes(16));
        $token = $t . '.' . $n . '.' . self::mac($secret, $t, $n, self::label($secret, $address, $userAgent));

        return $moved ? $token . '.' . self::mac($secret, $t, $n, self::browserLabel($secret, $userAgent)) : $token;
    }

    /**
     * What a token is, without spending it.
     *
     * The outcome is OK, MISSING, MALFORMED, FORGED or EXPIRED (a token from the
     * future is EXPIRED too); the nonce is set from MALFORMED on. With $moved a
     * four-part token whose mac fails for this address and whose fourth part
     * holds for this browser is MOVED (or EXPIRED): check() decides whether it
     * passes. Without $moved a four-part token is MALFORMED, as it always was.
     *
     * @param string $token
     *   The token.
     * @param string $secret
     *   The site's secret.
     * @param string $address
     *   The visitor's address.
     * @param string $userAgent
     *   The visitor's User-Agent.
     * @param int $now
     *   The time, Unix seconds.
     * @param int $validity
     *   How long a token is good for, in seconds.
     * @param bool $moved
     *   Whether a token's browser mac is read.
     *
     * @return array{0: string, 1: string, 2: int}
     *   The outcome, the nonce and the age in seconds.
     */
    public static function inspect(
        string $token,
        string $secret,
        string $address,
        string $userAgent,
        int $now,
        int $validity,
        bool $moved = false
    ): array {
        if ($token === '') {
            return [self::MISSING, '', 0];
        }

        $parts = explode('.', $token);
        $n = \count($parts);

        if (
            ($n !== 3 && !($moved && $n === 4)) || preg_match('/^[0-9]{1,12}$/', $parts[0]) !== 1
            || preg_match('/^[0-9a-f]{32}$/', $parts[1]) !== 1 || preg_match('/^[0-9a-f]{32}$/', $parts[2]) !== 1
            || ($n === 4 && preg_match('/^[0-9a-f]{32}$/', $parts[3]) !== 1)
        ) {
            return [self::MALFORMED, '', 0];
        }

        $outcome = self::OK;

        if (!hash_equals(self::mac($secret, $parts[0], $parts[1], self::label($secret, $address, $userAgent)), $parts[2])) {
            if ($n !== 4 || !hash_equals(self::mac($secret, $parts[0], $parts[1], self::browserLabel($secret, $userAgent)), $parts[3])) {
                return [self::FORGED, $parts[1], 0];
            }

            $outcome = self::MOVED;
        }

        $age = $now - (int) $parts[0];

        if ($age < 0 || $age > $validity) {
            return [self::EXPIRED, $parts[1], max(0, $age)];
        }

        return [$outcome, $parts[1], $age];
    }

    /**
     * Checks a token and spends it.
     *
     * A spent nonce is kept until the token could no longer pass (its
     * validity and a minute). With $moved, a token that fails on the address
     * alone is MOVED the first time it is shown, when the request's cookie
     * holds the same token (the page script sets it as the form is sent), and
     * FORGED when it does not: the platform lets a MOVED post through as it
     * does an OK one, and says so.
     *
     * @param string $token
     *   The token.
     * @param string $secret
     *   The site's secret.
     * @param string $address
     *   The visitor's address.
     * @param string $userAgent
     *   The visitor's User-Agent.
     * @param int $now
     *   The time, Unix seconds.
     * @param int $validity
     *   How long a token is good for, in seconds.
     * @param NonceStoreInterface $store
     *   Where spent nonces are kept.
     * @param int $ageMs
     *   Set to the token's age in milliseconds.
     * @param bool $moved
     *   Whether a token's browser mac is read.
     * @param string $cookie
     *   The request's token cookie.
     *
     * @return string
     *   OK the first time a good token is shown, REPLAYED after; otherwise
     *   inspect()'s outcome.
     */
    public static function check(
        string $token,
        string $secret,
        string $address,
        string $userAgent,
        int $now,
        int $validity,
        NonceStoreInterface $store,
        int &$ageMs = 0,
        bool $moved = false,
        string $cookie = ''
    ): string {
        [$outcome, $nonce, $age] = self::inspect($token, $secret, $address, $userAgent, $now, $validity, $moved);
        $ageMs = $age * 1000;

        if ($outcome === self::MOVED && !hash_equals($token, trim($cookie))) {
            $ageMs = 0;

            return self::FORGED;
        }

        if ($outcome !== self::OK && $outcome !== self::MOVED) {
            return $outcome;
        }

        return $store->spend($nonce, $now + $validity + 60) ? $outcome : self::REPLAYED;
    }
}
