<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The visitor's request as the platform gives it.
 *
 * Its method, request target as received, fields in the platform's order,
 * body, and the visitor's address from the platform's own client-address
 * mechanism.
 */
final class VisitorRequest
{
    /**
     * The request's method.
     *
     * @var string
     */
    public $method;

    /**
     * The request target, as received.
     *
     * @var string
     */
    public $target;

    /**
     * The fields: name and value, in order.
     *
     * @var list<array{0: string, 1: string}>
     */
    public $fields;

    /**
     * The body.
     *
     * @var string
     */
    public $body;

    /**
     * The visitor's address.
     *
     * @var string
     */
    public $visitor;

    /**
     * Whether the body is larger than the client may send.
     *
     * It is then not kept.
     *
     * @var bool
     */
    public $oversize = false;

    /**
     * The visitor's protocol as the platform names it ("HTTP/1.1").
     *
     * Read only by the keyed request.
     *
     * @var string
     */
    public $version;

    /**
     * The post's message, set by the platform from its own content.
     *
     * A comment's text, a contact form's message, a forum post's message;
     * never from a field a site owner names; null for a post that carries none
     * (a log-in, a registration, a password reset). Sent as X-Senua-Text with
     * version 1 only (Contract::textValue); the keyed request never carries it.
     *
     * @var string|null
     */
    public $text = null;

    /**
     * Whether the platform can hold this post for its administrator's review.
     *
     * A comment, a forum post, a contact message the client keeps: in enforce
     * mode any BLOCK then holds it, never refusing the person
     * (Guard::outcome). Set by the platform; false (refused on a BLOCK) for
     * every other post, a log-in or a registration among them, where a hold
     * means nothing.
     *
     * @var bool
     */
    public $holdable = false;

    /**
     * Constructs a VisitorRequest.
     *
     * @param string $method
     *   The request's method.
     * @param string $target
     *   The request target, as received.
     * @param list<array{0: string, 1: string}> $fields
     *   The fields: name and value, in order.
     * @param string $body
     *   The body.
     * @param string $visitor
     *   The visitor's address.
     * @param string $version
     *   The visitor's protocol.
     */
    public function __construct(
        string $method,
        string $target,
        array $fields,
        string $body,
        string $visitor,
        string $version = 'HTTP/1.1'
    ) {
        $this->method = $method;
        $this->target = $target;
        $this->fields = $fields;
        $this->body = $body;
        $this->visitor = $visitor;
        $this->version = $version;
    }

    /**
     * What a password's value becomes in the request.
     *
     * One fixed value whatever the password, so neither its content nor its
     * length leaves the site, and the same request always gives the same bytes
     * (so capture, calibration and verdict see one shape). The contract names
     * no value; this is it.
     */
    public const PASSWORD_VALUE = 'replaced';

    /**
     * The page script's field that lists a form's password and card fields.
     *
     * By name, as the page declares them (Guard\Token::SENSITIVE).
     */
    private const DECLARED = '_senua_guard_sensitive';

    /**
     * The form token's field (Guard\Token::FIELD).
     *
     * Its value never leaves the site (replacePasswords).
     */
    private const TOKEN = '_senua_guard_token';

