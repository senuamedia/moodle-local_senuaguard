<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * A post's fields as the form lock reads them, and as the site's own review log keeps them (never a password's or a
 * card's value: the log stays on the site, and no personal information is sent from it).
 */
final class Fields
{
    /** The values the review log never keeps, by field name, at any depth: the common password names. */
    public const SENSITIVE = ['pwd', 'pass', 'pass1', 'pass2', 'password', 'password1', 'password2', 'passwd', 'current_pass',
        'post_password', 'secretkey'];

    /** What replaces a value not kept. */
    public const NOT_KEPT = '[not kept]';

    /**
     * The posted token: the header, else the field, else the cookie.
     *
     * @param array<int|string, mixed> $fields
     */
    public static function postedToken(string $header, array $fields, string $cookie): string
    {
        if ($header !== '') {
            return trim($header);
        }

        $f = $fields[Token::FIELD] ?? '';

        if (\is_string($f) && $f !== '') {
            return trim($f);
        }

        return trim($cookie);
    }

    /**
     * Whether the trap field came back filled: as a field, inside a field holding the whole form serialized (a form
     * plugin's own post), or as the cookie's "trap" when no other token was sent.
     *
     * @param array<int|string, mixed> $fields
     */
    public static function honeypotFilled(array $fields, string $honeypot, string $cookie, string $header): bool
    {
        foreach ($fields as $k => $v) {
            if ($k === $honeypot) {
                return !\is_string($v) || trim($v) !== '';
            }

            if (\is_string($v) && str_contains($v, Token::FIELD . '=')) {
                $inner = [];
                parse_str($v, $inner);
                $iv = $inner[$honeypot] ?? null;

                if ($iv !== null && (!\is_string($iv) || trim($iv) !== '')) {
                    return true;
                }
            }
        }

        return $cookie === 'trap' && $header === '' && empty($fields[Token::FIELD]);
    }

    /**
     * The fields the review log keeps: every field but the gate's own and the platform's named in $drop, without the
     * values of password fields and of every field the page declared, at any depth; a field holding a whole form
     * serialized is unpacked and cleaned the same way.
     *
     * @param array<int|string, mixed> $post
     * @param list<string> $sensitive
     * @param list<string> $drop
     * @return array<int|string, mixed>
     */
    public static function clean(array $post, string $honeypot, array $sensitive = self::SENSITIVE, array $drop = []): array
    {
        $declared = $post[Token::SENSITIVE] ?? null;

        if (\is_string($declared)) {
            $named = array_filter(explode(',', $declared), static fn (string $s): bool => $s !== '');
            $sensitive = array_merge($sensitive, array_values($named));
        }

        unset($post[Token::FIELD], $post[Token::SENSITIVE], $post[$honeypot]);

        foreach ($drop as $d) {
            unset($post[$d]);
        }

        foreach ($post as $k => $v) {
            if (\is_string($v) && str_contains($v, Token::FIELD . '=')) {
                $inner = [];
                parse_str($v, $inner);
                $post[$k] = self::clean($inner, $honeypot, $sensitive, $drop);
            }
        }

        return self::without($post, $sensitive);
    }

    /**
     * @param array<int|string, mixed> $fields
     * @param list<string> $names
     * @return array<int|string, mixed>
     */
    private static function without(array $fields, array $names): array
    {
        foreach ($fields as $k => $v) {
            if (\in_array((string) $k, $names, true)) {
                $fields[$k] = self::NOT_KEPT;
            } elseif (\is_array($v)) {
                $fields[$k] = self::without($v, $names);
            }
        }

        return $fields;
    }
}
