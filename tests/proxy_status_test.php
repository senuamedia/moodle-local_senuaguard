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
 * A proxy or CDN Moodle has not been told about, said first on the settings page (CHECKS.md M48, M49): the owner's own
 * request shows it; a site that is told, or has no proxy, is told nothing.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\proxy_status
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\proxy_status::class)]
final class proxy_status_test extends \advanced_testcase {
    /** @var array the request's globals before the test */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->saved = $_SERVER;
        foreach (\local_senuaguard\local\guard\ProxyStatus::FIELDS as $f) {
            unset($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $f))]);
        }
    }

    protected function tearDown(): void {
        $_SERVER = $this->saved;
        parent::tearDown();
    }

    /**
     * M48: what a request shows, by the bundled core's one reader, in Moodle's words.
     */
    public function test_what_a_request_shows(): void {
        $this->assertSame('', proxy_status::sentence(['REMOTE_ADDR' => '192.0.2.10'], '192.0.2.10'));
        $two = ['HTTP_CF_CONNECTING_IP' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'];
        $said = proxy_status::sentence($two, '192.0.2.10');
        $want = 'it carries X-Forwarded-For (203.0.113.7), and Moodle reads your address as 192.0.2.10.';
        $this->assertStringContainsString($want, $said);
        $this->assertStringContainsString('"Logged IP address source"', $said);
        $this->assertStringContainsString('"Ignore reverse proxies"', $said);
        $this->assertStringContainsString('Behind a proxy or CDN', $said);
        $this->assertSame('', proxy_status::sentence(['HTTP_X_FORWARDED_FOR' => '203.0.113.7, 198.51.100.99'], '203.0.113.7'));
        $this->assertSame('', proxy_status::sentence(['HTTP_X_FORWARDED_FOR' => '2001:db8::7'], '2001:db8:0:0:0:0:0:7'));
        $this->assertSame('', proxy_status::sentence(['HTTP_X_FORWARDED_FOR' => 'unknown'], '192.0.2.10'));
        $this->assertSame('', proxy_status::sentence(['HTTP_X_FORWARDED_FOR' => '203.0.113.7'], ''));
        $long = proxy_status::sentence(['HTTP_X_FORWARDED_FOR' => '203.0.113.7' . str_repeat(', 192.0.2.99', 40)], '192.0.2.10');
        $this->assertSame(1, preg_match('/it carries X-Forwarded-For \((.*?)\), and Moodle reads/', $long, $m));
        $this->assertSame(200, \core_text::strlen($m[1]));
    }

    /**
     * M49: the settings page's line, once, escaped, and only when the request shows it; nothing is stored by it.
     */
    public function test_the_owner_is_told_on_the_settings_page(): void {
        global $DB;
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $this->assertSame('', proxy_status::summary_item());
        $before = $DB->count_records('config_plugins', ['plugin' => 'local_senuaguard']);

        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.7, <script>alert(1)</script>';
        $item = proxy_status::summary_item();
        $this->assertStringStartsWith('<li id="senua-guard-proxy-status" class="alert alert-warning" role="status">', $item);
        $this->assertStringNotContainsString('<script>', $item);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $item);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->assertSame('', proxy_status::summary_item(), 'the address Moodle reads is the field\'s: told');
        $this->assertSame($before, $DB->count_records('config_plugins', ['plugin' => 'local_senuaguard']));
    }
}
