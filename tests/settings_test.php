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
require_once($CFG->libdir . '/adminlib.php');

/**
 * The settings (CHECKS.md M20): the page Moodle builds from settings.php, each setting's default, a save through the
 * setting itself as the page saves it (a refused value kept out), the summary read afresh, and the values the plugin
 * reads back (the key from config.php first; the address and the label's defaults).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\verdict
 * @covers     \local_senuaguard\proof
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\proof::class)]
final class settings_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * The settings page, built afresh from the stored values.
     *
     * @return \admin_settingpage
     */
    private function page(): \admin_settingpage {
        $page = admin_get_root(true, true)->locate('local_senuaguard_settings');
        $this->assertInstanceOf(\admin_settingpage::class, $page);
        return $page;
    }

    /**
     * One setting of the page.
     *
     * @param string $name The setting.
     * @return \admin_setting
     */
    private function setting(string $name): \admin_setting {
        $settings = $this->by_name();
        $this->assertArrayHasKey($name, $settings);
        return $settings[$name];
    }

    /**
     * The page's settings by their own names, in order: Moodle 5.1 keys the page's list by plugin and name together
     * ("local_senuaguardmode"), earlier releases by the name alone, so the setting's own name is read.
     *
     * @return array<string, \admin_setting>
     */
    private function by_name(): array {
        $out = [];
        foreach ((array) $this->page()->settings as $setting) {
            $out[$setting->name] = $setting;
        }
        return $out;
    }

    /**
     * The page lists the summary first, then every setting, each with its default; the dashboard is beside it.
     */
    public function test_page_and_defaults(): void {
        $settings = $this->by_name();
        $this->assertSame(
            ['summary', 'basics', 'mode', 'tokenvalidity', 'tokenlimit', 'retentiondays', 'gateloggedin', 'moved', 'connection',
                'api', 'site', 'key', 'proof', 'timeoutms', 'keyed', 'keyedsecret'],
            array_keys($settings)
        );
        $defaults = [
            'mode' => 'monitor', 'tokenvalidity' => HOURSECS, 'tokenlimit' => 600, 'retentiondays' => 90, 'gateloggedin' => 0,
            'moved' => 0, 'api' => '', 'site' => '', 'key' => '', 'proof' => '', 'timeoutms' => 100, 'keyed' => 0,
        ];
        foreach ($defaults as $name => $value) {
            $default = $settings[$name]->get_defaultsetting();
            // A duration's default is kept as a value and its unit (an hour: v 1, u 3600): compared in seconds.
            if (is_array($default) && isset($default['v'], $default['u'])) {
                $default = (int) $default['v'] * (int) $default['u'];
            }
            $this->assertEquals($value, $default, $name);
        }
        $this->assertNotNull(admin_get_root(true, true)->locate('local_senuaguard_dashboard'));
    }

    /**
     * A value saved through its setting is the one the plugin reads; a refused one is not saved.
     */
    public function test_save(): void {
        $this->assertSame('', $this->setting('mode')->write_setting('enforce'));
        $this->assertSame('enforce', gate::mode());
        $this->assertSame('', $this->setting('timeoutms')->write_setting('250'));
        $this->assertSame(250, verdict::bound());
        $this->assertSame('', $this->setting('api')->write_setting('https://guard.example.org'));
        $this->assertSame('https://guard.example.org', verdict::api());
        $this->assertSame('', $this->setting('site')->write_setting('my-school'));
        $this->assertSame('my-school', verdict::site());
        $this->assertNotSame('', $this->setting('site')->write_setting('Bad Label!'));
        $this->assertSame('my-school', verdict::site());
        $this->assertNotSame('', $this->setting('retentiondays')->write_setting('soon'));
        $this->assertSame('', $this->setting('key')->write_setting('test-key'));
        $this->assertSame('test-key', verdict::key());
        $token = str_repeat('0a1b', 8);
        $this->assertNotSame('', $this->setting('proof')->write_setting('not-a-token'));
        $this->assertSame('', proof::token());
        $this->assertSame('', $this->setting('proof')->write_setting($token));
        $this->assertSame($token, proof::token());
        $this->assertSame('https://www.example.com/.well-known/senua-guard/' . $token, proof::address($token));
    }

    /**
     * The summary heading says what is stored, read each time the page is drawn.
     */
    public function test_summary(): void {
        $summary = (string) $this->setting('summary')->description;
        $this->assertStringContainsString('Monitor. Forms unlock for', $summary);
        $this->assertStringContainsString(s(get_string('summary_key_none', 'local_senuaguard')), $summary);
        set_config('mode', 'enforce', 'local_senuaguard');
        set_config('key', 'test-key', 'local_senuaguard');
        set_config('gateloggedin', 1, 'local_senuaguard');
        $summary = (string) $this->setting('summary')->description;
        $this->assertStringContainsString('Enforce. Forms unlock for', $summary);
        $this->assertStringContainsString(s(get_string('summary_key', 'local_senuaguard')), $summary);
        $this->assertStringContainsString(s(get_string('summary_signedin', 'local_senuaguard')), $summary);
        $this->assertStringNotContainsString('test-key', $summary);
    }

    /**
     * Only the key is needed: the address and the label have defaults; config.php's key comes before the setting; no
     * key or off gives no configuration, with the reason.
     */
    public function test_verdict_settings_read(): void {
        global $CFG;
        $this->assertSame('https://api.senuaguard.au', verdict::api());
        $this->assertSame(\local_senuaguard\local\guard\Contract::siteFromHost('www.example.com'), verdict::site());
        $this->assertSame(100, verdict::bound());
        $reason = null;
        $this->assertNull(verdict::config($reason));
        $this->assertSame('unset', $reason);
        set_config('key', 'stored-key', 'local_senuaguard');
        $this->assertSame('stored-key', verdict::key());
        $CFG->local_senuaguard_key = ' file-key ';
        $this->assertSame('file-key', verdict::key());
        $config = verdict::config();
        $this->assertNotNull($config);
        $this->assertSame(['monitor', 'moodle/' . verdict::VERSION], [$config->mode, $config->client]);
        set_config('mode', 'off', 'local_senuaguard');
        $this->assertNull(verdict::config($reason));
        $this->assertSame('off', $reason);
    }
}
