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
use local_senuaguard\local\guard\VisitorRequest;

/**
 * What never leaves the site in a verdict request: Guard's own form token (its value is replaced) and a field that
 * repeats the visitor's address (the address travels as X-Senua-Visitor).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\local\guard\VisitorRequest
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\local\guard\VisitorRequest::class)]
final class request_fields_test extends \basic_testcase {
    /**
     * The token's value is replaced and the address field is not forwarded.
     */
    public function test_the_form_token_and_the_visitor_address_field(): void {
        $token = "1794727391.19d0c37692c185b36109104dcf9b20de.4edf5382af6f3e5f65da4a4512d21a25";
        $r = new VisitorRequest("POST", "/contact", [
            ["Host", "h"],
            ["Content-Type", "application/x-www-form-urlencoded"],
            ["X-Forwarded-For", "203.0.113.9, 198.51.100.7"],
            ["Accept", "*/*"],
        ], "name=Jane&_senua_guard_token=" . $token, "203.0.113.9");
        $r->replacePasswords([]);
        $config = new Config("http://127.0.0.1:19921", "test-key", "conform", "test/0.1.0", "enforce");
        $bytes = (new Client($config, new \local_senuaguard\http_transport()))->buildRequest($r, "enforce");
        $this->assertStringContainsString('_senua_guard_token=replaced', $bytes);
        $this->assertStringNotContainsString('1794727391', $bytes);
        $this->assertStringNotContainsString('X-Forwarded-For', $bytes);
        $this->assertStringContainsString("X-Senua-Visitor: 203.0.113.9\r\n", $bytes);
        $this->assertStringContainsString("Accept: */*\r\n", $bytes);
    }
}
