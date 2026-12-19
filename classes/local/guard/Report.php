<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The shared dashboard's contract (senua-cyber-js dashboard/README.md).
 *
 * The list's filters and the report's range and periods, read the same way in
 * every client. The platform turns them into its own queries.
 */
final class Report
{
    public const VERDICTS = ['pending', 'allow', 'block', 'pass', 'hold'];
    public const MARKS = ['none', 'allowed', 'spam'];
    public const UNITS = ['day', 'week', 'month'];

    /**
     * A row's text value: a string as it is, a number as its digits, else ''.
     *
     * @param mixed $v
     *   The value.
     *
     * @return string
     *   Its text.
     */
    private static function str(mixed $v): string
    {
        return \is_string($v) ? $v : (\is_int($v) || \is_float($v) ? (string) $v : '');
    }

    /**
     * A row's whole number: an integer, or a numeric string's value, else 0.
     *
     * @param mixed $v
     *   The value.
     *
     * @return int
     *   Its number.
     */
    private static function int(mixed $v): int
    {
        return \is_int($v) ? $v : (\is_string($v) && is_numeric($v) ? (int) $v : 0);
    }

    /**
     * Whether a value is a UTC time in the log's form, "YYYY-MM-DD HH:MM:SS".
     *
     * @param mixed $t
     *   The value.
     *
     * @return bool
     *   TRUE for a time in that form.
     */
    public static function isTime(mixed $t): bool
    {
        return \is_string($t) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $t) === 1;
    }

    /**
     * The list's filters: each absent or out of its list filters nothing.
     *
     * @param array<string, mixed> $p
     *   The request's parameters.
     *
     * @return array{verdict: ?string, mark: ?string, from: ?string, to: ?string, visitor: ?string, visitor_prefix: bool,
     *   target: ?string, conf_min: ?float, conf_max: ?float, page: int,
     *   per: int}
     *   The filters.
     */
    public static function filters(array $p): array
    {
        $s = static fn (string $k): string => isset($p[$k]) && \is_scalar($p[$k]) ? trim((string) $p[$k]) : '';
        $visitor = mb_substr($s('visitor'), 0, 64);
        $prefix = $visitor !== '' && preg_match('/[.:*]$/', $visitor) === 1;
        $target = mb_substr($s('target'), 0, 255);
        $lo = is_numeric($s('conf_min')) ? max(0.0, min(1.0, (float) $s('conf_min'))) : 0.0;
        $hi = is_numeric($s('conf_max')) ? max(0.0, min(1.0, (float) $s('conf_max'))) : 1.0;
        $narrowed = $lo > 0.0 || $hi < 1.0;

        return [
            'verdict' => \in_array($s('verdict'), self::VERDICTS, true) ? $s('verdict') : null,
            'mark' => \in_array($s('mark'), self::MARKS, true) ? $s('mark') : null,
            'from' => self::isTime($s('from')) ? $s('from') : null,
            'to' => self::isTime($s('to')) ? $s('to') : null,
            'visitor' => $visitor === '' ? null : ($prefix ? rtrim($visitor, '*') : $visitor),
            'visitor_prefix' => $prefix,
            'target' => $target === '' ? null : $target,
            'conf_min' => $narrowed ? $lo : null,
            'conf_max' => $narrowed ? $hi : null,
            'page' => is_numeric($s('page')) ? max(1, (int) $s('page')) : 1,
            'per' => is_numeric($s('per')) ? max(1, min(200, (int) $s('per'))) : 25,
        ];
    }

    /**
     * The report's range.
     *
     * The unit, UTC from and to (the last 30 days by default), the viewer's
     * offset in minutes (-900 to 900) and the lists' length (1 to 100).
     *
     * @param array<string, mixed> $p
     *   The request's parameters.
     * @param int $now
     *   The time now, Unix seconds.
     *
     * @return array{unit: string, from: string, to: string, offset: int, top: int}
     *   The range.
     */
    public static function range(array $p, int $now): array
    {
        $unit = $p['unit'] ?? 'day';

        return [
            'unit' => \is_string($unit) && \in_array($unit, self::UNITS, true) ? $unit : 'day',
            'from' => isset($p['from']) && self::isTime($p['from']) ? self::str($p['from']) : gmdate('Y-m-d H:i:s', $now - 30 * 86400),
            'to' => isset($p['to']) && self::isTime($p['to']) ? self::str($p['to']) : gmdate('Y-m-d H:i:s', $now + 60),
            'offset' => isset($p['offset']) && is_numeric($p['offset']) ? max(-900, min(900, (int) $p['offset'])) : 0,
            'top' => isset($p['top']) && is_numeric($p['top']) ? max(1, min(100, (int) $p['top'])) : 10,
        ];
    }

    /**
     * The first day of the period a UTC time falls in, at the viewer's clock.
     *
     * @param string $gmt
     *   The UTC time.
     * @param string $unit
     *   The period: day, week or month.
     * @param int $offset
     *   The viewer's clock, in minutes ahead of UTC.
     *
     * @return string
     *   The period's first day, "YYYY-MM-DD".
     */
    public static function period(string $gmt, string $unit, int $offset): string
    {
        $t = (int) strtotime($gmt . ' UTC') + $offset * 60;

        if ($unit === 'week') {
            $t -= ((int) gmdate('N', $t) - 1) * 86400;
        }

        return gmdate($unit === 'month' ? 'Y-m-01' : 'Y-m-d', $t);
    }

    /**
     * The periods, surfaces, reasons and marks of a range.
     *
     * From the log's rows (created_gmt, verdict, mark, surface) and the refusal
     * counts (hour_gmt, reason, surface, n): the report's body but its two top
     * lists, which each platform reads with its own query.
     *
     * @param iterable<array<string, mixed>> $rows
     *   The log's rows in the range.
     * @param iterable<array<string, mixed>> $refusals
     *   The refusal counts in the range.
     * @param string $unit
     *   The period: day, week or month.
     * @param int $offset
     *   The viewer's clock, in minutes ahead of UTC.
     *
     * @return array{periods: list<array<string, int|string>>, surfaces: list<array<string, int|string>>,
     *   reasons: list<array{name: string, n: int}>,
     *   marks: list<array{name: string, n: int}>}
     *   The report's body.
     */
    public static function body(iterable $rows, iterable $refusals, string $unit, int $offset): array
    {
        $periods = [];
        $surfaces = [];
        $marks = [];
        $reasons = [];

        foreach ($rows as $r) {
            $k = self::period(self::str($r['created_gmt'] ?? ''), $unit, $offset);
            $v = self::str($r['verdict'] ?? '');
            $m = self::str($r['mark'] ?? '');
            $s = self::str($r['surface'] ?? '');
            $periods[$k] ??= [
                'start' => $k,
                'allow' => 0,
                'block' => 0,
                'pass' => 0,
                'pending' => 0,
                'hold' => 0,
                'refused' => 0
            ];
            $periods[$k][$v] = (int) ($periods[$k][$v] ?? 0) + 1;
            $marks[$m] = ($marks[$m] ?? 0) + 1;
            $surfaces[$s] ??= ['name' => $s, 'landed' => 0, 'refused' => 0];
            $surfaces[$s]['landed'] = (int) $surfaces[$s]['landed'] + 1;
        }

        foreach ($refusals as $r) {
            $k = self::period(self::str($r['hour_gmt'] ?? ''), $unit, $offset);
            $n = self::int($r['n'] ?? 0);
            $w = self::str($r['reason'] ?? '');
            $s = self::str($r['surface'] ?? '');
            $periods[$k] ??= [
                'start' => $k,
                'allow' => 0,
                'block' => 0,
                'pass' => 0,
                'pending' => 0,
                'hold' => 0,
                'refused' => 0
            ];
            $periods[$k]['refused'] = (int) $periods[$k]['refused'] + $n;
            $reasons[$w] = ($reasons[$w] ?? 0) + $n;
            $surfaces[$s] ??= ['name' => $s, 'landed' => 0, 'refused' => 0];
            $surfaces[$s]['refused'] = (int) $surfaces[$s]['refused'] + $n;
        }

        ksort($periods);
        arsort($reasons);
        $named = static function (array $counts): array {
            $out = [];

            foreach ($counts as $name => $n) {
                $out[] = ['name' => (string) $name, 'n' => (int) $n];
            }

            return $out;
        };

        return [
            'periods' => array_values($periods),
            'surfaces' => array_values($surfaces),
            'reasons' => $named($reasons),
            'marks' => $named($marks),
        ];
    }
}
