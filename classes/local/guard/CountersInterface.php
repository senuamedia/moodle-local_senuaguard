<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Where a platform keeps the client's counts.
 *
 * Asked, enforced, and one per reading.
 */
interface CountersInterface
{
    /**
     * Counts one more of the named count.
     *
     * @param string $name
     *   The count's name.
     */
    public function increment(string $name): void;
}
