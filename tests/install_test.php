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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/ddllib.php');

/**
 * What uninstall removes (CHECKS.md M22). The plugin has no uninstall code of its own: Moodle's uninstaller drops the
 * tables db/install.xml names and the component's settings. So everything the plugin keeps must be in those: its four
 * tables and its own settings, never Moodle's core settings or a person's preferences. This checks that; the release
 * gate checks the uninstall itself on each Moodle version.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\log
 * @covers     \local_senuaguard\gate
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\log::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\gate::class)]
final class install_test extends \advanced_testcase {
    /**
     * Every kind of write the plugin makes lands in a table install.xml names, or in the component's settings.
     */
    public function test_all_kept_where_moodle_removes_it(): void {
        global $DB;
        $this->resetAfterTest();
        $dir = (string) \core_component::get_component_directory('local_senuaguard');
        $this->assertFileDoesNotExist($dir . '/db/uninstall.php');
        $xml = new \xmldb_file($dir . '/db/install.xml');
        $this->assertTrue($xml->loadXMLStructure());
        $tables = [];
        foreach ($xml->getStructure()->getTables() as $t) {
            $tables[] = $t->getName();
        }
        sort($tables);
        $this->assertSame(['local_senuaguard_count', 'local_senuaguard_log', 'local_senuaguard_nonce',
            'local_senuaguard_refusals', 'local_senuaguard_tokens'], $tables);
        foreach ($tables as $t) {
            $this->assertTrue($DB->get_manager()->table_exists($t), $t);
        }
        $config = $DB->count_records('config');
        $preferences = $DB->count_records('user_preferences');
        gate::secret();
        log::count('refused');
        log::refused('missing', 'login');
        log::spend('0123456789abcdef0123456789abcdef', time() + 60);
        log::write(0, 'monitor');
        $server = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        gate::token_flood();
        $_SERVER = $server;
        set_config('mode', 'enforce', 'local_senuaguard');
        $this->assertSame([$config, $preferences], [$DB->count_records('config'), $DB->count_records('user_preferences')]);
        $this->assertTrue($DB->record_exists('config_plugins', ['plugin' => 'local_senuaguard', 'name' => 'secret']));
        foreach ($tables as $t) {
            $this->assertGreaterThan(0, $DB->count_records($t), $t);
        }
    }
}
