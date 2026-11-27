<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/** Where a platform keeps the nonces of tokens already used: a token works once. */
interface NonceStoreInterface
{
    /** Record the nonce as used until $expires (unix seconds): true the first time, false when it was already used. */
    public function spend(string $nonce, int $expires): bool;
}
