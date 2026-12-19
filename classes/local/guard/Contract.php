<?php

/**
 * The Senua Guard verdict API, version 1: the rules every PHP client shares.
 *
 * CONTRACT.md.
 *
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Which visitor fields are forwarded, how an answer is read, what is valid.
 *
 * What a valid configuration is, too. The same rules as the C core
 * (senua-cyber-c), held to its test cases. No decision is made here: a client
 * reads an answer's first word, a BLOCK's reason word ("spam", Reading::HOLD;
 * any other word kept on the row) and its id, and nothing else.
 */
final class Contract
{
    public const API_VERSION = 1;
    public const ROUTE_PREFIX = '/__senua/verdict/';

    /**
     * Version 1's declare route: an admin's mark on a judged post.
     *
     * The post's request again (CONTRACT.md).
     */
    public const DECLARE_PREFIX = '/__senua/declare/';

    public const SITE_MAX = 63;
    public const KEY_MAX = 256;

    /**
     * Senua Guard's API: the address a client asks when none is set.
     *
     * So a customer enters only the key.
     */
    public const DEFAULT_API = 'https://api.senuaguard.au';

    /**
     * Where a site publishes the one-time token that proves it owns its domain.
     *
     * The Senua Guard portal fetches
     * https://<domain>/.well-known/senua-guard/<token> once and expects 200 with
     * the token as the first line.
     */
    public const PROOF_PREFIX = '/.well-known/senua-guard/';

    /**
     * Whether a domain proof token is as the portal gives it: 32 hex digits.
     *
     * @param string $token
     *   The token.
     *
     * @return bool
     *   TRUE when it is.
     */
    public static function proofOk(string $token): bool
    {
        return preg_match('/^[0-9a-fA-F]{32}$/', $token) === 1;
    }

    /**
     * What a client answers a request for the domain proof.
     *
     * @param string $method
     *   The request's method.
     * @param string $path
     *   The target's path, no query.
     * @param string $token
     *   The domain proof token the owner set ('' for none).
     *
     * @return int|null
     *   200, with the token alone as a text/plain body, for a GET or HEAD of the
     *   token's own path; 404 for anything else under PROOF_PREFIX while a token
     *   is set; null for every other request, and for every request while none
     *   is set (the platform answers as it would without the client).
     */
    public static function proofStatus(string $method, string $path, string $token): ?int
    {
        if (!self::proofOk($token) || strncmp($path, self::PROOF_PREFIX, strlen(self::PROOF_PREFIX)) !== 0) {
            return null;
        }
        $m = strtoupper($method);
        return ($m === 'GET' || $m === 'HEAD') && $path === self::PROOF_PREFIX . $token ? 200 : 404;
    }

    private const REMOVED = [
        'connection', 'keep-alive', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade',
        'host', 'content-length', 'expect', 'cookie', 'authorization', 'proxy-authorization',
        // The request and trace ids a site's own infrastructure adds, a new
        // value on every request.
        'x-amzn-trace-id', 'x-amz-cf-id', 'cf-ray', 'x-request-id', 'x-correlation-id', 'request-id', 'traceparent',
        'tracestate', 'x-cloud-trace-context', 'b3', 'x-b3-traceid', 'x-b3-spanid', 'x-b3-parentspanid', 'x-b3-sampled',
        'x-vercel-id', 'fly-request-id',
        // The fields that carry a visitor's address, by name (a proxy's record
        // of the client and each platform's client-address field), whatever
        // their value: the address is the visitor's identity and travels as
        // X-Senua-Visitor, and the field's value (the address as its writer
        // spells it, the hops before it, a port) can be new on every request.
        // The JavaScript core's ADDRESS_FIELDS, the same names in the same
        // order.
        'x-forwarded-for', 'forwarded', 'x-real-ip', 'true-client-ip', 'cf-connecting-ip', 'cf-connecting-ipv6',
        'fastly-client-ip', 'x-client-ip', 'x-cluster-client-ip', 'cloudfront-viewer-address', 'oxygen-buyer-ip',
        'x-vercel-forwarded-for', 'x-nf-client-connection-ip', 'fly-client-ip', 'x-azure-clientip', 'x-appengine-user-ip',
    ];

    private const UINT64_MAX = '18446744073709551615';

    /**
     * A BLOCK's reason word for the instance's spam reading.
     *
     * `BLOCK spam id=<n>` (CONTRACT.md "The answer"): read as Reading::HOLD,
     * the post held in the platform's own spam or moderation queue. Case
     * sensitive, as every word.
     */
    public const REASON_SPAM = 'spam';

