<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Where a platform keeps the one value KeyStatus remembers.
 *
 * That value is the time the verdict service was first seen refusing the key.
 * The platform keeps it where it keeps its other settings (never in an export
 * of its configuration), and removes it when the client is uninstalled. It
 * holds a time, never the key or any part of one.
 */
interface KeyStatusStoreInterface
{
    /**
     * The time remembered.
     *
     * @return int
     *   Unix seconds, 0 when the key is not known to be refused.
     */
    public function keyRefused(): int;

    /**
     * Remembers the time (above 0), or forgets it (0).
     *
     * @param int $gmt
     *   Unix seconds, or 0.
     */
    public function setKeyRefused(int $gmt): void;
}
