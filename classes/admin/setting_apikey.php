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

use local_senuaguard\key_status;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

/**
 * The API key, kept in the plugin's configuration as a Moodle password setting (so Moodle's config changes report shows
 * it masked), and never sent back to the page: the settings page draws an empty password field and says whether a key is
 * saved. A save with the field empty keeps the saved key; a value typed replaces it, and what was remembered about the
 * key before (Senua Guard refusing it) is cleared. Other clients never show a saved key either (the journey's E-JRN-5;
 * senuaguard docs/CLIENT_FEEDBACK_CHANGES.md FB-8).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_apikey extends \admin_setting_configpasswordunmask {
    /**
     * The setting local_senuaguard/key, empty by default.
     */
    public function __construct() {
        parent::__construct(
            'local_senuaguard/key',
            new \lang_string('key', 'local_senuaguard'),
            new \lang_string('key_desc', 'local_senuaguard'),
            ''
        );
    }

    /**
     * A key typed replaces the saved one and clears what was remembered about it; an empty field keeps it.
     *
     * @param mixed $data The field as posted.
     * @return string An empty string, or Moodle's error when the setting could not be written.
     */
    public function write_setting($data) {
        $typed = is_string($data) ? trim($data) : '';
        if ($typed === '') {
            return '';
        }
        if (!$this->config_write($this->name, $typed)) {
            return get_string('errorsetting', 'admin');
        }
        key_status::saved();
        return '';
    }

    /**
     * An empty password field, and whether a key is saved; never the key.
     *
     * @param mixed $data The stored value (not drawn).
     * @param string $query The admin search's query.
     * @return string
     */
    public function output_html($data, $query = '') {
        $saved = is_string($data) && trim($data) !== '';
        $element = \html_writer::empty_tag('input', [
            'type' => 'password',
            'name' => $this->get_full_name(),
            'id' => $this->get_id(),
            'value' => '',
            'autocomplete' => 'new-password',
            'class' => 'form-control',
            'size' => 40,
        ]);
        $said = get_string($saved ? 'key_saved' : 'key_none', 'local_senuaguard');
        $element .= \html_writer::div(s($said), 'form-text text-muted', ['id' => $this->get_id() . '_said']);
        return format_admin_setting($this, $this->visiblename, $element, $this->description, true, '', null, $query);
    }

    /**
     * Whether the admin search's query is in the setting's name or text; the stored key is never searched.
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
