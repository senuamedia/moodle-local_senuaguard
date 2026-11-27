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

/**
 * What the plugin makes at install beside its tables: the keyed request's site secret, in the plugin's own
 * configuration (Moodle's uninstaller removes it with the plugin's other settings). It is used only once the setting
 * "Send the keyed request" is on.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Make the site secret: 32 bytes from PHP's cryptographic random source, as 64 lower-case hex digits.
 *
 * @return bool
 */
function xmldb_local_senuaguard_install(): bool {
    \local_senuaguard\verdict::secret();
    return true;
}
