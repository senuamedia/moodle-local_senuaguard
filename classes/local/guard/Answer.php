<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/** A reading, and the id a held block carries (the digits as sent; ids are unsigned 64-bit). */
final class Answer
{
    /** @var string */
    public $reading;

    /** @var string|null */
    public $id;

    /** @var string|null version 2: the answer's X-Senua-Positions value, informational (never read to decide) */
    public $positions = null;

    /**
     * Version 2: the positions as the site's own words, by atom (Keyed::explain), for the review log only.
     *
     * @var array<string, list<string>>
     */
    public $explained = [];

    /**
     * Version 2: what was sent for this verdict (Keyed::sent), which the platform keeps to send the admin's mark.
     *
     * @var array{secret_id: string, visitor: string, host: string, body: string}|null
     */
    public $sent = null;

    /**
     * A BLOCK's reason: the word after BLOCK (`BLOCK attack id=4`: "attack"; `BLOCK spam`: "spam"), null when it has
     * none. Informational, kept on the review log's row.
     *
     * @var string|null
     */
    public $reason = null;

    /** @var bool true when enforce mode held the post (Guard::HOLD) on this answer */
    public $held = false;

    /**
     * Version 1: the request as version 1 sends it (Contract::kept), which the platform keeps with its row to send the
     * admin's mark by version 1's declare route (Client::declareApi). Null with the keyed request.
     *
     * @var array<string, mixed>|null
     */
    public $kept = null;

    public function __construct(string $reading, ?string $id = null)
    {
        $this->reading = $reading;
        $this->id = $id;
    }
}
