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
 * The visitor's address in a verdict request (0.2.3): the fields that carry a client's address are never forwarded,
 * whatever their value, and any other field is dropped only when it repeats the visitor's address, compared as an
 * address (an IPv6 address written short or long, in either case, is one address; an IPv4-mapped one is its IPv4
 * address; a side that is not an address is compared as text).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\local\guard\VisitorRequest
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\local\guard\VisitorRequest::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\local\guard\Client::class)]
final class visitor_address_test extends \basic_testcase {
    /** @var string[] the fields the core's CONTRACT.md ("Fields") names for the visitor's address */
    private const NAMES = [
        'X-Forwarded-For', 'Forwarded', 'X-Real-IP', 'True-Client-IP', 'CF-Connecting-IP', 'CF-Connecting-IPv6',
        'Fastly-Client-IP', 'X-Client-IP', 'X-Cluster-Client-IP', 'CloudFront-Viewer-Address', 'Oxygen-Buyer-IP',
        'X-Vercel-Forwarded-For', 'X-NF-Client-Connection-IP', 'Fly-Client-IP', 'X-Azure-ClientIP', 'X-AppEngine-User-IP',
    ];

    /**
     * The core's client, enforce mode.
     *
     * @return Client
     */
    private function client(): Client {
        // The plugin's own transport, as verdict::client() gives it (the core's copy has no default); nothing is sent here.
        $config = new Config("http://127.0.0.1:19921", "test-key", "conform", "test/0.1.0", "enforce");
        return new Client($config, new http_transport());
    }

    /**
     * Every address field, in any case, with any value, is never forwarded; the other fields are kept as before.
     */
    public function test_the_address_fields_are_never_forwarded(): void {
        $kept = [
            ['X-Forwarded-Proto', 'https'],
            ['X-Forwarded-Host', 'shop.example'],
            ['X-Forwarded', 'for=198.51.100.7'],
            ['Forwarded-For', '198.51.100.7'],
            ['X-Real-IPs', '198.51.100.7'],
            ['Via', '1.1 proxy.example'],
            ['X-Other', '198.51.100.7'],
            ['Accept', '*/*'],
        ];
        $values = ['a different address' => '198.51.100.7', 'garbage' => 'not an address', 'empty' => ''];
        foreach ($values as $what => $value) {
            foreach ([self::NAMES, array_map('strtolower', self::NAMES)] as $spelled) {
                $fields = [['Host', 'h']];
                foreach ($spelled as $name) {
                    $fields[] = [$name, $value];
                }
                $r = new VisitorRequest('POST', '/contact', array_merge($fields, $kept), 'name=Jane', '203.0.113.9');
                $bytes = $this->client()->buildRequest($r, 'enforce');
                foreach ($spelled as $name) {
                    $this->assertStringNotContainsStringIgnoringCase("\r\n" . $name . ':', $bytes, "$name, $what");
                }
                foreach ($kept as $f) {
                    $this->assertStringContainsString("\r\n" . $f[0] . ': ' . $f[1] . "\r\n", $bytes, "$f[0], $what");
                }
            }
        }
    }

    /**
     * The visitor's address compared as an address: short and long (as Moodle writes it), upper case, IPv4-mapped both
     * ways, Forwarded's quoted and bracketed form with a port; a zone id is compared as text.
     */
    public function test_the_visitor_address_is_compared_as_an_address(): void {
        $long = '2001:db8:0:0:0:0:0:667';
        $cases = [
            ['2001:db8::667', $long, true],
            ['2001:DB8::667', $long, true],
            ['::ffff:192.0.2.1', '192.0.2.1', true],
            ['192.0.2.1', '::ffff:192.0.2.1', true],
            ['2001:db8::668', '2001:db8::667', false],
            ['203.0.113.9', '203.0.113.9', true],
            ['203.0.113.90', '203.0.113.9', false],
            ['for="[2001:db8::667]:4711"', $long, true],
            ['fe80::1%eth0', 'fe80::1%eth0', true],
            ['fe80::1%eth0', 'fe80::1', false],
            ['fe80::1', 'fe80::1%eth0', false],
        ];
        foreach ($cases as [$value, $visitor, $carried]) {
            $r = new VisitorRequest('POST', '/contact', [
                ['Host', 'h'],
                ['X-Forwarded-For', $value],
                ['X-Origin-Client', $value],
            ], 'name=Jane', $visitor);
            $this->assertSame($carried, $r->carriesVisitor($value), "$value against $visitor");
            $bytes = $this->client()->buildRequest($r, 'enforce');
            $this->assertStringNotContainsString('X-Forwarded-For', $bytes, "$value against $visitor");
            $sent = str_contains($bytes, "\r\nX-Origin-Client: " . $value . "\r\n");
            $this->assertSame(!$carried, $sent, "$value against $visitor, sent");
        }
    }
}
