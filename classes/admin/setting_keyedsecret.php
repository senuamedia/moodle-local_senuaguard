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

namespace local_senuaguard\admin;

use local_senuaguard\local\guard\Keyed;
use local_senuaguard\verdict;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

/**
 * The keyed request's site secret, kept in the plugin's configuration as a Moodle password setting (so Moodle's config
 * changes report shows it masked), and drawn on the settings page only as "Make a new secret when saved": the value is
 * never drawn, searched or sent. A save with the box ticked makes a new secret; any other save leaves the secret as it
 * was, or makes one when the stored value is no secret (the site's first save, or a value damaged since).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_keyedsecret extends \admin_setting_configpasswordunmask {
    /**
     * The setting local_senuaguard/keyedsecret, with no default (the secret is made by the plugin, never typed).
     */
    public function __construct() {
        parent::__construct(
            'local_senuaguard/' . verdict::SECRET,
            new \lang_string('newsecret', 'local_senuaguard'),
            new \lang_string('newsecret_desc', 'local_senuaguard'),
            ''
        );
    }

    /**
     * Make a new secret when the box was ticked ("1"), or when the stored value is no secret; else keep it.
     *
     * @param mixed $data The box: "1" ticked, anything else not.
     * @return string An empty string, or Moodle's error when the setting could not be written.
     */
    public function write_setting($data) {
        $stored = $this->get_setting();
        if ((string) $data !== '1' && is_string($stored) && Keyed::secretOk($stored)) {
            return '';
        }
        return $this->config_write($this->name, Keyed::makeSecret()) ? '' : get_string('errorsetting', 'admin');
    }

    /**
     * The box "Make a new secret when saved", never ticked on load, and never the secret.
     *
     * @param mixed $data The stored value (not drawn).
     * @param string $query The admin search's query.
     * @return string
     */
    public function output_html($data, $query = '') {
        $name = $this->get_full_name();
        $label = get_string('newsecret_label', 'local_senuaguard');
        $element = \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => '0'])
            . \html_writer::checkbox($name, '1', false, $label, ['id' => $this->get_id()]);
        return format_admin_setting($this, $this->visiblename, $element, $this->description, true, '', null, $query);
    }

    /**
     * Whether the admin search's query is in the setting's name or text; the stored value is never searched.
     *
     * @param string $query The query, lower-cased.
     * @return bool
     */
    public function is_related($query) {
        $query = \core_text::strtolower((string) $query);
        foreach ([$this->name, (string) $this->visiblename, (string) $this->description] as $text) {
            if (strpos(\core_text::strtolower($text), $query) !== false) {
                return true;
            }
        }
        return false;
    }
}
