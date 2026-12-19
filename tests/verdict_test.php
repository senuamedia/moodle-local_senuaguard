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
use local_senuaguard\local\guard\Reading;
use local_senuaguard\local\guard\VisitorRequest;
use local_senuaguard\tests\verdict_test_transport;

/**
 * The verdict call (CHECKS.md M16): the plugin's settings and
 * review log, the shared core's flow over a recorded transport.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\verdict
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
final class verdict_test extends \advanced_testcase {
    /** @var \ArrayObject<int, callable> the monitor asks deferred by the flow */
    private \ArrayObject $deferred;

    /** @var verdict_test_transport|null the last transport guard() made */
    private ?verdict_test_transport $transport = null;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->deferred = new \ArrayObject();
    }

    /**
     * Set the mode, the key (empty: none) and the address (empty: the default).
     *
     * @param string $mode The mode.
     * @param string $key The key.
     * @param string $api The address.
     */
    private function set(string $mode, string $key, string $api = ''): void {
        set_config('mode', $mode, 'local_senuaguard');
        set_config('key', $key, 'local_senuaguard');
        set_config('api', $api, 'local_senuaguard');
    }

    /**
     * A visitor's log-in, as a browser posts it.
     *
     * @return VisitorRequest
     */
    private function request(): VisitorRequest {
        return new VisitorRequest('POST', '/login/index.php?x=1', [
            ['Host', 'school.example'],
            ['User-Agent', 'Mozilla/5.0 "test"'],
            ['Cookie', 'MoodleSession=secret'],
            ['Content-Type', 'application/x-www-form-urlencoded'],
        ], 'username=e2e&password=pw', '203.0.113.7');
    }

    /**
     * A row as the flow writes one.
     *
     * @param string $mode The mode.
     * @return int
     */
    private function row(string $mode): int {
        return log::write(0, $mode);
    }

    /**
     * A row's verdict and reasons, as "verdict reasons-json".
     *
     * @param int $id The row.
     * @return string
     */
    private function read(int $id): string {
        $r = log::get($id);
        return $r === null ? '(no row)' : $r['verdict'] . ' ' . json_encode($r['reasons']);
    }

    /**
     * The flow over a transport answering $status and $line (or a reading).
     *
     * @param int|string $status A status, or an unjudged reading.
     * @param string|null $line The verdict line.
     * @return Guard
     */
    private function guard(int|string $status, ?string $line): Guard {
        $config = verdict::config();
        $this->assertNotNull($config);
        $this->transport = new verdict_test_transport($status, $line);
        $deferred = $this->deferred;
        $defer = static function (callable $task) use ($deferred): void {
            $deferred->append($task);
        };
        return new Guard($config, new counters(), new Client($config, $this->transport), $defer);
    }

    /**
     * Only the key is needed: the address and the label have defaults.
     */
    public function test_defaults(): void {
        global $CFG;
        $this->assertSame('https://api.senuaguard.au', verdict::api());
        $host = (string) parse_url($CFG->wwwroot, PHP_URL_HOST);
        $this->assertSame(\local_senuaguard\local\guard\Contract::siteFromHost($host), verdict::site());
        $this->assertSame(100, verdict::bound());
        $this->set('enforce', 'test-key');
        $c = verdict::config();
        $this->assertNotNull($c);
        $this->assertSame(
            ['api.senuaguard.au', true, 'enforce', 'moodle/' . verdict::VERSION],
            [$c->host, $c->tls, $c->mode, $c->client]
        );
        $bytes = verdict::client($c)->buildRequest($this->request(), 'enforce');
        $this->assertStringStartsWith('POST /__senua/verdict/' . verdict::site() . "/login/index.php?x=1 HTTP/1.1\r\n", $bytes);
        $this->assertStringNotContainsString('MoodleSession', $bytes);
        $this->assertStringContainsString("X-Senua-Client: moodle/" . verdict::VERSION . "\r\n", $bytes);
        $this->assertStringEndsWith("Content-Length: 24\r\n\r\nusername=e2e&password=pw", $bytes);
    }

    /**
     * No key, off, a refused address: nothing is sent, and the row says why.
     */
    public function test_nothing_sent(): void {
        $this->set('monitor', '');
        $reason = null;
        $this->assertNull(verdict::config($reason));
        $this->assertSame('unset', $reason);
        $id = $this->row('monitor');
        $this->assertFalse(verdict::judge($id, null, $this->request()));
        $this->assertSame('pass {"no_answer":"no-key"}', $this->read($id));
        $this->set('off', 'test-key');
        $this->assertNull(verdict::config($reason));
        $this->assertSame('off', $reason);
        $this->set('enforce', 'test-key', 'http://api.example');
        $id = $this->row('enforce');
        $this->assertFalse(verdict::judge($id, null, $this->request()));
        $this->assertSame('pass {"no_answer":"config"}', $this->read($id));
    }

    /**
     * Enforce: a BLOCK is refused and kept, counted; an ALLOW lands; every non-answer lands.
     */
    public function test_enforce(): void {
        $this->set('enforce', 'test-key');
        $id = $this->row('enforce');
        $this->assertTrue(verdict::judge($id, $this->guard(200, 'BLOCK request_flux=60000 id=7'), $this->request()));
        $this->assertSame('block {"id":"7"}', $this->read($id));
        $counts = log::counts();
        $this->assertSame([1, 1, 1], [$counts['asked'] ?? 0, $counts['block'] ?? 0, $counts['enforced'] ?? 0]);
        $id = $this->row('enforce');
        $this->assertFalse(verdict::judge($id, $this->guard(200, 'ALLOW seen=1'), $this->request()));
        $this->assertSame('allow []', $this->read($id));
        $cases = [
            [Reading::UNJUDGED_CONNECT, null, 'connect'],
            [Reading::UNJUDGED_TIMEOUT, null, 'timeout'],
            [401, null, 'key'],
            [403, null, 'key'],
            [429, null, 'rate'],
            [500, 'BLOCK id=1', 'status'],
            [200, null, 'answer'],
            [200, 'MAYBE', 'answer'],
            [200, 'ALLOW failopen late', 'failopen'],
        ];
        foreach ($cases as [$status, $line, $why]) {
            $id = $this->row('enforce');
            $this->assertFalse(verdict::judge($id, $this->guard($status, $line), $this->request()), (string) $status);
            $this->assertSame('pass {"no_answer":"' . $why . '"}', $this->read($id), (string) $status);
        }
    }

    /**
     * Monitor: never refused; asked after the response; the BLOCK kept.
     */
    public function test_monitor(): void {
        $this->set('monitor', 'test-key');
        $id = $this->row('monitor');
        $this->assertFalse(verdict::judge($id, $this->guard(200, 'BLOCK id=9'), $this->request()));
        $this->assertStringStartsWith('pending', $this->read($id));
        $this->assertNotNull($this->transport);
        $this->assertCount(0, $this->transport->sent);
        $this->assertCount(1, $this->deferred);
        $task = $this->deferred[0];
        $this->assertIsCallable($task);
        $task();
        $this->assertSame('block {"id":"9"}', $this->read($id));
        $this->assertStringContainsString("X-Senua-Mode: monitor\r\n", $this->transport->sent[0]);
    }

    /**
     * The real transport, to an address nobody listens on: within the bound, the post lands.
     */
    public function test_nothing_listening(): void {
        $this->set('enforce', 'test-key', 'http://127.0.0.1:9');
        $id = $this->row('enforce');
        $t0 = microtime(true);
        $this->assertFalse(verdict::judge($id, null, $this->request()));
        $this->assertLessThan(0.15, microtime(true) - $t0);
        $this->assertSame('pass {"no_answer":"connect"}', $this->read($id));
    }
}
