<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * What a platform stores of a visitor's post, made safe to store.
 *
 * A post's text is kept as the visitor typed it, since the review log is the
 * administrator's record of what was posted (a spam link, an attack's
 * payload) and is escaped wherever it is shown. What is removed is what no
 * text needs: bytes that are not UTF-8, and control characters but tab, line
 * feed and carriage return. No extension is needed (mbstring is not).
 */
final class Sanitize
{
    /**
     * One well-formed UTF-8 character.
     *
     * RFC 3629: no overlong form, no surrogate, nothing past U+10FFFF.
     */
    private const CHARACTER = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]'
        . '|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}'
        . '|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    /**
     * A text made safe to store.
     *
     * @param string $s
     *   The text.
     *
     * @return string
     *   The text without bytes that are not UTF-8 and without control
     *   characters but tab, line feed and carriage return; every other
     *   character kept as it was.
     */
    public static function text(string $s): string
    {
        if (preg_match('//u', $s) !== 1) {
            $s = (string) preg_replace('/(?:' . self::CHARACTER . ')(*SKIP)(*FAIL)|./s', '', $s);
        }
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    }

    /**
     * Whether a text is already safe to store.
     *
     * @param string $s
     *   The text.
     *
     * @return bool
     *   TRUE when text() leaves it as it is.
     */
    public static function clean(string $s): bool
    {
        return self::text($s) === $s;
    }

    /**
     * Posted fields made safe to store.
     *
     * @param array<int|string, mixed> $fields
     *   The fields, at any depth (a form's "a[b]" field is nested).
     *
     * @return array<int|string, mixed>
     *   Every name and string value through text(); numbers, booleans and
     *   null as they are; anything else left out.
     */
    public static function tree(array $fields): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            $key = is_int($k) ? $k : self::text($k);
            if (is_array($v)) {
                $out[$key] = self::tree($v);
            } elseif (is_string($v)) {
                $out[$key] = self::text($v);
            } elseif (is_int($v) || is_float($v) || is_bool($v) || $v === null) {
                $out[$key] = $v;
            }
        }
        return $out;
    }

    /**
     * A JSON body's fields, made safe to store.
     *
     * @param string $body
     *   The body.
     *
     * @return array<int|string, mixed>
     *   The object or array it holds through tree(); none for anything else.
     */
    public static function json(string $body): array
    {
        $decoded = json_decode($body, true);
        return is_array($decoded) ? self::tree($decoded) : [];
    }
}
