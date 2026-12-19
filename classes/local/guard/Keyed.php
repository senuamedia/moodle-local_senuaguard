<?php

/**
 * The Senua Guard verdict API, version 2: the keyed request.
 *
 * CONTRACT.md, "Verdict API v2: the keyed request".
 *
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The visitor's request written again with its text replaced by keyed labels.
 *
 * Every run of its text is replaced by a keyed label under a secret only the
 * site holds, so the API never receives the text: the site secret, the
 * labels, the keyed request, and the positions an answer returns mapped back
 * to the site's own words. The same bytes as the C and JavaScript cores.
 *
 * A run is a maximal sequence of bytes that are none of ASCII punctuation, the
 * space and the ASCII control characters (bytes 0x80 and above belong to
 * runs). Every other byte is kept as it is.
 */
final class Keyed
{
    /**
     * The verdict route; the site's label follows, and nothing after it.
     */
    public const ROUTE_PREFIX = '/__senua/v2/verdict/';

    /**
     * The route an admin's mark is sent to.
     */
    public const DECLARE_PREFIX = '/__senua/v2/declare/';

    /**
     * The type of a keyed request.
     */
    public const CONTENT_TYPE = 'application/vnd.senua.keyed-request';

    /**
     * The text whose label is the secret's id.
     *
     * It holds "-", so no run can be it.
     */
    public const SECRET_ID_TEXT = 'senua-secret-id';

    /**
     * The admin's marks, as the declare route takes them.
     *
     * "ok" is sent as normal.
     */
    public const NORMAL = 'normal';
    public const SPAM = 'spam';

    /**
     * A declare the instance took (200 with X-Senua-Declared).
     */
    public const DECLARED = 'declared';

    /**
     * A declare the instance refused.
     *
     * 400 (the mark or the secret's id), 404 (no such site), 503 (not taken
     * now).
     */
    public const DECLARE_REFUSED = 'declare_refused';
    public const DECLARE_NO_SITE = 'declare_no_site';
    public const DECLARE_LATER = 'declare_later';

    /**
     * A run of the request's text.
     */
    private const RUN = '/[0-9A-Za-z\x80-\xff]+/';

    /**
     * One symbol: a run, or any other byte by itself.
     */
    private const SYMBOL = '/[0-9A-Za-z\x80-\xff]+|[\x00-\x2f\x3a-\x40\x5b-\x60\x7b-\x7f]/';

    /**
     * What the escape step writes as "%" and two upper-case hex digits.
     */
    private const ESCAPED = '/[%\x00-\x1f\x7f]/';

