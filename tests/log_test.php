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
 * The review log (CHECKS.md M21): a row written as the gate writes one (no password, card or gate field kept), its
 * verdict and mark, the counts and refusals, a nonce spent once, the dashboard's list and filters and its report, and
 * the daily purge.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\log
 * @covers     \local_senuaguard\counters
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\log::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\counters::class)]
final class log_test extends \advanced_testcase {
    /** @var array the request's globals before the test */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->saved = [$_SERVER, $_POST];
    }

    protected function tearDown(): void {
        [$_SERVER, $_POST] = $this->saved;
        parent::tearDown();
    }

    /**
     * A row put straight into the log.
     *
     * @param int $ago Seconds before now.
     * @param array $row The columns besides the defaults.
     * @return int
     */
    private function put(int $ago, array $row): int {
        global $DB;
        return (int) $DB->insert_record(log::TABLE, (object) ($row + [
            'created_gmt' => gmdate('Y-m-d H:i:s', time() - $ago), 'surface' => 'login', 'target' => '/login/index.php',
            'postfields' => '{}', 'visitor' => '203.0.113.7', 'user_agent' => 'test', 'gatemode' => 'monitor',
        ]));
    }

    /**
     * Four rows a day apart, each its own verdict, mark, visitor, form and confidence.
     *
     * @return array<int, int> The ids, oldest first.
     */
    private function four(): array {
        return [
            $this->put(3 * DAYSECS, ['verdict' => 'allow', 'visitor' => '198.51.100.4', 'confidence' => 0.2]),
            $this->put(2 * DAYSECS, ['verdict' => 'block', 'mark' => 'spam', 'visitor' => '198.51.100.9',
                'target' => '/login/signup.php', 'surface' => 'registration', 'confidence' => 0.9]),
            $this->put(DAYSECS, ['verdict' => 'pass', 'visitor' => '2001:db8::1', 'target' => '/mod/forum/post.php',
                'surface' => 'forum']),
            $this->put(0, ['verdict' => 'pending', 'mark' => 'allowed', 'target' => '/login/forgot_password.php',
                'surface' => 'password-reset']),
        ];
    }

    /**
     * The ids a page of the list holds, in its order.
     *
     * @param array $p The filters.
     * @return array<int, int>
     */
    private function ids(array $p): array {
        return array_column(log::page($p)['rows'], 'id');
    }

    /**
     * A row written for the current request keeps the surface, the form's path, the visitor and browser, the token's
     * age and the mode; never a password's value (Moodle's own and the core's names, at any depth), the gate's fields
     * or Moodle's session key; and the signed-in poster.
     */
    public function test_write(): void {
        global $DB;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/moodle/login/signup.php';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (log test)';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST = [
            'username' => 'e2e', 'email' => 'e2e@example.com', 'password' => 'secret-1', 'newpassword1' => 'secret-2',
            'profile' => ['passwd' => 'secret-3', 'city' => 'Hobart'], 'sesskey' => 'abc', gate::TOKEN_FIELD => '1.x.y',
            gate::honeypot_name() => '',
        ];
        $id = log::write(1500, 'enforce');
        $row = log::get($id);
        $this->assertNotNull($row);
        $this->assertSame(['registration', '/login/signup.php', '198.51.100.20', 'Mozilla/5.0 (log test)', 1500, 'enforce',
            'pending', 'none', 0], [$row['surface'], $row['target'], $row['visitor'], $row['user_agent'], $row['token_age_ms'],
            $row['mode'], $row['verdict'], $row['mark'], $row['marked_by']]);
        $this->assertSame([
            'username' => 'e2e', 'email' => 'e2e@example.com', 'password' => '[not kept]', 'newpassword1' => '[not kept]',
            'profile' => ['passwd' => '[not kept]', 'city' => 'Hobart'],
        ], $row['fields']);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->assertSame((int) $user->id, (int) $DB->get_field(log::TABLE, 'userid', ['id' => log::write(0, 'monitor')]));
    }

    /**
     * A verdict with its confidence and reasons; a mark by the signed-in administrator, only one of the three; a missing
     * row is null.
     */
    public function test_verdict_and_mark(): void {
        $this->setAdminUser();
        $id = $this->put(0, []);
        log::verdict($id, 'block', 0.875, ['id' => '7']);
        $row = log::get($id);
        $this->assertSame(['block', 0.875, ['id' => '7']], [$row['verdict'], $row['confidence'], $row['reasons']]);
        $this->assertFalse(log::mark($id, 'maybe'));
        $this->assertSame('none', log::get($id)['mark']);
        $this->assertTrue(log::mark($id, 'spam'));
        $row = log::get($id);
        $this->assertSame(['spam', 2], [$row['mark'], $row['marked_by']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['marked_gmt']);
        $this->assertNull(log::get($id + 1000));
    }

    /**
     * The running counts start at zero for every refusal reason and add one at a time (the core's counts too); a
     * refusal adds one to its hour, reason and surface; a nonce is spent once.
     */
    public function test_counts_refusals_nonces(): void {
        global $DB;
        $this->assertSame(['refused' => 0, 'refused_missing' => 0, 'refused_malformed' => 0, 'refused_forged' => 0,
            'refused_expired' => 0, 'refused_replayed' => 0, 'refused_honeypot' => 0], log::counts());
        log::count('refused');
        log::count('refused');
        (new counters())->increment('asked');
        $counts = log::counts();
        $this->assertSame([2, 1], [$counts['refused'], $counts['asked']]);
        log::refused('missing', 'login');
        log::refused('missing', 'login');
        log::refused('forged', 'login');
        $rows = $DB->get_records('local_senuaguard_refusals', null, 'reason', 'reason, surface, n, hour_gmt');
        $this->assertSame(['forged' => 1, 'missing' => 2], array_map(function ($r): int {
            return (int) $r->n;
        }, $rows));
        $this->assertSame(gmdate('Y-m-d H:00:00'), $rows['missing']->hour_gmt);
        $this->assertTrue(log::spend('00112233445566778899aabbccddeeff', time() + 60));
        $this->assertFalse(log::spend('00112233445566778899aabbccddeeff', time() + 60));
        $this->assertTrue((new nonces())->spend('ffeeddccbbaa99887766554433221100', time() + 60));
    }

    /**
     * The dashboard's list: newest first, counted by verdict over the whole log, paged, and filtered by verdict, mark,
     * the visitor's address whole or by its start, any part of the form's address (taken literally), a confidence range
     * and two times; an injection matches nothing.
     */
    public function test_page(): void {
        [$a, $b, $c, $d] = $this->four();
        $all = log::page([]);
        $this->assertSame(4, $all['total']);
        $this->assertSame([$d, $c, $b, $a], array_column($all['rows'], 'id'));
        $this->assertSame(['allow' => 1, 'block' => 1, 'pass' => 1, 'pending' => 1, 'hold' => 0], $all['counts']);
        $this->assertSame([$b], $this->ids(['verdict' => 'block']));
        $this->assertSame([$b], $this->ids(['mark' => 'spam']));
        $this->assertSame([$b, $a], $this->ids(['visitor' => '198.51.100.*']));
        $this->assertSame([$b, $a], $this->ids(['visitor' => '198.51.100.']));
        $this->assertSame([$a], $this->ids(['visitor' => '198.51.100.4']));
        $this->assertSame([], $this->ids(['visitor' => '198.51.100']));
        $this->assertSame([$c], $this->ids(['visitor' => '2001:db8:']));
        $this->assertSame([$b], $this->ids(['target' => 'signup']));
        $this->assertSame([], $this->ids(['target' => '100%_']));
        $this->assertSame([$b], $this->ids(['conf_min' => '0.5', 'conf_max' => '1']));
        $this->assertSame([$a], $this->ids(['conf_min' => '0', 'conf_max' => '0.4']));
        $this->assertSame([$c, $b], $this->ids([
            'from' => gmdate('Y-m-d H:i:s', time() - 2 * DAYSECS - HOURSECS),
            'to' => gmdate('Y-m-d H:i:s', time() - DAYSECS + HOURSECS),
        ]));
        $this->assertSame([$b, $a], $this->ids(['per' => '2', 'page' => '2']));
        $this->assertSame([], $this->ids(['visitor' => "' OR 1=1 -- "]));
        [$where, $params] = log::where(['visitor' => "' OR 1=1 -- ", 'target' => 'x']);
        $this->assertStringNotContainsString('OR 1=1', $where);
        $this->assertContains("' OR 1=1 --", $params);
    }

    /**
     * The report over a range: every unit's periods add up to the rows and refusals in it, the refusal on the day of
     * its hour; the visitors and forms that posted most, the surfaces landed and refused, the reasons and the marks.
     */
    public function test_report(): void {
        global $DB;
        $this->four();
        $DB->insert_record('local_senuaguard_refusals', (object) ['hour_gmt' => gmdate('Y-m-d H:00:00', time() - DAYSECS),
            'reason' => 'missing', 'surface' => 'login', 'n' => 3]);
        foreach (['day', 'week', 'month'] as $unit) {
            $r = log::report(['unit' => $unit]);
            $this->assertSame($unit, $r['unit']);
            $landed = 0;
            $refused = 0;
            foreach ($r['periods'] as $p) {
                $landed += $p['allow'] + $p['block'] + $p['pass'] + $p['pending'];
                $refused += $p['refused'];
            }
            $this->assertSame([4, 3], [$landed, $refused], $unit);
        }
        $r = log::report(['unit' => 'day', 'top' => '2']);
        $this->assertCount(4, $r['periods']);
        $yesterday = gmdate('Y-m-d', time() - DAYSECS);
        $day = array_values(array_filter($r['periods'], function ($p) use ($yesterday): bool {
            return $p['start'] === $yesterday;
        }));
        $this->assertSame([1, 3], [$day[0]['pass'], $day[0]['refused']]);
        $this->assertSame(['name' => '198.51.100.4', 'n' => 1, 'blocked' => 0, 'spam' => 0], $r['visitors'][0]);
        $this->assertCount(2, $r['visitors']);
        $this->assertCount(2, $r['targets']);
        $surfaces = array_column($r['surfaces'], null, 'name');
        $this->assertSame(['name' => 'login', 'landed' => 1, 'refused' => 3], $surfaces['login']);
        $this->assertSame([['name' => 'missing', 'n' => 3]], $r['reasons']);
        $marks = array_column($r['marks'], 'n', 'name');
        ksort($marks);
        $this->assertSame(['allowed' => 1, 'none' => 2, 'spam' => 1], $marks);
    }

    /**
     * The daily purge: rows and refusal counts past the retention setting go, the rest stay; spent nonces past their
     * time go.
     */
    public function test_purge(): void {
        global $DB;
        set_config('retentiondays', 90, 'local_senuaguard');
        $old = $this->put(91 * DAYSECS, []);
        $kept = $this->put(89 * DAYSECS, []);
        foreach ([91, 89] as $days) {
            $hour = gmdate('Y-m-d H:00:00', time() - $days * DAYSECS);
            $DB->insert_record('local_senuaguard_refusals', (object) ['hour_gmt' => $hour, 'reason' => 'missing',
                'surface' => 'login', 'n' => 1]);
        }
        log::spend('00000000000000000000000000000001', time() - 10);
        log::spend('00000000000000000000000000000002', time() + 600);
        log::purge();
        $this->assertNull(log::get($old));
        $this->assertNotNull(log::get($kept));
        $this->assertSame(1, $DB->count_records('local_senuaguard_refusals'));
        $this->assertSame(['00000000000000000000000000000002'], array_values($DB->get_fieldset_select(
            'local_senuaguard_nonce',
            'nonce',
            '1 = 1'
        )));
    }
}