    /**
     * Whether a field's value holds the visitor's own address.
     *
     * A value part equal to it. The address is the visitor's identity and
     * travels as X-Senua-Visitor; a field that repeats it is not forwarded as
     * the request's content (CONTRACT.md, "Fields"). The fields named for an
     * address are never forwarded (Contract::fieldRemoved); this reads every
     * other field. The value's parts are split at spaces, commas, semicolons,
     * "=", quotes and brackets; when the visitor and a part are both addresses
     * (canonicalAddress) they are compared as addresses, so "2001:db8::7"
     * equals "2001:DB8:0:0:0:0:0:7" and "::ffff:192.0.2.1" equals "192.0.2.1";
     * otherwise as text, case folded. The same rule as the JavaScript core's
     * carriesVisitor.
     *
     * @param string $value
     *   The field's value.
     *
     * @return bool
     *   TRUE when it holds the visitor's address.
     */
    public function carriesVisitor(string $value): bool
    {
        $visitor = (string) $this->visitor;
        if ($visitor === '') {
            return false;
        }
        $address = self::canonicalAddress($visitor);
        foreach (preg_split('/[\s,;="\[\]]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $got = $address === null ? null : self::canonicalAddress($part);
            if ($got === null ? strcasecmp($part, $visitor) === 0 : $got === $address) {
                return true;
            }
        }
        return false;
    }

    /**
     * An address as one text for comparison.
     *
     * An IPv4 address is four decimal numbers 0 to 255 without leading zeros;
     * an IPv6 address is any of its text forms (RFC 4291 section 2.2: hex
     * digits of either case, leading zeros, one "::", a dotted IPv4 address as
     * the last 32 bits) written as its 16 bytes, and an IPv4-mapped IPv6
     * address ("::ffff:192.0.2.1") is its IPv4 address. An IPv6 address in
     * brackets, with or without a port after them ("[2001:db8::7]:4711"), and
     * an IPv4 address with a port ("192.0.2.1:4711") are the address. An IPv6
     * address with a zone ("fe80::1%eth0") is not read as one, and is compared
     * as text. The JavaScript core's canonicalAddress, line for line, so the
     * two cores read an address alike; written without inet_pton, which some
     * systems read differently (macOS's takes a zone, and an IPv4 address's
     * leading zeros).
     *
     * @param string $text
     *   The text.
     *
     * @return string|null
     *   The address's text, or null when the text is not an address.
     */
    public static function canonicalAddress(string $text): ?string
    {
        if (preg_match('/^\[([^\]]*)\](?::[0-9]{1,5})?\z/', $text, $bracketed) === 1) {
            $groups = self::ipv6Groups($bracketed[1]);
            return $groups === null ? null : self::groupsText($groups);
        }
        $v4 = self::ipv4Bytes(preg_match('/^([0-9.]+):[0-9]{1,5}\z/', $text, $ported) === 1 ? $ported[1] : $text);
        if ($v4 !== null) {
            return implode('.', $v4);
        }
        $groups = self::ipv6Groups($text);
        return $groups === null ? null : self::groupsText($groups);
    }

    /**
     * The IPv6 address's text for comparison.
     *
     * An IPv4-mapped address (::ffff:0:0/96) as its IPv4 address.
     *
     * @param list<int> $g
     *   The eight groups.
     *
     * @return string
     *   The text.
     */
    private static function groupsText(array $g): string
    {
        if ($g[0] === 0 && $g[1] === 0 && $g[2] === 0 && $g[3] === 0 && $g[4] === 0 && $g[5] === 0xffff) {
            return implode('.', [$g[6] >> 8, $g[6] & 255, $g[7] >> 8, $g[7] & 255]);
        }
        return implode(':', array_map(static fn (int $x): string => sprintf('%04x', $x), $g));
    }

    /**
     * The four bytes of a dotted-decimal IPv4 address.
     *
     * @param string $s
     *   The text.
     *
     * @return list<int>|null
     *   The bytes, or null.
     */
    private static function ipv4Bytes(string $s): ?array
    {
        $parts = explode('.', $s);
        if (count($parts) !== 4) {
            return null;
        }
        $out = [];
        foreach ($parts as $p) {
            if (preg_match('/^(?:0|[1-9][0-9]{0,2})\z/', $p) !== 1 || (int) $p > 255) {
                return null;
            }
            $out[] = (int) $p;
        }
        return $out;
    }

    /**
     * The eight 16-bit groups of an IPv6 address in text.
     *
     * @param string $s
     *   The text.
     *
     * @return list<int>|null
     *   The groups, or null.
     */
    private static function ipv6Groups(string $s): ?array
    {
        $halves = explode('::', $s);
        if (count($halves) > 2) {
            return null;
        }
        $head = self::hexGroups($halves[0], count($halves) === 1);
        $tail = count($halves) === 2 ? self::hexGroups($halves[1], true) : [];
        if ($head === null || $tail === null) {
            return null;
        }
        if (count($halves) === 1) {
            return count($head) === 8 ? $head : null;
        }
        // A "::" stands for one or more groups of zeros.
        $zeros = 8 - count($head) - count($tail);
        return $zeros < 1 ? null : array_merge($head, array_fill(0, $zeros, 0), $tail);
    }

    /**
     * The groups of "h:h:...:h" (none for "").
     *
     * @param string $s
     *   The text.
     * @param bool $last
     *   Whether its last part may be a dotted IPv4 address (two groups).
     *
     * @return list<int>|null
     *   The groups, or null.
     */
    private static function hexGroups(string $s, bool $last): ?array
    {
        if ($s === '') {
            return [];
        }
        $parts = explode(':', $s);
        $out = [];
        foreach ($parts as $i => $p) {
            if (preg_match('/^[0-9a-fA-F]{1,4}\z/', $p) === 1) {
                $out[] = (int) hexdec($p);
                continue;
            }
            $v4 = $last && $i === count($parts) - 1 ? self::ipv4Bytes($p) : null;
            if ($v4 === null) {
                return null;
            }
            $out[] = $v4[0] * 256 + $v4[1];
            $out[] = $v4[2] * 256 + $v4[3];
        }
        return $out;
    }

    /**
     * Replaces, in the body, every password's value with PASSWORD_VALUE.
     *
     * The value of every field named in $names (the platform's own password
     * fields) and of every field the page declared in its
     * _senua_guard_sensitive field. An urlencoded or multipart form's fields
     * are matched by name, by the name before its brackets or by any bracketed
     * part ("pass[pass1]" by "pass" or "pass1"), case folded; an empty value and
     * a multipart file are kept. A JSON body (any type naming json): a member
     * of an object, at any depth to 64, whose key is in $names (case folded)
     * and whose value is a non-empty string, a number or true has that value's
     * token alone replaced (by PASSWORD_VALUE as a JSON string); a body that is
     * not one well-formed JSON object or array is kept whole. Every other byte
     * is kept: the same rules as the C core's senua_passwords_replaced and the
     * JavaScript core's.
     *
     * @param list<string> $names
     *   The platform's own password fields.
     */
    public function replacePasswords(array $names): void
    {
        if ($this->body === '') {
            return;
        }
        $names = array_map('strtolower', $names);
        // Guard's own form token (its issue time, a nonce and a MAC) is the
        // site's, never the visitor's: it is new in every post, so its value is
        // replaced like a password's and the request's other bytes stay
        // comparable between visits.
        $names[] = self::TOKEN;
        $type = strtolower((string) $this->field('Content-Type'));
        if (strncmp($type, 'application/x-www-form-urlencoded', 33) === 0) {
            $this->body = self::urlencodedReplaced($this->body, $names);
        } elseif (strncmp($type, 'multipart/form-data', 19) === 0) {
            $this->body = self::multipartReplaced($this->body, (string) $this->field('Content-Type'), $names);
        } elseif (str_contains($type, 'json')) {
            $this->body = self::jsonBodyReplaced($this->body, $names);
        }
    }

    /**
     * Whether a form field's name is one of the names.
     *
     * The whole name, the part before its brackets, or a bracketed part.
     *
     * @param string $field
     *   The field's name.
     * @param list<string> $names
     *   The names, lower case.
     *
     * @return bool
     *   TRUE when it is.
     */
    private static function named(string $field, array $names): bool
    {
        $n = strtolower($field);
        if (in_array($n, $names, true)) {
            return true;
        }
        foreach (preg_split('/[\[\]]+/', $n, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (in_array($part, $names, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The names the page declared in its field's value ("a,b,c").
     *
     * @param string $value
     *   The field's value.
     *
     * @return list<string>
     *   The names, lower case.
     */
    private static function declared(string $value): array
    {
        return array_values(array_filter(array_map('strtolower', explode(',', $value)), static function (string $s): bool {
            return $s !== '';
        }));
    }

    /**
     * An urlencoded body with its passwords' values replaced.
     *
     * @param string $body
     *   The body.
     * @param list<string> $names
     *   The password fields' names, lower case.
     *
     * @return string
     *   The body.
     */
    private static function urlencodedReplaced(string $body, array $names): string
    {
        $pairs = explode('&', $body);
        foreach ($pairs as $pair) {
            $eq = strpos($pair, '=');
            if ($eq !== false && urldecode(substr($pair, 0, $eq)) === self::DECLARED) {
                $names = array_merge($names, self::declared(urldecode(substr($pair, $eq + 1))));
            }
        }
        foreach ($pairs as $i => $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false || $eq === strlen($pair) - 1) {
                continue;
            }
            if (self::named(urldecode(substr($pair, 0, $eq)), $names)) {
                $pairs[$i] = substr($pair, 0, $eq + 1) . self::PASSWORD_VALUE;
            }
        }
        return implode('&', $pairs);
    }

    /**
     * A multipart body with its passwords' values replaced.
     *
     * @param string $body
     *   The body.
     * @param string $type
     *   The Content-Type, naming the boundary.
     * @param list<string> $names
     *   The password fields' names, lower case.
     *
     * @return string
     *   The body.
     */
    private static function multipartReplaced(string $body, string $type, array $names): string
    {
        if (preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $type, $m) !== 1) {
            return $body;
        }
        $parts = explode('--' . ($m[1] !== '' ? $m[1] : $m[2]), $body);
        foreach ($parts as $part) {
            $p = self::part($part);
            if ($p !== null && $p[1] === self::DECLARED) {
                $names = array_merge($names, self::declared($p[2]));
            }
        }
        foreach ($parts as $i => $part) {
            $p = self::part($part);
            if ($p !== null && $p[2] !== '' && self::named($p[1], $names)) {
                $parts[$i] = $p[0] . "\r\n\r\n" . self::PASSWORD_VALUE . "\r\n";
            }
        }
        return implode('--' . ($m[1] !== '' ? $m[1] : $m[2]), $parts);
    }

    /**
     * One part of a multipart body between two boundaries.
     *
     * Shaped as CR LF, its headers, CR LF CR LF, its value, CR LF.
     *
     * @param string $part
     *   The part.
     *
     * @return array{0: string, 1: string, 2: string}|null
     *   Its headers, its field's name and its value; null for a file, or a part
     *   not so shaped.
     */
    private static function part(string $part): ?array
    {
        $end = strpos($part, "\r\n\r\n");
        if ($end === false || substr($part, -2) !== "\r\n") {
            return null;
        }
        $head = substr($part, 0, $end);
        if (preg_match('/name="([^"]*)"/i', $head, $n) !== 1 || stripos($head, 'filename=') !== false) {
            return null;
        }
        return [$head, $n[1], (string) substr($part, $end + 4, -2)];
    }

    /**
     * A JSON key longer than this, decoded, is compared as no name.
     *
     * The C core's PW_NAME_MAX.
     */
    private const JSON_NAME_MAX = 256;

    /**
     * A JSON body with the named members' values replaced.
     *
     * Every other byte is kept: a strict parse (RFC 8259) of one object or
     * array, twice; the second pass copies the body and puts PASSWORD_VALUE, as
     * a JSON string, in place of each named member's value token.
     *
     * @param string $body
     *   The body.
     * @param list<string> $names
     *   The names, lower case.
     *
     * @return string
     *   The body; not one well-formed object or array, it is kept whole.
     */
    private static function jsonBodyReplaced(string $body, array $names): string
    {
        if ($names === []) {
            return $body;
        }
        $j = ['s' => $body, 'n' => strlen($body), 'i' => 0, 'copied' => 0, 'out' => null, 'names' => $names];
        if (!self::jsonPass($j)) {
            return $body;
        }
        $j['out'] = '';
        self::jsonPass($j);
        return $j['out'] . substr($body, $j['copied']);
    }

    /**
     * One pass over the body.
     *
     * @param array{s: string, n: int, i: int, copied: int, out: string|null, names: list<string>} $j
     *   The parse's state.
     *
     * @return bool
     *   TRUE when it is one object or array, well formed, and nothing but white
     *   space after it.
     */
    private static function jsonPass(array &$j): bool
    {
        $j['i'] = 0;
        $j['copied'] = 0;
        if ($j['out'] !== null) {
            $j['out'] = '';
        }
        self::jsonWs($j);
        if ($j['i'] >= $j['n'] || ($j['s'][$j['i']] !== '{' && $j['s'][$j['i']] !== '[')) {
            return false;
        }
        $nonempty = false;
        if (!self::jsonValue($j, 0, $nonempty)) {
            return false;
        }
        self::jsonWs($j);
        return $j['i'] === $j['n'];
    }

    /**
     * Steps over white space at the position.
     *
     * @param array{s: string, n: int, i: int, copied: int, out: string|null, names: list<string>} $j
     *   The parse's state.
     */
    private static function jsonWs(array &$j): void
    {
        while ($j['i'] < $j['n'] && strpos(" \t\n\r", $j['s'][$j['i']]) !== false) {
            $j['i']++;
        }
    }

    /**
     * A string at the position.
     *
     * @param array{s: string, n: int, i: int, copied: int, out: string|null, names: list<string>} $j
     *   The parse's state.
     * @param string|null $key
     *   Set to its decoded text, each byte outside ASCII (and each escape of
     *   one) as "\x80", which matches no name; null when longer than
     *   JSON_NAME_MAX.
     *
     * @return bool
     *   TRUE when well formed (its escapes, and UTF-8).
     */
    private static function jsonString(array &$j, ?string &$key): bool
    {
        $key = null;
        $text = '';
        $s = $j['s'];
        $n = $j['n'];
        if ($j['i'] >= $n || $s[$j['i']] !== '"') {
            return false;
        }
        $j['i']++;
        while ($j['i'] < $n) {
            $c = ord($s[$j['i']]);
            if ($c === 0x22) {
                $j['i']++;
                $key = strlen($text) > self::JSON_NAME_MAX ? null : $text;
                return true;
            }
            if ($c < 0x20) {
                return false;
            }
            if ($c === 0x5c) {
                if ($j['i'] + 1 >= $n) {
                    return false;
                }
                $e = $s[$j['i'] + 1];
                $j['i'] += 2;
                if ($e === 'u') {
                    $hex = substr($s, $j['i'], 4);
                    if (strlen($hex) !== 4 || !ctype_xdigit($hex)) {
                        return false;
                    }
                    $cp = (int) hexdec($hex);
                    $j['i'] += 4;
                    $ch = $cp < 0x80 ? chr($cp) : "\x80";
                } elseif ($e === '"' || $e === '\\' || $e === '/') {
                    $ch = $e;
                } elseif ($e === 'b') {
                    $ch = "\x08";
                } elseif ($e === 'f') {
                    $ch = "\x0c";
                } elseif ($e === 'n') {
                    $ch = "\n";
                } elseif ($e === 'r') {
                    $ch = "\r";
                } elseif ($e === 't') {
                    $ch = "\t";
                } else {
                    return false;
                }
            } elseif ($c < 0x80) {
                $ch = chr($c);
                $j['i']++;
            } else {
                // A UTF-8 sequence: its lead byte (C2 to DF, E0 to EF or F0 to
                // F4) and its one, two or three continuation bytes.
                if ($c < 0xc2 || $c > 0xf4) {
                    return false;
                }
                $more = $c >= 0xf0 ? 3 : ($c >= 0xe0 ? 2 : 1);
                $j['i']++;
                while ($more-- > 0) {
                    if ($j['i'] >= $n || (ord($s[$j['i']]) & 0xc0) !== 0x80) {
                        return false;
                    }
                    $j['i']++;
                }
                $ch = "\x80";
            }
            if (strlen($text) <= self::JSON_NAME_MAX) {
                $text .= $ch;
            }
        }
        return false;
    }

    /**
     * An object or an array at the position.
     *
     * In the writing pass, each member whose key is named, at a depth to 64,
     * with a non-empty value, has its value's token replaced.
     *
     * @param array{s: string, n: int, i: int, copied: int, out: string|null, names: list<string>} $j
     *   The parse's state.
     * @param int $depth
     *   Its depth, the outermost 0.
     *
     * @return bool
     *   TRUE when well formed.
     */
    private static function jsonContainer(array &$j, int $depth): bool
    {
        $open = $j['s'][$j['i']];
        $close = $open === '{' ? '}' : ']';
        if ($depth >= 512) {
            return false;
        }
        $j['i']++;
        self::jsonWs($j);
        if ($j['i'] < $j['n'] && $j['s'][$j['i']] === $close) {
            $j['i']++;
            return true;
        }
        for (;;) {
            $named = false;
            if ($open === '{') {
                $key = null;
                if (!self::jsonString($j, $key)) {
                    return false;
                }
                $named = $j['out'] !== null && $depth <= 64 && $key !== null && $key !== ''
                    && in_array(strtolower($key), $j['names'], true);
                self::jsonWs($j);
                if ($j['i'] >= $j['n'] || $j['s'][$j['i']] !== ':') {
                    return false;
                }
                $j['i']++;
                self::jsonWs($j);
            }
            $vs = $j['i'];
            $nonempty = false;
            if (!self::jsonValue($j, $depth + 1, $nonempty)) {
                return false;
            }
            if ($named && $nonempty) {
                $j['out'] = (string) $j['out'] . substr($j['s'], $j['copied'], $vs - $j['copied']) . '"' . self::PASSWORD_VALUE . '"';
                $j['copied'] = $j['i'];
            }
            self::jsonWs($j);
            if ($j['i'] < $j['n'] && $j['s'][$j['i']] === ',') {
                $j['i']++;
                self::jsonWs($j);
                continue;
            }
            if ($j['i'] < $j['n'] && $j['s'][$j['i']] === $close) {
                $j['i']++;
                return true;
            }
            return false;
        }
    }

    /**
     * A number at the position (RFC 8259 section 6).
     *
     * @param array{s: string, n: int, i: int, copied: int, out: string|null, names: list<string>} $j
     *   The parse's state.
     *
     * @return bool
     *   TRUE when well formed.
     */
    private static function jsonNumber(array &$j): bool
    {
        if (preg_match('/-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $j['s'], $m, 0, $j['i']) !== 1) {
            return false;
        }
        $j['i'] += strlen($m[0]);
        return true;
    }

    /**
     * Any value at the position.
     *
     * @param array{s: string, n: int, i: int, copied: int, out: string|null, names: list<string>} $j
     *   The parse's state.
     * @param int $depth
     *   Its depth.
     * @param bool $nonempty
     *   Set true for a value PHP's (string) cast leaves non-empty: a string
     *   with any character, a number, true.
     *
     * @return bool
     *   TRUE when well formed.
     */
    private static function jsonValue(array &$j, int $depth, bool &$nonempty): bool
    {
        $nonempty = false;
        if ($j['i'] >= $j['n']) {
            return false;
        }
        $c = $j['s'][$j['i']];
        if ($c === '{' || $c === '[') {
            return self::jsonContainer($j, $depth);
        }
        if ($c === '"') {
            $start = $j['i'];
            $ignored = null;
            if (!self::jsonString($j, $ignored)) {
                return false;
            }
            $nonempty = $j['i'] - $start > 2;
            return true;
        }
        foreach (['true' => true, 'false' => false, 'null' => false] as $word => $filled) {
            if (substr_compare($j['s'], $word, $j['i'], strlen($word)) === 0) {
                $j['i'] += strlen($word);
                $nonempty = $filled;
                return true;
            }
        }
        if ($c === '-' || ctype_digit($c)) {
            $nonempty = true;
            return self::jsonNumber($j);
        }
        return false;
    }

    /**
     * The first value of the named field (case folded).
     *
     * @param string $name
     *   The field's name.
     *
     * @return string|null
     *   Its first value, or null.
     */
    public function field(string $name): ?string
    {
        foreach ($this->fields as $f) {
            if (strcasecmp($f[0], $name) === 0) {
                return $f[1];
            }
        }
        return null;
    }

    /**
     * The value of every field of a name.
     *
     * @param string $name
     *   The field's name.
     *
     * @return list<string>
     *   The values, in order.
     */
    public function fieldsNamed(string $name): array
    {
        $values = [];
        foreach ($this->fields as $f) {
            if (strcasecmp($f[0], $name) === 0) {
                $values[] = $f[1];
            }
        }
        return $values;
    }

    /**
     * The visitor's request from PHP's request data.
     *
     * @param array<array-key, mixed> $server
     *   The $_SERVER array.
     * @param string $input
     *   The raw body (php://input).
     * @param array<string, mixed>|null $post
     *   The $_POST array, used only to rebuild a multipart body PHP has
     *   already parsed.
     * @param array<string, mixed>|null $files
     *   The $_FILES array, likewise.
     * @param int $maxBody
     *   A body over this is not kept (the request is then not asked).
     * @param string|null $visitor
     *   The visitor's address when the platform derives it (trusted proxies).
     *
     * @return self
     *   The request.
     */
    public static function fromGlobals(
        array $server,
        string $input,
        ?array $post,
        ?array $files,
        int $maxBody,
        ?string $visitor = null
    ): self {
        $method = is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET';
        $target = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $address = $visitor ?? (is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '');
        $version = is_string($server['SERVER_PROTOCOL'] ?? null) && $server['SERVER_PROTOCOL'] !== ''
            ? $server['SERVER_PROTOCOL'] : 'HTTP/1.1';

        $fields = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }
            if (strncmp($key, 'HTTP_', 5) === 0) {
                $name = substr($key, 5);
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                // The CGI variable, unless the server also passed the field
                // itself (nginx does): then the field, which also keeps its
                // place among the others.
                if (isset($server['HTTP_' . $key])) {
                    continue;
                }
                $name = $key;
            } else {
                continue;
            }
            if ($value === '' && ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH')) {
                continue;
            }
            $fields[] = [self::fieldName($name), $value];
        }

        $request = new self($method, $target, $fields, '', $address, $version);

        $type = $request->field('Content-Type') ?? '';
        if ($input === '' && stripos($type, 'multipart/form-data') === 0 && ($post !== null || $files !== null)) {
            $body = self::multipart($type, $post ?? [], $files ?? [], $maxBody);
            if ($body === null) {
                $request->oversize = true;
            } else {
                $request->body = $body;
            }
        } elseif (strlen($input) > $maxBody) {
            $request->oversize = true;
        } else {
            $request->body = $input;
        }
        return $request;
    }

    /**
     * A field's name from its CGI variable's: "X_SENUA_OTHER" as "X-Senua-Other".
     *
     * @param string $cgi
     *   The variable's name, without HTTP_.
     *
     * @return string
     *   The field's name.
     */
    private static function fieldName(string $cgi): string
    {
        return implode('-', array_map(
            static function (string $part): string {
                return ucfirst(strtolower($part));
            },
            explode('_', $cgi)
        ));
    }

    /**
     * A multipart body PHP has already parsed, rebuilt the same way every time.
     *
     * The request's own boundary, the fields in $_POST's order, then the files
     * in $_FILES' order with their contents.
     *
     * @param string $type
     *   The Content-Type, naming the boundary.
     * @param array<string, mixed> $post
     *   The $_POST array.
     * @param array<string, mixed> $files
     *   The $_FILES array.
     * @param int $maxBody
     *   The largest body kept.
     *
     * @return string|null
     *   The body, or null when it would be over $maxBody.
     */
    private static function multipart(string $type, array $post, array $files, int $maxBody): ?string
    {
        if (preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $type, $m) !== 1) {
            return null;
        }
        $boundary = $m[1] !== '' ? $m[1] : $m[2];
        $body = '';
        foreach (self::flatten($post) as $pair) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . self::quote($pair[0]) . "\"\r\n\r\n"
                . $pair[1] . "\r\n";
            if (strlen($body) > $maxBody) {
                return null;
            }
        }
        foreach (self::flattenFiles($files) as $file) {
            $size = is_file($file['tmp']) ? (int) filesize($file['tmp']) : 0;
            if (strlen($body) + $size > $maxBody) {
                return null;
            }
            $contents = $size > 0 ? (string) file_get_contents($file['tmp']) : '';
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . self::quote($file['name'])
                . '"; filename="' . self::quote($file['filename']) . "\"\r\n"
                . 'Content-Type: ' . ($file['type'] !== '' ? $file['type'] : 'application/octet-stream') . "\r\n\r\n"
                . $contents . "\r\n";
        }
        $body .= '--' . $boundary . "--\r\n";
        return strlen($body) > $maxBody ? null : $body;
    }

    /**
     * The HTML form encoding of a name in a multipart part.
     *
     * @param string $s
     *   The name.
     *
     * @return string
     *   The name, its quotes and line breaks percent-encoded.
     */
    private static function quote(string $s): string
    {
        return str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $s);
    }

