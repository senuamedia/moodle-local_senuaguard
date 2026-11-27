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

use local_senuaguard\local\guard\KeyStatus;
use local_senuaguard\local\guard\KeyStatusStoreInterface;

/**
 * Whether Senua Guard refuses the site's key, remembered for the settings page.
 *
 * The one value the bundled core's KeyStatus remembers, kept with the plugin's other settings: the time Senua Guard
 * was first seen refusing the key (a wrong key and a revoked one are the same answer), none when it is not known to.
 * The core holds the rule (a refused-key answer sets it; a verdict, or the key saved again, clears it); this class is
 * where Moodle keeps it, and what the settings page's summary says of the key. It holds a time, never the key or a
 * part of one.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class key_status implements KeyStatusStoreInterface {
    /** The setting the time is kept under. */
    public const SETTING = 'key_refused';

    /** The id of the settings page's line about the key. */
    public const ELEMENT = 'senua-guard-key-status';

    /**
     * The core's rule over the plugin's settings.
     *
     * @return KeyStatus
     */
    public static function status(): KeyStatus {
        return new KeyStatus(new self());
    }

    /**
     * The key was saved again: what was remembered about the one before is cleared (the key setting's updated
     * callback, which Moodle calls when the setting's value changes).
     */
    public static function saved(): void {
        self::status()->saved();
    }

    /**
     * Whether Senua Guard refused the key at the last call that said anything about it.
     *
     * @return bool
     */
    public static function refused(): bool {
        return self::status()->refused();
    }

    /**
     * The settings page's line about the key, a list item with the id senua-guard-key-status: that Senua Guard
     * refuses the key in force (Moodle's danger alert), else that a key is saved, or that none is.
     *
     * @return string The item's HTML.
     */
    public static function summary_item(): string {
        global $CFG;
        $attributes = ['id' => self::ELEMENT];
        if (verdict::key() === '') {
            $said = get_string('summary_key_none', 'local_senuaguard');
        } else if (self::refused()) {
            $file = $CFG->local_senuaguard_key ?? '';
            $fromfile = is_string($file) && trim($file) !== '';
            $said = get_string($fromfile ? 'summary_key_refused_config' : 'summary_key_refused', 'local_senuaguard');
            $attributes += ['class' => 'alert alert-danger', 'role' => 'alert'];
        } else {
            $said = get_string('summary_key', 'local_senuaguard');
        }
        return \html_writer::tag('li', s($said), $attributes);
    }

    // phpcs:disable moodle.NamingConventions.ValidFunctionName.LowercaseMethod -- the shared core's interface.

    /**
     * The time remembered, 0 for none.
     *
     * @return int
     */
    public function keyRefused(): int {
        $value = get_config('local_senuaguard', self::SETTING);
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * Remember the time, or forget it.
     *
     * @param int $gmt The time, 0 to forget.
     */
    public function setKeyRefused(int $gmt): void {
        if ($gmt > 0) {
            set_config(self::SETTING, (string) $gmt, 'local_senuaguard');
        } else {
            unset_config(self::SETTING, 'local_senuaguard');
        }
    }

    // phpcs:enable
}
