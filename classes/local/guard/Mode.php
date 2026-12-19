<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * The client's modes.
 *
 * Monitor never blocks; enforce answers a BLOCK with 403; off asks nothing.
 */
final class Mode
{
    public const OFF = 'off';
    public const MONITOR = 'monitor';
    public const ENFORCE = 'enforce';
}
