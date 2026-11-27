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

use local_senuaguard\local\guard\Token;

/**
 * A visitor whose address changed since they opened the form (CHECKS.md M52 to M55): refused as before with the
 * setting off; let through once, counted and said on the row with it on.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\gate
 * @covers     \local_senuaguard\log
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\log::class)]
final class moved_test extends \advanced_testcase {
    /** The address the token is asked from. */
    private const HOME = '203.0.113.7';

    /** The address the post comes from. */
    private const AWAY = '198.51.100.7';

    /** @var array the request's globals before the test */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->saved = [$_SERVER, $_POST, $_COOKIE];
        $_POST = [];
        $_COOKIE = [];
        log::moved(0);
    }

    protected function tearDown(): void {
        [$_SERVER, $_POST, $_COOKIE] = $this->saved;
        log::moved(0);
        parent::tearDown();
    }

    /**
     * The current request: a post to the log-in page from one address and browser, with a token and a cookie.
     *
     * @param string $token The token in the form's field.
     * @param string $address The address the post comes from.
     * @param string|null $cookie The page script's cookie (null: none).
     * @param string $agent The browser.
     */
    private function post(string $token, string $address, ?string $cookie, string $agent = 'Mozilla/5.0 (moved test)'): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/moodle/login/index.php';
        $_SERVER['REMOTE_ADDR'] = $address;
        $_SERVER['HTTP_USER_AGENT'] = $agent;
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER[gate::TOKEN_HEADER]);
        $_POST = ['username' => 'e2e', 'password' => 'secret', gate::TOKEN_FIELD => $token];
        $_COOKIE = $cookie === null ? [] : [gate::TOKEN_COOKIE => $cookie];
    }

    /**
     * The gate's answer for the current request: [why it is refused or null, whether it goes on with a changed address].
     *
     * @return array
     */
    private function answer(): array {
        $age = 0;
        $moved = false;
        $why = gate::refuse_reason($age, $moved);
        return [$why, $moved];
    }

    /**
     * A token as the token route gives it to the visitor at HOME.
     *
     * @return string
     */
    private function token(): string {
        $this->post('', self::HOME, null);
        return gate::issue();
    }

    /**
     * M52: off by default, and off is 0.2.7: three parts, another address forged with its cookie, four parts malformed.
     */
    public function test_off_by_default_and_off_changes_nothing(): void {
        $this->assertFalse(gate::lets_moved());
        set_config('moved', '0', 'local_senuaguard');
        $this->assertFalse(gate::lets_moved());
        $t = $this->token();
        $this->assertMatchesRegularExpression('/^\d+\.[0-9a-f]{32}\.[0-9a-f]{32}$/', $t);
        $this->post($t, self::AWAY, $t);
        $this->assertSame(['forged', false], $this->answer());
        $four = Token::issue(gate::secret(), self::HOME, 'Mozilla/5.0 (moved test)', time(), null, true);
        $this->post($four, self::AWAY, $four);
        $this->assertSame(['malformed', false], $this->answer());
        $this->post($four, self::HOME, $four);
        $this->assertSame(['malformed', false], $this->answer());
        $this->post($t, self::HOME, $t);
        $this->assertSame([null, false], $this->answer());
        $this->assertSame(['replayed', false], $this->answer());
    }

    /**
     * M53: on, the same address lands as before; another address with the cookie lands once, counted, said on the row.
     */
    public function test_on_a_moved_visitor_lands_once_counted_and_said(): void {
        global $DB;
        set_config('moved', '1', 'local_senuaguard');
        $this->assertTrue(gate::lets_moved());
        $t = $this->token();
        $this->assertMatchesRegularExpression('/^\d+\.[0-9a-f]{32}\.[0-9a-f]{32}\.[0-9a-f]{32}$/', $t);
        $this->post($t, self::HOME, null);
        gate::judge();
        $rows = array_values($DB->get_records('local_senuaguard_log', null, 'id'));
        $this->assertCount(1, $rows);
        $this->assertSame(['no_answer' => 'no-key'], json_decode($rows[0]->reasons, true));
        $this->assertArrayNotHasKey('moved', log::counts());

        $t2 = $this->token();
        $this->post($t2, self::AWAY, $t2);
        gate::judge();
        $rows = array_values($DB->get_records('local_senuaguard_log', null, 'id'));
        $this->assertCount(2, $rows);
        $this->assertSame(['no_answer' => 'no-key', 'moved' => 'address'], json_decode($rows[1]->reasons, true));
        $this->assertSame(self::AWAY, $rows[1]->visitor);
        $this->assertSame(1, log::counts()['moved']);
        $this->assertSame(['replayed', false], $this->answer());
        $this->post($t2, self::HOME, $t2);
        $this->assertSame(['replayed', false], $this->answer());

        // A later post from its own address: its row does not say moved.
        $t3 = $this->token();
        $this->post($t3, self::HOME, $t3);
        gate::judge();
        $rows = array_values($DB->get_records('local_senuaguard_log', null, 'id'));
        $this->assertCount(3, $rows);
        $this->assertSame(['no_answer' => 'no-key'], json_decode($rows[2]->reasons, true));
        $this->assertSame(1, log::counts()['moved']);
    }

    /**
     * M54: on, another address without the cookie, with another token in it, or with another browser is forged; the
     * trap is the trap.
     */
    public function test_on_everything_else_is_refused_as_before(): void {
        set_config('moved', '1', 'local_senuaguard');
        $t = $this->token();
        $other = $this->token();
        $this->post($t, self::AWAY, null);
        $this->assertSame(['forged', false], $this->answer());
        $this->post($t, self::AWAY, $other);
        $this->assertSame(['forged', false], $this->answer());
        $this->post($t, self::AWAY, $t, 'curl/8');
        $this->assertSame(['forged', false], $this->answer());
        $this->post($t, self::AWAY, $t);
        $_POST[gate::honeypot_name()] = 'filled';
        $this->assertSame(['honeypot', false], $this->answer());
        // None of the refusals spent the token.
        $this->post($t, self::AWAY, $t);
        $this->assertSame([null, true], $this->answer());
    }

    /**
     * M55: the setting is on the settings page, off by default.
     */
    public function test_the_setting_on_the_settings_page(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->setAdminUser();
        // Moodle 5.1 keys the page's list by plugin and name together, earlier releases by the name alone.
        $setting = null;
        foreach ((array) admin_get_root(true, true)->locate('local_senuaguard_settings')->settings as $s) {
            if ($s->name === 'moved') {
                $setting = $s;
            }
        }
        $this->assertInstanceOf(\admin_setting_configcheckbox::class, $setting);
        $this->assertSame('Let a visitor through when their address changed', (string) $setting->visiblename);
        $this->assertSame('0', (string) $setting->get_defaultsetting());
        $this->assertSame('', $setting->write_setting('1'));
        $this->assertTrue(gate::lets_moved());
        $this->assertSame('', $setting->write_setting('0'));
        $this->assertFalse(gate::lets_moved());
    }
}
