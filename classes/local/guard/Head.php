<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/** An answer's head, as Contract::parseHead reads it. */
final class Head
{
    /** @var int */
    public $status;

    /** @var int the head's bytes, through its empty line */
    public $length;

    /** @var string|null the first X-Senua-Verdict value, whitespace trimmed */
    public $verdict = null;

    /** @var string|null the first X-Senua-Positions value (version 2, informational), whitespace trimmed */
    public $positions = null;

    /** @var string|null the first X-Senua-Declared value (version 2's declare route), whitespace trimmed */
    public $declared = null;

    /** @var int -1 when absent */
    public $contentLength = -1;

    /** @var bool */
    public $chunked = false;

    /** @var bool */
    public $close = false;

    public function __construct(int $status, int $length)
    {
        $this->status = $status;
        $this->length = $length;
    }
}