    /**
     * The field that carries a post's message on a version 1 request.
     *
     * CONTRACT.md, "The message".
     */
    public const TEXT_FIELD = 'X-Senua-Text';

    /**
     * The longest X-Senua-Text field line a client writes: 8 KiB.
     *
     * Its name, value and line end together. The verdict servers judge a route
     * request of at most the contract's largest body (1 MiB) and 64 KiB for its
     * fields; 8 KiB is an eighth of that share, so a request that fits without
     * the message fits with it, and it is the longest field line the common
     * HTTP servers and proxies take by default (nginx's 8 KiB buffer).
     */
    public const TEXT_LINE_MAX = 8192;

    /**
     * The bytes form encoding keeps as they are.
     *
     * A-Z, a-z, 0-9, "-", ".", "_" and "~" (the space becomes "+").
     */
    private const TEXT_KEPT = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

    /**
     * X-Senua-Text's value for a post's message.
     *
     * The message's bytes (UTF-8, as the platform holds it) form-urlencoded,
     * A-Z a-z 0-9 - . _ ~ as they are, the space as "+", and every other byte
     * as "%" and two upper-case hex digits, so no CR, LF or other control byte
     * is ever written raw. A message whose field line would be longer than
     * TEXT_LINE_MAX is cut first, at the start of a UTF-8 character, to the
     * longest part whose line fits.
     *
     * @param string $text
     *   The message.
     *
     * @return string
     *   The value; an empty message gives an empty value (no field is sent).
     */
    public static function textValue(string $text): string
    {
        $max = self::TEXT_LINE_MAX - strlen(self::TEXT_FIELD . ": \r\n");
        $n = strlen($text);
        $cut = 0;
        $len = 0;
        // Each byte is written as one character (kept, or the space's "+") or
        // three ("%XX"); at most $max bytes fit.
        while ($cut < $n && $cut < $max) {
            $c = $text[$cut];
            $w = ($c === ' ' || strspn($c, self::TEXT_KEPT) === 1) ? 1 : 3;
            if ($len + $w > $max) {
                break;
            }
            $len += $w;
            $cut++;
        }
        if ($cut < $n) {
            // Never inside a character: back over its continuation bytes
            // (10xxxxxx), at most the three UTF-8 allows.
            for ($k = 0; $k < 3 && $cut > 0 && (ord($text[$cut]) & 0xc0) === 0x80; $k++) {
                $cut--;
            }
        }
        // Rawurlencode keeps exactly TEXT_KEPT and writes upper-case hex; "%20"
        // is only ever the space's escape.
        return str_replace('%20', '+', rawurlencode(substr($text, 0, $cut)));
    }

