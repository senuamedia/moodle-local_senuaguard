<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * What an answer (or its absence) means to a client.
 *
 * The counter names the C core uses, and HOLD. Every reading but BLOCK lets
 * the visitor's request through; HOLD lets the post land in the platform's
 * own spam or moderation queue, as a BLOCK does on a post the platform can
 * hold (Guard::outcome).
 */
final class Reading
{
    public const ALLOW = 'allow';
    public const ALLOW_FAILOPEN = 'allow_instance_failopen';
    public const BLOCK = 'block';
    public const UNJUDGED_TIMEOUT = 'unjudged_timeout';
    public const UNJUDGED_CONNECT = 'unjudged_connect';
    public const UNJUDGED_TLS = 'unjudged_tls';
    public const UNJUDGED_KEY = 'unjudged_key';
    public const UNJUDGED_RATE = 'unjudged_rate';
    public const UNJUDGED_STATUS = 'unjudged_status';
    public const UNJUDGED_ANSWER = 'unjudged_answer';
    public const UNJUDGED_OVERSIZE = 'unjudged_oversize';
    public const UNJUDGED_TARGET = 'unjudged_target';
    public const UNJUDGED_CONFIG = 'unjudged_config';

    /**
     * A BLOCK whose reason is spam (`BLOCK spam id=<n>`).
     *
     * The instance's spam reading of the post's message: in enforce mode the
     * platform accepts the post into its own spam or moderation queue and never
     * refuses the person (CONTRACT.md, "The answer"). Not one of the C core's
     * readings: its web server integrations send no message, so they never get
     * a spam verdict.
     */
    public const HOLD = 'hold';

    /**
     * Every reading, in the C core's order, then HOLD.
     *
     * @return list<string>
     *   The readings.
     */
    public static function all(): array
    {
        return [
            self::ALLOW, self::ALLOW_FAILOPEN, self::BLOCK, self::UNJUDGED_TIMEOUT, self::UNJUDGED_CONNECT,
            self::UNJUDGED_TLS, self::UNJUDGED_KEY, self::UNJUDGED_RATE, self::UNJUDGED_STATUS, self::UNJUDGED_ANSWER,
            self::UNJUDGED_OVERSIZE, self::UNJUDGED_TARGET, self::UNJUDGED_CONFIG, self::HOLD,
        ];
    }

    /**
     * Whether a reading is one of the unjudged ones.
     *
     * @param string $reading
     *   The reading.
     *
     * @return bool
     *   TRUE for an unjudged reading.
     */
    public static function isUnjudged(string $reading): bool
    {
        return strncmp($reading, 'unjudged_', 9) === 0;
    }

    /**
     * Whether the instance judged the request: ALLOW, BLOCK or HOLD.
     *
     * @param string $reading
     *   The reading.
     *
     * @return bool
     *   TRUE when the instance judged it.
     */
    private static function judged(string $reading): bool
    {
        return $reading === self::BLOCK || $reading === self::ALLOW || $reading === self::HOLD;
    }

    /**
     * The review log's verdict for a reading.
     *
     * The shared dashboard's verdicts (Guard\Report::VERDICTS): "block",
     * "allow" and "hold" when the instance judged the request, "pass" when
     * nothing was judged (the instance's own fail-open or abstain, and every
     * unjudged reason). A row in monitor mode keeps the reading; its mode says
     * it was not acted on.
     *
     * @param string $reading
     *   The reading.
     *
     * @return string
     *   The verdict.
     */
    public static function logVerdict(string $reading): string
    {
        return self::judged($reading) ? $reading : 'pass';
    }

    /**
     * The review log's verdict for an answer.
     *
     * "hold" when enforce mode held the post (Answer::$held: a spam verdict, or
     * any BLOCK on a post the platform can hold), else logVerdict of its
     * reading.
     *
     * @param Answer $a
     *   The answer.
     *
     * @return string
     *   The verdict.
     */
    public static function logVerdictOf(Answer $a): string
    {
        return $a->held ? self::HOLD : self::logVerdict($a->reading);
    }

    /**
     * Why, as the review log keeps it.
     *
     * The id a verdict carried and a BLOCK's reason word ("reason": "attack",
     * "spam"); for a pass, "no_answer" and its reason ("failopen", or the
     * unjudged reason: "timeout", "connect", "tls", "key", "rate", "status",
     * "answer", "oversize", "target", "config").
     *
     * @param string $reading
     *   The reading.
     * @param string|null $id
     *   The id the verdict carried, or null.
     * @param string|null $reason
     *   A BLOCK's reason word, or null.
     *
     * @return array<string, string>
     *   The reasons.
     */
    public static function logReasons(string $reading, ?string $id, ?string $reason = null): array
    {
        if (self::judged($reading)) {
            $out = $id === null ? [] : ['id' => $id];
            if ($reason !== null) {
                $out['reason'] = $reason;
            }
            return $out;
        }
        if ($reading === self::ALLOW_FAILOPEN) {
            return ['no_answer' => 'failopen'];
        }
        return ['no_answer' => self::isUnjudged($reading) ? substr($reading, 9) : $reading];
    }

    /**
     * Version 2: the words an answer's positions named.
     *
     * As the review log keeps them beside its reasons ("positions", atom =>
     * phrases, from Answer::$explained); nothing when it named none.
     * Informational: never read to decide.
     *
     * @param Answer $a
     *   The answer.
     *
     * @return array<string, array<string, list<string>>>
     *   The positions, or nothing.
     */
    public static function logPositions(Answer $a): array
    {
        return $a->explained === [] ? [] : ['positions' => $a->explained];
    }
}
