<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Whether the verdict service refuses the client's key, as the last calls learned it, for the platform's settings
 * screen to say. One rule, the same in every client: a call the service refuses for its key (Reading::UNJUDGED_KEY: a
 * 401, or a 403 without a verdict) is remembered by its time; a later call the service judges (ALLOW, BLOCK or the
 * spam BLOCK, HOLD), or the key saved again, clears it. Every other reading says nothing about the key (the service
 * was not reached, or did not judge) and leaves the value as it was. A wrong key and a revoked key are the same answer
 * at the wire, so they are one state. Nothing is asked of the service to know it, and no key is read or kept here.
 */
final class KeyStatus
{
    /** @var KeyStatusStoreInterface */
    private $store;

    public function __construct(KeyStatusStoreInterface $store)
    {
        $this->store = $store;
    }

    /**
     * The rule: the value to remember after a call's reading, given the value remembered before it (0 for none) and
     * the time of the call. A refusal keeps the time it was first seen, and is never 0.
     */
    public static function after(int $remembered, string $reading, int $now): int
    {
        if ($reading === Reading::UNJUDGED_KEY) {
            return $remembered > 0 ? $remembered : max(1, $now);
        }
        if ($reading === Reading::ALLOW || $reading === Reading::BLOCK || $reading === Reading::HOLD) {
            return 0;
        }
        return $remembered;
    }

    /**
     * A verdict call's reading (the platform calls this where it is given each answer): the store is written only
     * when the rule changes the value.
     */
    public function read(string $reading, ?int $now = null): void
    {
        $before = max(0, $this->store->keyRefused());
        $after = self::after($before, $reading, $now ?? time());
        if ($after !== $before) {
            $this->store->setKeyRefused($after);
        }
    }

    /** The key was saved again (the platform calls this where a key is stored): what was remembered is cleared. */
    public function saved(): void
    {
        if ($this->store->keyRefused() !== 0) {
            $this->store->setKeyRefused(0);
        }
    }

    /** Whether the service refused the key at the last call that said anything about it. */
    public function refused(): bool
    {
        return $this->store->keyRefused() > 0;
    }

    /** When the refusal was first seen (Unix seconds), 0 when the key is not known to be refused. */
    public function since(): int
    {
        return max(0, $this->store->keyRefused());
    }
}
