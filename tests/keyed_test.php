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
use local_senuaguard\local\guard\Guard;
use local_senuaguard\local\guard\Head;
use local_senuaguard\local\guard\Keyed;
use local_senuaguard\local\guard\Reading;
use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\VisitorRequest;
use local_senuaguard\tests\keyed_test_answers;
use local_senuaguard\tests\keyed_test_transport;

/**
 * The keyed request (verdict API v2) in the plugin: the site secret, the setting off and on, a block's positions and
 * what was sent kept on the row, and an administrator's mark sent back to the declare route. Over a recorded transport.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\verdict
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
final class keyed_test extends \advanced_testcase {
    /** @var keyed_test_transport|null the last transport guard() made */
    private ?keyed_test_transport $transport = null;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('mode', 'enforce', 'local_senuaguard');
        set_config('key', 'sg_test_0123456789abcdef', 'local_senuaguard');
        set_config('api', '', 'local_senuaguard');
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
        ], 'username=jcitizen&password=pw', '203.0.113.7');
    }

    /**
     * The flow over a transport answering $status, $line and, for version 2, $positions.
     *
     * @param int $status The status.
     * @param string|null $line The verdict line.
     * @param string|null $positions The X-Senua-Positions value.
     * @return Guard
     */
    private function guard(int $status, ?string $line, ?string $positions = null): Guard {
        $config = verdict::config();
        $this->assertNotNull($config);
        $this->transport = new keyed_test_transport($status, $line, $positions, null);
        $defer = static function (callable $task): void {
            $task();
        };
        return new Guard($config, new counters(), new Client($config, $this->transport), $defer);
    }

    /**
     * The site secret: 64 lower-case hex digits, made once and kept, a new one on request, never the form token's.
     */
    public function test_secret(): void {
        unset_config(verdict::SECRET, 'local_senuaguard');
        $s = verdict::secret();
        $this->assertTrue(Keyed::secretOk($s));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $s);
        $this->assertSame($s, verdict::secret());
        $this->assertSame($s, get_config('local_senuaguard', verdict::SECRET));
        verdict::new_secret();
        $this->assertNotSame($s, verdict::secret());
        set_config(verdict::SECRET, 'not a secret', 'local_senuaguard');
        $this->assertTrue(Keyed::secretOk(verdict::secret()));
    }

    /**
     * The setting off: version 1's request, as before.
     */
    public function test_off_sends_version_one(): void {
        set_config('keyed', '0', 'local_senuaguard');
        $id = log::write(0, 'enforce');
        verdict::judge($id, $this->guard(200, 'ALLOW seen=1'), $this->request());
        $this->assertCount(1, $this->transport->sent);
        $this->assertStringNotContainsString(Keyed::ROUTE_PREFIX, $this->transport->sent[0]);
        $this->assertNull(log::sent_of($id));
    }

    /**
     * The setting on: version 2's route, and no clear text of the post, its address, its cookie or its password.
     */
    public function test_on_sends_version_two_without_clear_text(): void {
        set_config('keyed', '1', 'local_senuaguard');
        verdict::secret();
        $id = log::write(0, 'enforce');
        verdict::judge($id, $this->guard(200, 'ALLOW seen=1'), $this->request());
        $this->assertCount(1, $this->transport->sent);
        $wire = $this->transport->sent[0];
        $this->assertStringContainsString(Keyed::ROUTE_PREFIX, $wire);
        foreach (['jcitizen', '203.0.113.7', 'MoodleSession=secret', 'password=pw'] as $clear) {
            $this->assertStringNotContainsString($clear, $wire, $clear);
        }
        $sent = log::sent_of($id);
        $this->assertNotNull($sent);
        $kept = (string) json_encode($sent);
        $this->assertStringNotContainsString('jcitizen', $kept);
        $this->assertStringNotContainsString(verdict::secret(), $kept);
    }

    /**
     * The setting on with no usable secret: nothing is sent, and the row says why.
     */
    public function test_on_without_secret_sends_nothing(): void {
        set_config('keyed', '1', 'local_senuaguard');
        $config = verdict::config();
        $this->assertNotNull($config);
        $broken = new Config(
            $config->api,
            $config->key,
            $config->site,
            $config->client,
            $config->mode,
            $config->timeoutMs,
            $config->maxBody,
            true,
            ''
        );
        $this->transport = new keyed_test_transport(200, 'ALLOW seen=1', null, null);
        $guard = new Guard($broken, new counters(), new Client($broken, $this->transport), static function (callable $t): void {
            $t();
        });
        $id = log::write(0, 'enforce');
        $this->assertFalse(verdict::judge($id, $guard, $this->request()));
        $this->assertCount(0, $this->transport->sent);
        $this->assertNotSame('', (string) log::get($id)['verdict']);
    }

    /**
     * A block's positions are kept as the post's own words, beside the reasons; the core's reading decides them.
     */
    public function test_block_keeps_positions(): void {
        set_config('keyed', '1', 'local_senuaguard');
        verdict::secret();
        $id = log::write(0, 'enforce');
        $positions = 'tok=0-2';
        verdict::judge($id, $this->guard(200, 'BLOCK id=7', $positions), $this->request());
        $row = log::get($id);
        $expected = Keyed::explain($this->request(), $positions);
        if ($expected === []) {
            $this->assertArrayNotHasKey('positions', $row['reasons']);
        } else {
            $this->assertSame($expected, $row['reasons']['positions']);
        }
        $this->assertNotNull(log::sent_of($id));
    }

    /**
     * An administrator's mark: sent once as the same keyed request, normal for Allow and spam for Mark as spam;
     * nothing for the mark "none", the setting off, a version 1 row or a row made under an earlier secret.
     */
    public function test_declare_mark(): void {
        set_config('keyed', '1', 'local_senuaguard');
        verdict::secret();
        $id = log::write(0, 'enforce');
        verdict::judge($id, $this->guard(200, 'BLOCK id=7'), $this->request());
        $config = verdict::config();

        $this->assertSame('not-sent', verdict::declare_mark($id, 'none'));

        $t = new keyed_test_transport(200, null, null, 'normal');
        $this->assertSame(Keyed::DECLARED, verdict::declare_mark($id, 'allowed', new Client($config, $t)));
        $this->assertCount(1, $t->sent);
        $this->assertStringContainsString(Keyed::DECLARE_PREFIX, $t->sent[0]);
        $this->assertStringContainsString('X-Senua-Declare: normal', $t->sent[0]);
        $this->assertNotEmpty(log::get($id)['declared_gmt']);

        $t = new keyed_test_transport(200, null, null, 'spam');
        $this->assertSame(Keyed::DECLARED, verdict::declare_mark($id, 'spam', new Client($config, $t)));
        $this->assertStringContainsString('X-Senua-Declare: spam', $t->sent[0]);

        $v1 = log::write(0, 'enforce');
        $this->assertSame('not-keyed', verdict::declare_mark($v1, 'spam'));

        verdict::new_secret();
        $this->assertSame('secret-changed', verdict::declare_mark($id, 'spam'));

        // 0.3.0 (M68): with the setting off a mark goes by version 1 with the request kept; a keyed row keeps none.
        set_config('keyed', '0', 'local_senuaguard');
        $this->assertSame('not-kept', verdict::declare_mark($id, 'spam'));
    }

    /**
     * CLI-18: a mark Senua Guard did not take is sent again by the hourly task until it is, and then never again; a
     * changed mark is pending again; set back to none, or the setting off, nothing is sent.
     */
    public function test_marks_sent_again(): void {
        set_config('keyed', '1', 'local_senuaguard');
        verdict::secret();
        $id = log::write(0, 'enforce');
        verdict::judge($id, $this->guard(200, 'ALLOW id=8'), $this->request());
        $config = verdict::config();
        $this->assertTrue(log::mark($id, 'spam'));

        // Refused for now (503), then no answer within the bound, then taken.
        $taken = new Head(200, 0);
        $taken->declared = 'spam 1';
        $t = new keyed_test_answers([new Head(503, 0), Reading::UNJUDGED_TIMEOUT, $taken]);
        $this->assertSame(Keyed::DECLARE_LATER, verdict::declare_mark($id, 'spam', new Client($config, $t)));
        $this->assertEmpty(log::get($id)['declared_gmt']);
        $this->assertSame([['id' => $id, 'mark' => 'spam']], log::unsent_marks());
        $this->assertSame(0, verdict::resend_marks(new Client($config, $t)));
        $this->assertSame(1, verdict::resend_marks(new Client($config, $t)));
        $this->assertCount(3, $t->sent);
        $this->assertStringContainsString('X-Senua-Declare: spam', $t->sent[2]);
        $this->assertSame($t->sent[0], $t->sent[2]);
        $this->assertNotEmpty(log::get($id)['declared_gmt']);

        // Taken: never sent again; the same mark set again keeps it taken.
        $this->assertSame([], log::unsent_marks());
        $this->assertTrue(log::mark($id, 'spam'));
        $this->assertSame(0, verdict::resend_marks(new Client($config, $t)));
        $this->assertCount(3, $t->sent);

        // A changed mark is pending again; set back to none it is not sent.
        $this->assertTrue(log::mark($id, 'allowed'));
        $this->assertSame([['id' => $id, 'mark' => 'allowed']], log::unsent_marks());
        $this->assertTrue(log::mark($id, 'none'));
        $this->assertSame([], log::unsent_marks());
        $this->assertSame(0, verdict::resend_marks(new Client($config, $t)));
        $this->assertCount(3, $t->sent);

        // The setting off: nothing is sent.
        $this->assertTrue(log::mark($id, 'allowed'));
        set_config('keyed', '0', 'local_senuaguard');
        $this->assertSame(0, verdict::resend_marks(new Client($config, $t)));
        $this->assertCount(3, $t->sent);
    }
}
