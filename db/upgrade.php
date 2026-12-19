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
 * The plugin's upgrade steps, for a site installed before each change.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade from $oldversion.
 *
 * @param int $oldversion The version the site has.
 * @return bool
 */
function xmldb_local_senuaguard_upgrade($oldversion): bool {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026111401) {
        // The keyed request: the review log's field for what was sent for a keyed verdict (labels only, never the
        // secret or the key), and the site secret in the plugin's configuration.
        $table = new xmldb_table('local_senuaguard_log');
        $field = new xmldb_field('keyed', XMLDB_TYPE_TEXT, null, null, null, null, null, 'declared_gmt');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        \local_senuaguard\verdict::secret();
        upgrade_plugin_savepoint(true, 2026111401, 'local', 'senuaguard');
    }

    if ($oldversion < 2026121100) {
        // 0.3.14: the token requests' table, so the token route can limit an address (senuaguard FB-5).
        $table = new xmldb_table('local_senuaguard_tokens');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('addr', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, null);
        $table->add_field('t', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('addr_t', XMLDB_INDEX_NOTUNIQUE, ['addr', 't']);
        $table->add_index('t', XMLDB_INDEX_NOTUNIQUE, ['t']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121100, 'local', 'senuaguard');
    }

    return true;
}
