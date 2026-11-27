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

use local_senuaguard\local\guard\Client;
use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\Guard;
use local_senuaguard\local\guard\VisitorRequest;
use local_senuaguard\tests\passwords_test_transport;

/**
 * No password leaves the site (CHECKS.md M23): the plugin replaces the values of Moodle's password
 * fields, and of the fields the page declares, before the verdict request is sent; every other byte is the post's.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\verdict
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
final class passwords_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('mode', 'enforce', 'local_senuaguard');
        set_config('key', 'test-key', 'local_senuaguard');
    }

    /**
     * The request the plugin sends for a post, as bytes.
     *
     * @param string $type The post's Content-Type.
     * @param string $body The post's body.
     * @return string
     */
    private function sent(string $type, string $body): string {
        $config = verdict::config();
        $this->assertNotNull($config);
        $transport = new passwords_test_transport();
        $guard = new Guard($config, new counters(), new Client($config, $transport));
        $request = new VisitorRequest('POST', '/login/change_password.php', [
            ['Host', 'school.example'],
            ['Content-Type', $type],
        ], $body, '203.0.113.7');
        $this->assertFalse(verdict::judge(0, $guard, $request));
        $this->assertCount(1, $transport->sent);
        return $transport->sent[0];
    }

    /**
     * Moodle's own forms: the log-in's and sign-up's password, and the change and reset forms' new passwords.
     */
    public function test_moodle_password_fields(): void {
        $this->assertSame(['password', 'newpassword1', 'newpassword2'], verdict::PASSWORD_FIELDS);
        $sent = $this->sent(
            'application/x-www-form-urlencoded',
            'username=e2e&password=pw-1&newpassword1=pw-2&newpassword2=pw-2&email=e2e%40example.com'
        );
        $body = 'username=e2e&password=replaced&newpassword1=replaced&newpassword2=replaced&email=e2e%40example.com';
        $this->assertSame('replaced', VisitorRequest::PASSWORD_VALUE);
        $this->assertStringEndsWith("Content-Length: " . strlen($body) . "\r\n\r\n" . $body, $sent);
        $this->assertStringNotContainsString('pw-', $sent);
    }

    /**
     * A field the page script declares as a password or card field is replaced too; an empty password stays empty.
     */
    public function test_declared_fields(): void {
        $sent = $this->sent(
            'application/x-www-form-urlencoded',
            '_senua_guard_sensitive=cardnumber%2Cpin&cardnumber=4111111111111111&pin=1234&password=&note=hello'
        );
        $this->assertStringEndsWith(
            "\r\n\r\n_senua_guard_sensitive=cardnumber%2Cpin&cardnumber=replaced&pin=replaced&password=&note=hello",
            $sent
        );
        $this->assertStringNotContainsString('4111', $sent);
    }

    /**
     * A script's JSON post (Moodle's AJAX services) has its password values replaced at any depth.
     */
    public function test_json(): void {
        $sent = $this->sent(
            'application/json',
            '[{"index":0,"methodname":"core_auth_x","args":{"username":"e2e","password":"pw-3","n":1}}]'
        );
        $this->assertStringEndsWith(
            '[{"index":0,"methodname":"core_auth_x","args":{"username":"e2e","password":"replaced","n":1}}]',
            $sent
        );
    }
}
