<?php

/**
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace local_senuaguard\local\guard;

/**
 * Whether the verdict service refuses the client's key.
 *
 * As the last calls learned it, for the platform's settings screen to say.
 * One rule, the same in every client: a call the service refuses for its key
 * (Reading::UNJUDGED_KEY: a 401, or a 403 without a verdict) is remembered by
 * its time; a later call the service answers with a verdict line (ALLOW, BLOCK
 * or the spam BLOCK, HOLD, and its own fail-open or abstain, ALLOW_FAILOPEN,
 * which a new site with no baseline gets for every post), or the key saved
 * again, clears it: the service took the key. Every other reading says nothing
 * about the key (the service was not reached, or gave no verdict line) and
 * leaves the value as it was. A wrong key and a revoked key are the same
 * answer at the wire, so they are one state. Nothing is asked of the service
 * to know it, and no key is read or kept here.
 */
final class KeyStatus
{
    /**
     * Where the platform keeps the time.
     *
     * @var KeyStatusStoreInterface
     */
    private $store;

    /**
     * Constructs a KeyStatus.
     *
     * @param KeyStatusStoreInterface $store
     *   Where the platform keeps the time.
     */
    public function __construct(KeyStatusStoreInterface $store)
    {
        $this->store = $store;
    }

    /**
     * The rule: the value to remember after a call's reading.
     *
     * A refusal keeps the time it was first seen, and is never 0.
     *
     * @param int $remembered
     *   The value remembered before the call (0 for none).
     * @param string $reading
     *   The call's reading.
     * @param int $now
     *   The time of the call.
     *
     * @return int
     *   The value to remember.
     */
    public static function after(int $remembered, string $reading, int $now): int
    {
        if ($reading === Reading::UNJUDGED_KEY) {
            return $remembered > 0 ? $remembered : max(1, $now);
        }
        if (
            $reading === Reading::ALLOW || $reading === Reading::BLOCK || $reading === Reading::HOLD
            || $reading === Reading::ALLOW_FAILOPEN
        ) {
            return 0;
        }
        return $remembered;
    }

    /**
     * Takes a verdict call's reading.
     *
     * The platform calls this where it is given each answer; the store is
     * written only when the rule changes the value.
     *
     * @param string $reading
     *   The call's reading.
     * @param int|null $now
     *   The time of the call, or null for now.
     */
    public function read(string $reading, ?int $now = null): void
    {
        $before = max(0, $this->store->keyRefused());
        $after = self::after($before, $reading, $now ?? time());
        if ($after !== $before) {
            $this->store->setKeyRefused($after);
        }
    }

    /**
     * Clears what was remembered: the key was saved again.
     *
     * The platform calls this where a key is stored.
     */
    public function saved(): void
    {
        if ($this->store->keyRefused() !== 0) {
            $this->store->setKeyRefused(0);
        }
    }

    /**
     * Whether the service refused the key at the last call that said so.
     *
     * @return bool
     *   TRUE when the last call that said anything about the key refused it.
     */
    public function refused(): bool
    {
        return $this->store->keyRefused() > 0;
    }

    /**
     * When the refusal was first seen.
     *
     * @return int
     *   Unix seconds, 0 when the key is not known to be refused.
     */
    public function since(): int
    {
        return max(0, $this->store->keyRefused());
    }
}
