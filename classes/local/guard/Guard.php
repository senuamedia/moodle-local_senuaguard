<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The flow every PHP client shares (CONTRACT.md "Modes").
 *
 * In monitor mode the request is asked after the response has gone, so the
 * visitor never waits; in enforce mode it is asked now, within the bound, a
 * BLOCK holds a post the platform can hold (VisitorRequest::$holdable) in its
 * own spam or moderation queue and refuses every other, and a spam BLOCK
 * (HOLD) holds the post. Every other reading, and every failure, lets the
 * request through. Each outcome is counted. A version 1 answer carries the
 * request as sent (Answer::$kept), for the admin's mark.
 */
final class Guard
{
    /**
     * What the platform does with the request (act): let it through.
     *
     * As it would without the client.
     */
    public const PASS = 'pass';

    /**
     * Refuse it with 403 (enforce mode and a BLOCK).
     */
    public const REFUSE = 'refuse';

    /**
     * Accept the post into the platform's own spam or moderation queue.
     *
     * So the person sees the post accepted and is never refused (enforce mode
     * and a spam BLOCK, Reading::HOLD).
     */
    public const HOLD = 'hold';

    /**
     * The client's configuration.
     *
     * @var Config
     */
    private $config;

    /**
     * Where the platform keeps the counts.
     *
     * @var CountersInterface
     */
    private $counters;

    /**
     * The verdict client.
     *
     * @var Client
     */
    private $client;

    /**
     * How a monitor ask runs after the response.
     *
     * @var callable(callable(): void): void
     */
    private $defer;

    /**
     * Constructs a Guard.
     *
     * @param Config $config
     *   The client's configuration.
     * @param CountersInterface $counters
     *   Where the platform keeps the counts.
     * @param Client|null $client
     *   The verdict client, or null for one over the configuration.
     * @param callable(callable(): void): void|null $defer
     *   How a monitor ask runs after the response (default: at shutdown, after
     *   fastcgi_finish_request where PHP-FPM has it).
     */
    public function __construct(Config $config, CountersInterface $counters, ?Client $client = null, ?callable $defer = null)
    {
        $this->config = $config;
        $this->counters = $counters;
        $this->client = $client ?? new Client($config);
        $this->defer = $defer ?? static function (callable $task): void {
            register_shutdown_function(static function () use ($task): void {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                $task();
            });
        };
    }

    /**
     * Judges one visitor request.
     *
     * A spam BLOCK, and any BLOCK on a holdable request, is not refused: a
     * platform with a spam or moderation queue calls act() and holds the post on
     * Guard::HOLD.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param callable(Answer): void|null $onAnswer
     *   As act()'s.
     *
     * @return bool
     *   TRUE when the platform is to refuse it with 403 (enforce mode and a
     *   BLOCK on a request that is not holdable).
     */
    public function judge(VisitorRequest $r, ?callable $onAnswer = null): bool
    {
        return $this->act($r, $onAnswer) === self::REFUSE;
    }

    /**
     * Judges one visitor request, and says what the platform does with it.
     *
     * A refusal is counted as "enforced", a hold as "held".
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param callable(Answer): void|null $onAnswer
     *   Given each answer (or the reading of why the request was not asked)
     *   once it is counted, where the platform keeps it (a review log's row);
     *   in monitor mode it is called after the response, with the ask.
     *
     * @return string
     *   Guard::REFUSE (enforce mode and a BLOCK on a request that is not
     *   holdable: 403), Guard::HOLD (enforce mode and a spam BLOCK, or any
     *   BLOCK on a holdable request: the post accepted into the platform's own
     *   spam or moderation queue) or Guard::PASS (every other reading, every
     *   failure, monitor mode and off).
     */
    public function act(VisitorRequest $r, ?callable $onAnswer = null): string
    {
        $mode = $this->config->mode;
        if ($mode === Mode::OFF) {
            return self::PASS;
        }
        if ($r->target === '' || $r->target[0] !== '/') {
            $this->counters->increment(Reading::UNJUDGED_TARGET);
            if ($onAnswer !== null) {
                $onAnswer(new Answer(Reading::UNJUDGED_TARGET));
            }
            return self::PASS;
        }
        if ($r->oversize || strlen($r->body) > $this->config->maxBody) {
            $this->counters->increment(Reading::UNJUDGED_OVERSIZE);
            if ($onAnswer !== null) {
                $onAnswer(new Answer(Reading::UNJUDGED_OVERSIZE));
            }
            return self::PASS;
        }
        if ($this->config->keyed) {
            return $this->actKeyed($r, $onAnswer);
        }
        if ($mode === Mode::MONITOR) {
            $client = $this->client;
            $counters = $this->counters;
            ($this->defer)(static function () use ($client, $counters, $r, $onAnswer): void {
                $counters->increment('asked');
                $answer = $client->ask($r, Mode::MONITOR);
                $answer->kept = Contract::kept($r);
                $counters->increment($answer->reading);
                if ($onAnswer !== null) {
                    $onAnswer($answer);
                }
            });
            return self::PASS;
        }
        $this->counters->increment('asked');
        $answer = $this->client->ask($r, Mode::ENFORCE);
        $answer->kept = Contract::kept($r);
        $this->counters->increment($answer->reading);
        return $this->enforce($answer, $r->holdable, $onAnswer);
    }