    /**
     * Posted values as name and value pairs, nested arrays named with brackets.
     *
     * @param array<mixed> $values
     *   The values, as $_POST holds them.
     * @param string $prefix
     *   The enclosing name ('' at the top).
     *
     * @return list<array{0: string, 1: string}>
     *   The pairs, in order.
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                foreach (self::flatten($value, $name) as $pair) {
                    $out[] = $pair;
                }
            } elseif (is_scalar($value)) {
                $out[] = [$name, (string) $value];
            }
        }
        return $out;
    }

    /**
     * The $_FILES array, whose arrays are kept per attribute, one entry a file.
     *
     * @param array<mixed> $files
     *   The $_FILES array.
     *
     * @return list<array{name: string, filename: string, type: string, tmp: string}>
     *   The files.
     */
    private static function flattenFiles(array $files): array
    {
        $out = [];
        foreach ($files as $field => $entry) {
            if (!is_array($entry) || !isset($entry['name'], $entry['tmp_name'])) {
                continue;
            }
            foreach (self::fileLeaves((string) $field, $entry['name'], $entry['type'] ?? '', $entry['tmp_name']) as $leaf) {
                $out[] = $leaf;
            }
        }
        return $out;
    }

    /**
     * One field's files, nested arrays named with brackets.
     *
     * @param string $field
     *   The field's name.
     * @param mixed $name
     *   The file name, or an array of them.
     * @param mixed $type
     *   The type, or an array of them.
     * @param mixed $tmp
     *   The uploaded file's path, or an array of them.
     *
     * @return list<array{name: string, filename: string, type: string, tmp: string}>
     *   The files.
     */
    private static function fileLeaves(string $field, $name, $type, $tmp): array
    {
        if (!is_array($name)) {
            if (!is_string($tmp) || $tmp === '') {
                return [];
            }
            return [[
                'name' => $field,
                'filename' => is_string($name) ? $name : '',
                'type' => is_string($type) ? $type : '',
                'tmp' => $tmp,
            ]];
        }
        $out = [];
        foreach ($name as $key => $sub) {
            $subType = is_array($type) ? ($type[$key] ?? '') : '';
            $subTmp = is_array($tmp) ? ($tmp[$key] ?? '') : '';
            foreach (self::fileLeaves($field . '[' . $key . ']', $sub, $subType, $subTmp) as $leaf) {
                $out[] = $leaf;
            }
        }
        return $out;
    }
}
