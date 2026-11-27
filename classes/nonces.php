<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_senuaguard;

use local_senuaguard\local\guard\NonceStoreInterface;

/**
 * The spent nonces, in the plugin's own table, for the shared core's token check: a token works once.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class nonces implements NonceStoreInterface {
    /**
     * Spend a nonce: true the first time, false when it was spent before.
     *
     * @param string $nonce The nonce.
     * @param int $expires When the record may go.
     * @return bool
     */
    public function spend(string $nonce, int $expires): bool {
        return log::spend($nonce, $expires);
    }
}
