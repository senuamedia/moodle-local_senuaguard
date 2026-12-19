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

/**
 * Senua Guard's hooks: the gate after Moodle's setup and before any page's own code, and the page script in every
 * page's head.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {
    /**
     * Whether the plugin is installed and Moodle is serving pages (not installing, upgrading or running a command).
     *
     * @return bool
     */
    private static function ready(): bool {
        global $CFG;
        if (during_initial_install() || !empty($CFG->upgraderunning) || (defined('CLI_SCRIPT') && CLI_SCRIPT)) {
            return false;
        }
        return !empty(get_config('local_senuaguard', 'version'));
    }

    /**
     * The domain proof, then the gate: on every request, after Moodle's setup and before the page's own code.
     *
     * @param \core\hook\after_config $hook The hook.
     */
    public static function after_config(\core\hook\after_config $hook): void {
        if (self::ready()) {
            proof::serve();
            gate::judge();
        }
    }

    /**
     * The page script, with the site's configuration, in the head of every page served to someone the lock covers.
     *
     * @param \core\hook\output\before_standard_head_html_generation $hook The hook.
     */
    public static function before_standard_head_html(\core\hook\output\before_standard_head_html_generation $hook): void {
        if (!self::ready()) {
            return;
        }
        $html = self::page_script();
        if ($html !== '') {
            $hook->add_html($html);
        }
    }

    /**
     * The page script's two tags for a page served to someone the lock covers; nothing with the mode off, or for a
     * signed-in person while the "gate signed-in users" setting leaves signed-in people unlocked.
     *
     * @return string
     */
    public static function page_script(): string {
        if (gate::mode() === 'off' || !gate::covers()) {
            return '';
        }
        $cfg = [
            'token' => (new \moodle_url('/local/senuaguard/token.php'))->out(false),
            'field' => gate::TOKEN_FIELD,
            'honeypot' => gate::honeypot_name(),
            'sensitive' => gate::SENSITIVE,
        ];
        $src = new \moodle_url('/local/senuaguard/forms.js', ['v' => (string) get_config('local_senuaguard', 'version')]);
        return '<script>window.senuaGuard = ' . json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES)
            . ';</script><script src="' . s($src->out(false)) . '" defer></script>';
    }
}