    /**
     * Whether a visitor field is not forwarded.
     *
     * Hop-by-hop fields and every field the visitor's Connection fields name,
     * Host, Content-Length, Expect, the credentials, the request and trace ids
     * of the site's own infrastructure, every field named for the visitor's
     * address (X-Forwarded-For, Forwarded, X-Real-IP and the platforms'
     * client-address fields, whatever their value), and every X-Senua-* field.
     *
     * @param string $name
     *   The field's name.
     * @param list<string> $connection
     *   The value of each Connection field the visitor sent.
     *
     * @return bool
     *   TRUE when the field is not forwarded.
     */
    public static function fieldRemoved(string $name, array $connection): bool
    {
        if ($name === '') {
            return true;
        }
        $lower = strtolower($name);
        if (in_array($lower, self::REMOVED, true)) {
            return true;
        }
        if (strncmp($lower, 'x-senua-', 8) === 0) {
            return true;
        }
        foreach ($connection as $value) {
            foreach (explode(',', $value) as $element) {
                if (strtolower(trim($element, " \t")) === $lower) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The request as version 1 sends it, for the platform to keep.
     *
     * Kept with its review log's row and sent again with the admin's mark
     * (Client::declareApi). The declare built from it is byte for byte the
     * verdict request built from the visitor's (but its route and mark).
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     *
     * @return array{
     *   v: int, method: string, target: string, version: string,
     *   fields: list<array{0: string, 1: string}>,
     *   body_text: string, visitor: string, text?: string
     * }|null
     *   The method, the target, the version, the visitor's Host and the fields
     *   version 1 forwards (no cookie, credential, removed address field, field
     *   carrying the visitor's address or X-Senua-* field; the fields a
     *   Connection field names left out), the body as the request holds it
     *   (the platform replaces password values before it is asked) as text,
     *   the visitor's address and the message. NULL when any of them is not
     *   already safe to store (Sanitize::clean: a byte that is not UTF-8, a
     *   control character, so a file's upload too): nothing is kept, and the
     *   mark stays on the site, since a record sanitized would send back a
     *   request other than the one judged.
     */
    public static function kept(VisitorRequest $r): ?array
    {
        $connection = $r->fieldsNamed('Connection');
        $fields = [];
        $host = false;
        foreach ($r->fields as $f) {
            if (strpbrk($f[0], "\r\n\0") !== false || strpbrk($f[1], "\r\n\0") !== false) {
                continue;
            }
            if (!$host && strcasecmp($f[0], 'Host') === 0) {
                $fields[] = [$f[0], $f[1]];
                $host = true;
                continue;
            }
            if (self::fieldRemoved($f[0], $connection) || $r->carriesVisitor($f[1])) {
                continue;
            }
            $fields[] = [$f[0], $f[1]];
        }
        $kept = [
            'v' => 1,
            'method' => $r->method,
            'target' => $r->target,
            'version' => $r->version,
            'fields' => $fields,
            'body_text' => $r->body,
            'visitor' => $r->visitor,
        ];
        if ($r->text !== null && $r->text !== '') {
            $kept['text'] = $r->text;
        }
        $texts = [$r->method, $r->target, $r->version, $r->body, $r->visitor, $r->text ?? ''];
        foreach ($fields as $f) {
            $texts[] = $f[0];
            $texts[] = $f[1];
        }
        foreach ($texts as $t) {
            if (!Sanitize::clean($t)) {
                return null;
            }
        }
        return self::keptOk($kept) ? $kept : null;
    }

    /**
     * Whether a record read back from the platform is one kept() makes.
     *
     * Extra keys are allowed (a platform keeps its held post's record beside
     * it): every part there, of its type, no line break or NUL in the method,
     * the target, a field's name or value, the visitor or the version, and the
     * body as text that is safe to store (body_text, kept since 0.3.14), or in
     * base64 (body, kept by 0.3.0 to 0.3.13).
     *
     * @param mixed $kept
     *   The record.
     *
     * @return bool
     *   TRUE when it is.
     */
    public static function keptOk($kept): bool
    {
        if (!is_array($kept) || ($kept['v'] ?? null) !== 1) {
            return false;
        }
        foreach (['method', 'target', 'version', 'visitor'] as $k) {
            $s = $kept[$k] ?? null;
            if (!is_string($s) || strpbrk($s, "\r\n\0") !== false) {
                return false;
            }
        }
        $method = $kept['method'];
        if (!is_string($method) || preg_match('/^[A-Z]{1,16}$/', $method) !== 1) {
            return false;
        }
        if (array_key_exists('body_text', $kept)) {
            if (!is_string($kept['body_text']) || !Sanitize::clean($kept['body_text'])) {
                return false;
            }
        } else {
            $body = $kept['body'] ?? null;
            if (!is_string($body) || strpbrk($body, "\r\n\0") !== false || base64_decode($body, true) === false) {
                return false;
            }
        }
        if (isset($kept['text']) && !is_string($kept['text'])) {
            return false;
        }
        $fields = $kept['fields'] ?? null;
        if (!is_array($fields) || !array_is_list($fields)) {
            return false;
        }
        foreach ($fields as $f) {
            if (!is_array($f) || count($f) !== 2) {
                return false;
            }
            $name = $f[0] ?? null;
            $value = $f[1] ?? null;
            if (!is_string($name) || !is_string($value)) {
                return false;
            }
            if (strpbrk($name, "\r\n\0") !== false || strpbrk($value, "\r\n\0") !== false) {
                return false;
            }
        }
        return true;
    }

    /**
     * The visitor request a kept record holds (keptOk first).
     *
     * @param array<mixed> $kept
     *   The record.
     *
     * @return VisitorRequest
     *   The request, its message set as the platform had set it.
     */
    public static function fromKept(array $kept): VisitorRequest
    {
        if (!self::keptOk($kept)) {
            throw new \InvalidArgumentException('kept: not a request as Contract::kept makes it');
        }
        /** @var list<array{0: string, 1: string}> $fields */
        $fields = $kept['fields'];
        $b64 = $kept['body'] ?? '';
        $body = isset($kept['body_text']) && is_string($kept['body_text'])
            ? $kept['body_text']
            : (string) base64_decode(is_string($b64) ? $b64 : '', true);
        /** @var array{method: string, target: string, version: string, visitor: string, text?: string} $kept */
        $r = new VisitorRequest(
            $kept['method'],
            $kept['target'],
            $fields,
            $body,
            $kept['visitor'],
            $kept['version']
        );
        $r->text = isset($kept['text']) && $kept['text'] !== '' ? $kept['text'] : null;
        return $r;
    }

    /**
     * Reads an answer.
     *
     * @param int $status
     *   The answer's status code.
     * @param string|null $line
     *   The X-Senua-Verdict value, null when the field was absent.
     *
     * @return Answer
     *   The answer's reading, its id and reason.
     */
    public static function readAnswer(int $status, ?string $line): Answer
    {
        $tokens = [];
        $word = 0;
        if ($line !== null) {
            $line = trim($line, " \t");
            if ($line !== '' && preg_match('/^[\x20-\x7e]*$/', $line) === 1) {
                $tokens = preg_split('/ +/', $line, -1, PREG_SPLIT_NO_EMPTY);
                if ($tokens === false) {
                    $tokens = [];
                }
                if (isset($tokens[0])) {
                    $word = $tokens[0] === 'ALLOW' ? 1 : ($tokens[0] === 'BLOCK' ? 2 : 0);
                }
            }
        }

        if ($status === 200 || ($status === 403 && $word === 2)) {
            if ($word === 0) {
                return new Answer(Reading::UNJUDGED_ANSWER);
            }
            $reading = $word === 2 ? Reading::BLOCK : Reading::ALLOW;
            if ($word === 1 && isset($tokens[1]) && ($tokens[1] === 'failopen' || $tokens[1] === 'abstain')) {
                $reading = Reading::ALLOW_FAILOPEN;
            }
            // A BLOCK's reason is the word after it: "spam" is held, never
            // refused; any other reason stays a BLOCK.
            if ($word === 2 && isset($tokens[1]) && $tokens[1] === self::REASON_SPAM) {
                $reading = Reading::HOLD;
            }
            $reason = $word === 2 && isset($tokens[1]) && preg_match('/^[a-z0-9-]{1,63}$/', $tokens[1]) === 1
                ? $tokens[1] : null;
            $answer = new Answer($reading);
            $answer->reason = $reason;
            $count = count($tokens);
            for ($i = 1; $i < $count; $i++) {
                $id = self::readId($tokens[$i]);
                if ($id !== null) {
                    $answer->id = $id;
                    return $answer;
                }
            }
            return $answer;
        }
        if ($status === 401 || $status === 403) {
            return new Answer(Reading::UNJUDGED_KEY);
        }
        if ($status === 429) {
            return new Answer(Reading::UNJUDGED_RATE);
        }
        return new Answer(Reading::UNJUDGED_STATUS);
    }

    /**
     * An answer's id word.
     *
     * @param string $token
     *   A word of the answer.
     *
     * @return string|null
     *   For "id=<1..20 digits>" that fits 64 bits unsigned, the digits; else
     *   null.
     */
    private static function readId(string $token): ?string
    {
        if (preg_match('/^id=([0-9]{1,20})$/', $token, $m) !== 1) {
            return null;
        }
        $digits = ltrim($m[1], '0');
        if ($digits === '') {
            $digits = '0';
        }
        if (strlen($digits) > 20 || (strlen($digits) === 20 && strcmp($digits, self::UINT64_MAX) > 0)) {
            return null;
        }
        return $m[1];
    }

    /**
     * Whether a site label is 1 to 63 bytes of a-z, 0-9 and "-".
     *
     * @param string $s
     *   The label.
     *
     * @return bool
     *   TRUE when it is.
     */
    public static function siteOk(string $s): bool
    {
        return preg_match('/^[a-z0-9-]{1,63}$/', $s) === 1;
    }

    /**
     * The site label a client uses when none is set.
     *
     * From the site's own host name (as the platform names its address, never
     * a visitor's Host): the port dropped (an IPv6 address keeps what is inside
     * its brackets), lower-cased, each byte that is not a-z, 0-9 or "-" made
     * "-", at most 63 bytes with "-" trimmed from both ends; "site" when nothing
     * is left. "www.Example.com:8443" gives "www-example-com".
     *
     * @param string $host
     *   The site's own host name.
     *
     * @return string
     *   The label.
     */
    public static function siteFromHost(string $host): string
    {
        $h = trim($host);
        if ($h !== '' && $h[0] === '[') {
            $end = strpos($h, ']');
            $h = $end === false ? substr($h, 1) : substr($h, 1, $end - 1);
        } elseif (substr_count($h, ':') === 1) {
            $h = substr($h, 0, (int) strpos($h, ':'));
        }
        $label = (string) preg_replace('/[^a-z0-9-]/', '-', strtolower($h));
        $label = trim(substr(trim($label, '-'), 0, self::SITE_MAX), '-');
        return $label === '' ? 'site' : $label;
    }

    /**
     * Whether a key is usable: 1 to 256 visible ASCII bytes, no space.
     *
     * @param string $s
     *   The key.
     *
     * @return bool
     *   TRUE when it is.
     */
    public static function keyOk(string $s): bool
    {
        return preg_match('/^[\x21-\x7e]{1,256}$/', $s) === 1;
    }

    /**
     * An API URL, read.
     *
     * @param string $url
     *   The URL.
     *
     * @return array{0: int, 1: string}|null
     *   "https://host[:port][/]" gives [1, "host[:port]"]; "http://" to a
     *   loopback host (127.0.0.0/8 or localhost, for tests) gives [2, ...];
     *   anything else gives null.
     */
    public static function urlOk(string $url): ?array
    {
        if (strncasecmp($url, 'https://', 8) === 0) {
            $kind = 1;
            $rest = substr($url, 8);
        } elseif (strncasecmp($url, 'http://', 7) === 0) {
            $kind = 2;
            $rest = substr($url, 7);
        } else {
            return null;
        }
        if ($rest !== '' && substr($rest, -1) === '/') {
            $rest = substr($rest, 0, -1);
        }
        if (preg_match('/^([A-Za-z0-9.-]+)(?::([0-9]{1,5}))?$/', $rest, $m) !== 1) {
            return null;
        }
        if (isset($m[2])) {
            $port = (int) $m[2];
            if ($port < 1 || $port > 65535) {
                return null;
            }
        }
        if ($kind === 2 && !self::loopback($m[1])) {
            return null;
        }
        return [$kind, $rest];
    }

    /**
     * Whether a host is a loopback one: 127.0.0.0/8 or localhost.
     *
     * @param string $host
     *   The host.
     *
     * @return bool
     *   TRUE when it is.
     */
    private static function loopback(string $host): bool
    {
        if (strtolower($host) === 'localhost') {
            return true;
        }
        return preg_match('/^127\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$/', $host) === 1;
    }

    /**
     * A mode, read.
     *
     * @param string $s
     *   The mode as set.
     *
     * @return string|null
     *   "off", "monitor" or "enforce" (case folded), or null.
     */
    public static function modeParse(string $s): ?string
    {
        $lower = strtolower($s);
        return in_array($lower, [Mode::OFF, Mode::MONITOR, Mode::ENFORCE], true) ? $lower : null;
    }

    /**
     * Parses the answer head at the start of a buffer.
     *
     * Every line ends in CR LF.
     *
     * @param string $buf
     *   The bytes read so far.
     * @param Head|null $out
     *   Set to the head when it is complete.
     *
     * @return int
     *   1 complete ($out set), 0 while more bytes are needed, -1 malformed (a
     *   bad status line, a field line without a colon, two Content-Length
     *   values that differ, a Content-Length that is not a number).
     */
    public static function parseHead(string $buf, ?Head &$out): int
    {
        $out = null;
        $end = strpos($buf, "\r\n\r\n");
        if ($end === false) {
            return 0;
        }
        $lines = explode("\r\n", substr($buf, 0, $end));
        $statusLine = (string) array_shift($lines);
        if (preg_match('/^HTTP\/1\.([01]) ([0-9]{3})(?: .*)?$/s', $statusLine, $m) !== 1) {
            return -1;
        }
        $status = (int) $m[2];
        if ($status < 100) {
            return -1;
        }
        $head = new Head($status, $end + 4);
        $head->close = $m[1] === '0';
        $haveLength = false;
        foreach ($lines as $line) {
            if (preg_match('/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+):(.*)$/s', $line, $f) !== 1) {
                return -1;
            }
            $name = strtolower($f[1]);
            $value = trim($f[2], " \t");
            if ($name === 'x-senua-verdict') {
                if ($head->verdict === null) {
                    $head->verdict = $value;
                }
            } elseif ($name === 'x-senua-positions') {
                if ($head->positions === null) {
                    $head->positions = $value;
                }
            } elseif ($name === 'x-senua-declared') {
                if ($head->declared === null) {
                    $head->declared = $value;
                }
            } elseif ($name === 'content-length') {
                if (preg_match('/^[0-9]{1,18}$/', $value) !== 1) {
                    return -1;
                }
                $length = (int) $value;
                if ($haveLength && $length !== $head->contentLength) {
                    return -1;
                }
                $haveLength = true;
                $head->contentLength = $length;
            } elseif ($name === 'transfer-encoding') {
                $head->chunked = true;
            } elseif ($name === 'connection') {
                foreach (explode(',', $value) as $element) {
                    if (strtolower(trim($element, " \t")) === 'close') {
                        $head->close = true;
                    }
                }
            }
        }
        $out = $head;
        return 1;
    }
}
