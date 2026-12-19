<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * An answer's head, as Contract::parseHead reads it.
 */
final class Head
{
    /**
     * The answer's status code.
     *
     * @var int
     */
    public $status;

    /**
     * The head's bytes, through its empty line.
     *
     * @var int
     */
    public $length;

    /**
     * The first X-Senua-Verdict value, whitespace trimmed.
     *
     * @var string|null
     */
    public $verdict = null;

    /**
     * The first X-Senua-Positions value, whitespace trimmed.
     *
     * Version 2, informational.
     *
     * @var string|null
     */
    public $positions = null;

    /**
     * The first X-Senua-Declared value, whitespace trimmed.
     *
     * Version 2's declare route.
     *
     * @var string|null
     */
    public $declared = null;

    /**
     * The Content-Length, -1 when absent.
     *
     * @var int
     */
    public $contentLength = -1;

    /**
     * Whether the body is chunked.
     *
     * @var bool
     */
    public $chunked = false;

    /**
     * Whether the answer closes the connection.
     *
     * @var bool
     */
    public $close = false;

    /**
     * Constructs a Head.
     *
     * @param int $status
     *   The answer's status code.
     * @param int $length
     *   The head's bytes, through its empty line.
     */
    public function __construct(int $status, int $length)
    {
        $this->status = $status;
        $this->length = $length;
    }
}