    /**
     * A new site secret.
     *
     * The platform stores it in the site's own configuration, never shows it
     * after install and never sends it. A new secret is a new alphabet: every
     * label changes and the instance learns the site again, so a secret is made
     * again only when it may be known outside the site.
     *
     * @return string
     *   32 bytes from PHP's cryptographic random source, as 64 lower-case hex
     *   digits.
     */
    public static function makeSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Whether a site secret is as stored: exactly 64 lower-case hex digits.
     *
     * @param string $secret
     *   The secret.
     *
     * @return bool
     *   TRUE when it is.
     */
    public static function secretOk(string $secret): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $secret) === 1;
    }

    /**
     * The keyed label of a text.
     *
     * @param string $secret
     *   The site secret.
     * @param string $text
     *   The text.
     *
     * @return string
     *   The first 8 bytes of HMAC-SHA-256 with the secret's 32 bytes as the
     *   key, as 16 lower-case hex digits.
     */
    public static function label(string $secret, string $text): string
    {
        return self::labelRaw((string) hex2bin($secret), $text);
    }

    /**
     * The secret's id, sent as X-Senua-Secret-Id.
     *
     * The label of "senua-secret-id". It reveals nothing of the secret.
     *
     * @param string $secret
     *   The site secret.
     *
     * @return string
     *   The id.
     */
    public static function secretId(string $secret): string
    {
        return self::label($secret, self::SECRET_ID_TEXT);
    }

    /**
     * The keyed label of a text under the secret's raw bytes.
     *
     * @param string $key
     *   The secret's 32 bytes.
     * @param string $text
     *   The text.
     *
     * @return string
     *   The label.
     */
    private static function labelRaw(string $key, string $text): string
    {
        return substr(hash_hmac('sha256', $text, $key), 0, 16);
    }

    /**
     * The keyed request for a visitor request.
     *
     * Its passwords are already replaced: its request line, the visitor's Host
     * first, the fields version 1 forwards (each name in clear, each value
     * renamed), an empty line and the body. The target, and a body of type
     * application/x-www-form-urlencoded, are decoded first; every run is
     * renamed to its label; every "%" and control byte is then escaped. No
     * Content-Length line is written.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param string $secret
     *   The site secret.
     *
     * @return string
     *   The keyed request.
     */
    public static function request(VisitorRequest $r, string $secret): string
    {
        $key = (string) hex2bin($secret);
        $memo = [];
        $out = self::part($key, $r->method, false, $memo) . ' ' . self::part($key, $r->target, true, $memo) . ' '
            . self::part($key, $r->version, false, $memo) . "\r\n";
        $out .= 'Host: ' . self::part($key, (string) $r->field('Host'), false, $memo) . "\r\n";
        foreach (self::fields($r) as $f) {
            $out .= $f[0] . ': ' . self::part($key, $f[1], false, $memo) . "\r\n";
        }
        return $out . "\r\n" . self::part($key, $r->body, self::formBody($r), $memo);
    }

    /**
     * The fields the keyed request writes after Host, in order.
     *
     * Version 1's (Contract::fieldRemoved), less a field whose name is empty or
     * holds a line break or a NUL, which cannot be written in clear.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     *
     * @return list<array{0: string, 1: string}>
     *   The fields.
     */
    private static function fields(VisitorRequest $r): array
    {
        $connection = $r->fieldsNamed('Connection');
        $out = [];
        foreach ($r->fields as $f) {
            if (
                $f[0] === '' || strpbrk($f[0], "\r\n\0") !== false
                || Contract::fieldRemoved($f[0], $connection) || $r->carriesVisitor($f[1])
            ) {
                continue;
            }
            $out[] = $f;
        }
        return $out;
    }

    /**
     * Whether the body is a form the platforms decode before a site sees it.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     *
     * @return bool
     *   TRUE for an application/x-www-form-urlencoded body.
     */
    private static function formBody(VisitorRequest $r): bool
    {
        return strncasecmp((string) $r->field('Content-Type'), 'application/x-www-form-urlencoded', 33) === 0;
    }

    /**
     * One part of the request, keyed.
     *
     * Decoded when $decode (PHP's urldecode: "%" and two hex digits become that
     * byte, "+" a space, every other byte, a malformed escape included, as
     * written), each run renamed, then escaped.
     *
     * @param string $key
     *   The secret's 32 bytes.
     * @param string $s
     *   The part.
     * @param bool $decode
     *   Whether it is decoded first.
     * @param array<string, string> $memo
     *   The labels already made for this request.
     *
     * @return string
     *   The part, keyed.
     */
    private static function part(string $key, string $s, bool $decode, array &$memo): string
    {
        if ($decode) {
            $s = urldecode($s);
        }
        $renamed = (string) preg_replace_callback(
            self::RUN,
            static function (array $m) use ($key, &$memo): string {
                $run = $m[0];
                if (!isset($memo[$run])) {
                    $memo[$run] = self::labelRaw($key, $run);
                }
                return $memo[$run];
            },
            $s
        );
        return (string) preg_replace_callback(
            self::ESCAPED,
            static function (array $m): string {
                return sprintf('%%%02X', ord($m[0]));
            },
            $renamed
        );
    }

    /**
     * What a client sends for one keyed verdict.
     *
     * And keeps to send the admin's mark later. It holds no key and no clear
     * text but the Host.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param string $secret
     *   The site secret.
     *
     * @return array{secret_id: string, visitor: string, host: string, body: string}
     *   The secret's id, the visitor's label, the visitor's Host in clear (''
     *   when absent, empty or holding a line break or NUL, which is then not
     *   sent) and the keyed request.
     */
    public static function sent(VisitorRequest $r, string $secret): array
    {
        $host = (string) $r->field('Host');
        return [
            'secret_id' => self::secretId($secret),
            'visitor' => self::label($secret, $r->visitor),
            'host' => strpbrk($host, "\r\n\0") === false ? $host : '',
            'body' => self::request($r, $secret),
        ];
    }

    /**
     * Whether a kept record can be sent again.
     *
     * It may come back from the platform's database: the id and the label 16
     * lower-case hex digits, the Host with no line break or NUL, the body a
     * string.
     *
     * @param mixed $sent
     *   The record.
     *
     * @return bool
     *   TRUE when it can.
     *
     * @phpstan-assert-if-true array{secret_id: string, visitor: string, host: string, body: string} $sent
     */
    public static function sentOk($sent): bool
    {
        return is_array($sent)
            && is_string($sent['secret_id'] ?? null) && preg_match('/^[0-9a-f]{16}$/', $sent['secret_id']) === 1
            && is_string($sent['visitor'] ?? null) && preg_match('/^[0-9a-f]{16}$/', $sent['visitor']) === 1
            && is_string($sent['host'] ?? null) && strpbrk($sent['host'], "\r\n\0") === false
            && is_string($sent['body'] ?? null);
    }

    /**
     * The places an answer's X-Senua-Positions value names, by atom.
     *
     * An atom is "tok", or a field's name lower-cased. An entry that is not
     * "<atom>=<places>" is skipped; the line is informational.
     *
     * @param string $value
     *   The X-Senua-Positions value.
     *
     * @return array<string, list<array{0: int, 1: int}>>
     *   For each atom, its runs of places [first, last], 0-based.
     */
    public static function readPositions(string $value): array
    {
        $out = [];
        foreach (preg_split('/ +/', trim($value, " \t"), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            if (preg_match('/^([a-z0-9-]+)=([0-9,-]*)$/', $entry, $m) !== 1) {
                continue;
            }
            $places = [];
            $ok = true;
            if ($m[2] !== '') {
                foreach (explode(',', $m[2]) as $p) {
                    if (preg_match('/^([0-9]{1,9})(?:-([0-9]{1,9}))?$/', $p, $q) !== 1) {
                        $ok = false;
                        break;
                    }
                    $first = (int) $q[1];
                    $last = isset($q[2]) ? (int) $q[2] : $first;
                    if ($last < $first) {
                        $ok = false;
                        break;
                    }
                    $places[] = [$first, $last];
                }
            }
            if ($ok) {
                $out[$m[1]] = $places;
            }
        }
        return $out;
    }

    /**
     * A text's symbols: each run is one symbol, and every other byte is one.
     *
     * @param string $s
     *   The text.
     *
     * @return list<string>
     *   The symbols.
     */
    public static function symbols(string $s): array
    {
        preg_match_all(self::SYMBOL, $s, $m);
        return $m[0];
    }

    /**
     * Each atom's symbols in the site's own clear text.
     *
     * The request decoded as the keyed request is, its passwords replaced,
     * never renamed: "tok" is the method, a space, the target and, when there
     * is a body, a line feed and the body; a field's atom is its whole line
     * (name, colon, space, value, CRLF), every line of one name in order.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     *
     * @return array<string, list<string>>
     *   The symbols, by atom.
     */
    public static function atoms(VisitorRequest $r): array
    {
        $body = self::formBody($r) ? urldecode($r->body) : $r->body;
        $lines = ['host' => 'Host: ' . (string) $r->field('Host') . "\r\n"];
        foreach (self::fields($r) as $f) {
            $name = strtolower($f[0]);
            $lines[$name] = ($lines[$name] ?? '') . $f[0] . ': ' . $f[1] . "\r\n";
        }
        $atoms = ['tok' => self::symbols($r->method . ' ' . urldecode($r->target) . ($r->body !== '' ? "\n" . $body : ''))];
        foreach ($lines as $name => $line) {
            $atoms[$name] = self::symbols($line);
        }
        return $atoms;
    }

    /**
     * The answer's positions as the site's own words, for its review log.
     *
     * Places past an atom's end, and atoms the request does not carry, are left
     * out. Nothing here is ever sent.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param string $positions
     *   The answer's X-Senua-Positions value.
     *
     * @return array<string, list<string>>
     *   For each atom the answer names, the clear text of each run of places,
     *   in order ("tok=13-15" on the contract's example gives "Jane Citizen").
     */
    public static function explain(VisitorRequest $r, string $positions): array
    {
        $places = self::readPositions($positions);
        if ($places === []) {
            return [];
        }
        $atoms = self::atoms($r);
        $out = [];
        foreach ($places as $atom => $runs) {
            if (!isset($atoms[$atom])) {
                continue;
            }
            $symbols = $atoms[$atom];
            $n = count($symbols);
            $words = [];
            foreach ($runs as $run) {
                if ($run[0] >= $n) {
                    continue;
                }
                $words[] = implode('', array_slice($symbols, $run[0], min($run[1], $n - 1) - $run[0] + 1));
            }
            if ($words !== []) {
                $out[$atom] = $words;
            }
        }
        return $out;
    }

    /**
     * A declare's answer.
     *
     * @param int $status
     *   The answer's status code.
     * @param string|null $declared
     *   The answer's X-Senua-Declared value, or null.
     *
     * @return string
     *   DECLARED, the reason the instance refused it, or the reading of why
     *   there was none.
     */
    public static function readDeclared(int $status, ?string $declared): string
    {
        if ($status === 200) {
            return $declared !== null && preg_match('/^(normal|spam)( |$)/', $declared) === 1
                ? self::DECLARED : Reading::UNJUDGED_ANSWER;
        }
        if ($status === 401) {
            return Reading::UNJUDGED_KEY;
        }
        if ($status === 400) {
            return self::DECLARE_REFUSED;
        }
        if ($status === 404) {
            return self::DECLARE_NO_SITE;
        }
        if ($status === 503) {
            return self::DECLARE_LATER;
        }
        return Reading::UNJUDGED_STATUS;
    }
}
