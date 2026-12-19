<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Sends one request to the instance and reads its answer's head.
 *
 * The whole exchange ends within one deadline.
 */
interface TransportInterface
{
    /**
     * Sends the request and reads the answer's head.
     *
     * @param Config $config
     *   The client's configuration.
     * @param string $request
     *   The request, as it is sent.
     * @param float $deadline
     *   The microtime(true) by which the whole exchange ends.
     *
     * @return Head|string
     *   The answer's head, or the unjudged reading of the failure.
     */
    public function exchange(Config $config, string $request, float $deadline);
}
