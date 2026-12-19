<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * A reading, and the id a held block carries.
 *
 * The id is kept as the digits sent; ids are unsigned 64-bit.
 */
final class Answer
{
    /**
     * The reading.
     *
     * @var string
     */
    public $reading;

    /**
     * The id a held block carries, or null.
     *
     * @var string|null
     */
    public $id;

    /**
     * Version 2: the answer's X-Senua-Positions value.
     *
     * Informational, never read to decide.
     *
     * @var string|null
     */
    public $positions = null;

    /**
     * Version 2: the positions as the site's own words, by atom.
     *
     * Made by Keyed::explain, for the review log only.
     *
     * @var array<string, list<string>>
     */
    public $explained = [];

    /**
     * Version 2: what was sent for this verdict (Keyed::sent).
     *
     * The platform keeps it to send the admin's mark.
     *
     * @var array{secret_id: string, visitor: string, host: string, body: string}|null
     */
    public $sent = null;

    /**
     * A BLOCK's reason: the word after BLOCK, null when it has none.
     *
     * `BLOCK attack id=4` gives "attack"; `BLOCK spam`, "spam". Informational,
     * kept on the review log's row.
     *
     * @var string|null
     */
    public $reason = null;

    /**
     * Whether enforce mode held the post (Guard::HOLD) on this answer.
     *
     * @var bool
     */
    public $held = false;

    /**
     * Version 1: the request as version 1 sends it (Contract::kept).
     *
     * The platform keeps it with its row to send the admin's mark by version
     * 1's declare route (Client::declareApi). Null with the keyed request, and
     * when the request is not safe to store as it is (Contract::kept).
     *
     * @var array<string, mixed>|null
     */
    public $kept = null;

    /**
     * Constructs an Answer.
     *
     * @param string $reading
     *   The reading.
     * @param string|null $id
     *   The id a held block carries, or null.
     */
    public function __construct(string $reading, ?string $id = null)
    {
        $this->reading = $reading;
        $this->id = $id;
    }
}