    /**
     * Enforce mode's outcome of an answer, counted.
     *
     * For a post the platform can hold or not, after the platform is given the
     * answer (its held set when the post is held).
     *
     * @param Answer $answer
     *   The answer.
     * @param bool $holdable
     *   Whether the platform can hold the post.
     * @param callable(Answer): void|null $onAnswer
     *   As act()'s.
     *
     * @return string
     *   Guard::REFUSE, Guard::HOLD or Guard::PASS.
     */
    private function enforce(Answer $answer, bool $holdable, ?callable $onAnswer): string
    {
        $outcome = self::outcome($answer->reading, $holdable);
        if ($outcome === self::REFUSE) {
            $this->counters->increment('enforced');
        } elseif ($outcome === self::HOLD) {
            $this->counters->increment('held');
            $answer->held = true;
        }
        if ($onAnswer !== null) {
            $onAnswer($answer);
        }
        return $outcome;
    }

    /**
     * What enforce mode does with a reading.
     *
     * A BLOCK holds a post the platform can hold (a comment, a forum post, a
     * contact message it keeps) and refuses every other; a HOLD (a spam
     * verdict) holds; every other reading passes.
     *
     * @param string $reading
     *   The reading.
     * @param bool $holdable
     *   Whether the platform can hold the post.
     *
     * @return string
     *   Guard::REFUSE, Guard::HOLD or Guard::PASS.
     */
    public static function outcome(string $reading, bool $holdable = false): string
    {
        if ($reading === Reading::BLOCK) {
            return $holdable ? self::HOLD : self::REFUSE;
        }
        return $reading === Reading::HOLD ? self::HOLD : self::PASS;
    }

    /**
     * The same flow with version 2, the keyed request.
     *
     * With no valid site secret nothing is asked (unjudged_config, never
     * version 1 in its place); a keyed request over the maximum is not asked
     * (unjudged_oversize); in monitor mode the request is renamed and asked
     * after the response. An answer's positions are mapped to the request's own
     * words for the platform's review log.
     *
     * @param VisitorRequest $r
     *   The visitor's request.
     * @param callable(Answer): void|null $onAnswer
     *   As act()'s.
     *
     * @return string
     *   Guard::REFUSE, Guard::HOLD or Guard::PASS.
     */
    private function actKeyed(VisitorRequest $r, ?callable $onAnswer): string
    {
        $mode = $this->config->mode;
        if (!Keyed::secretOk($this->config->secret)) {
            $this->counters->increment(Reading::UNJUDGED_CONFIG);
            if ($onAnswer !== null) {
                $onAnswer(new Answer(Reading::UNJUDGED_CONFIG));
            }
            return self::PASS;
        }
        $client = $this->client;
        $counters = $this->counters;
        $config = $this->config;
        $ask = static function () use ($client, $counters, $config, $r, $mode): Answer {
            $sent = Keyed::sent($r, $config->secret);
            if (strlen($sent['body']) > $config->maxBody) {
                $counters->increment(Reading::UNJUDGED_OVERSIZE);
                return new Answer(Reading::UNJUDGED_OVERSIZE);
            }
            $counters->increment('asked');
            $answer = $client->askKeyed($sent, $mode);
            $counters->increment($answer->reading);
            if ($answer->positions !== null) {
                $answer->explained = Keyed::explain($r, $answer->positions);
            }
            return $answer;
        };
        if ($mode === Mode::MONITOR) {
            ($this->defer)(static function () use ($ask, $onAnswer): void {
                $answer = $ask();
                if ($onAnswer !== null) {
                    $onAnswer($answer);
                }
            });
            return self::PASS;
        }
        return $this->enforce($ask(), $r->holdable, $onAnswer);
    }
}
