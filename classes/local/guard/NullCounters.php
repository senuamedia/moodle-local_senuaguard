<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Counts nothing (for platforms that keep no counts, and for tests).
 */
final class NullCounters implements CountersInterface
{
    /**
     * {@inheritdoc}
     */
    public function increment(string $name): void
    {
    }
}
