<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/** Sends one request to the instance and reads its answer's head, within one deadline. */
interface TransportInterface
{
    /**
     * @param float $deadline microtime(true) by which the whole exchange ends
     *
     * @return Head|string the answer's head, or the unjudged reading of the failure
     */
    public function exchange(Config $config, string $request, float $deadline);
}
