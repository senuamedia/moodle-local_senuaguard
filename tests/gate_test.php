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
 * The gate the after_config hook runs (CHECKS.md M19): which posts it locks, the surfaces, the token from its three
 * places, the trap, a token issued and spent once, and a post let through written to the review log.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\gate
 * @covers     \local_senuaguard\nonces
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\nonces::class)]
final class gate_test extends \advanced_testcase {
    /** @var array the request's globals before the test */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->saved = [$_SERVER, $_POST, $_COOKIE];
        $_POST = [];
        $_COOKIE = [];
    }

    protected function tearDown(): void {
        [$_SERVER, $_POST, $_COOKIE] = $this->saved;
        parent::tearDown();
    }

    /**
     * A request: its method and path under the site's address (the test site's lives at /moodle), from one visitor.
     *
     * @param string $method The method.
     * @param string $path The path from the site's root.
     */
    private function request(string $method, string $path): void {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/moodle' . $path;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (gate test)';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER[gate::TOKEN_HEADER]);
    }

    /**
     * The settings' defaults: monitor, an hour's token, a secret made once and kept, a trap name stable for the site.
     */
    public function test_settings_read(): void {
        $this->assertSame('monitor', gate::mode());
        set_config('mode', 'nonsense', 'local_senuaguard');
        $this->assertSame('monitor', gate::mode());
        set_config('mode', 'enforce', 'local_senuaguard');
        $this->assertSame('enforce', gate::mode());
        $this->assertSame(HOURSECS, gate::validity());
        set_config('tokenvalidity', 5, 'local_senuaguard');
        $this->assertSame(60, gate::validity());
        $secret = gate::secret();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertSame($secret, get_config('local_senuaguard', 'secret'));
        $this->assertSame($secret, gate::secret());
        $this->assertSame(gate::honeypot_name(), gate::honeypot_name());
    }

    /**
     * Every anonymous or guest POST is locked but Moodle's machine routes and this plugin's own, whatever its
     * Authorization header says (senuaguard COVERAGE_REVIEW_CHANGES CR-1); a signed-in person's only with the setting
     * on; no GET.
     */
    public function test_applies(): void {
        $this->request('GET', '/login/index.php');
        $this->assertFalse(gate::applies());
        $this->request('POST', '/login/index.php');
        $this->assertTrue(gate::applies());
        $this->assertSame('/login/index.php', gate::path());
        $machines = ['/webservice/rest/server.php', '/login/token.php', '/admin/cron.php', '/local/senuaguard/token.php',
            '/admin/tool/mobile/launch.php'];
        foreach ($machines as $machine) {
            $this->request('POST', $machine);
            $this->assertFalse(gate::applies(), $machine);
        }
        foreach (['x', 'Bearer x', 'Basic ZTJlOmUyZQ=='] as $authorization) {
            $this->request('POST', '/login/index.php');
            $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
            $this->assertTrue(gate::applies(), $authorization);
        }
        $this->request('POST', '/mod/forum/post.php');
        $this->setGuestUser();
        $this->assertTrue(gate::applies());
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(gate::applies());
        set_config('gateloggedin', 1, 'local_senuaguard');
        $this->assertTrue(gate::applies());
    }

    /**
     * CR-3: the lock, and so the page script, covers someone not signed in and the guest user; a signed-in person only
     * with the "gate signed-in users" setting on.
     */
    public function test_covers(): void {
        $this->setUser(0);
        $this->assertTrue(gate::covers());
        $this->setGuestUser();
        $this->assertTrue(gate::covers());
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(gate::covers());
        set_config('gateloggedin', 1, 'local_senuaguard');
        $this->assertTrue(gate::covers());
    }

    /**
     * M31: an AJAX body of read-only calls that need no sign-in (a page's own, as it loads) is not locked; a write, a
     * call needing a sign-in, an unknown name, a mixed list or any other body is.
     */
    public function test_read_only_calls(): void {
        $calls = fn(string ...$names): string => json_encode(array_map(
            fn(string $n): array => ['index' => 0, 'methodname' => $n, 'args' => []],
            $names
        ));
        $this->assertTrue(gate::read_only_calls($calls('media_videojs_get_language')));
        $this->assertTrue(gate::read_only_calls($calls('core_get_string', 'media_videojs_get_language')));
        $this->assertFalse(gate::read_only_calls($calls('core_auth_request_password_reset')));
        $this->assertFalse(gate::read_only_calls($calls('core_get_string', 'core_auth_request_password_reset')));
        $this->assertFalse(gate::read_only_calls($calls('core_course_get_categories')));
        $this->assertFalse(gate::read_only_calls($calls('no_such_function_anywhere')));
        foreach (['', 'name=Jo', '[]', '{"methodname":"core_get_string"}', '[{"args":[]}]', 'null'] as $body) {
            $this->assertFalse(gate::read_only_calls($body), $body);
        }
    }

    /**
     * The surfaces, read from Moodle's own entry points.
     */
    public function test_surface(): void {
        $want = [
            '/login/index.php' => 'login', '/login/signup.php' => 'registration',
            '/login/forgot_password.php' => 'password-reset', '/user/contactsitesupport.php' => 'support',
            '/mod/forum/post.php' => 'forum', '/lib/ajax/service-nologin.php' => 'ajax', '/lib/ajax/service.php' => 'ajax',
            '/course/view.php' => 'form',
        ];
        foreach ($want as $path => $surface) {
            $this->request('POST', $path);
            $this->assertSame($surface, gate::surface(), $path);
        }
    }

    /**
     * A signed-in person's forum post is judged though not locked, an Authorization header or not (CR-1); an anonymous
     * one and a GET are not.
     */
    public function test_judged_unlocked(): void {
        $this->request('POST', '/mod/forum/post.php');
        $this->assertFalse(gate::judged_unlocked());
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue(gate::judged_unlocked());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $this->assertTrue(gate::judged_unlocked());
        $this->request('GET', '/mod/forum/post.php');
        $this->assertFalse(gate::judged_unlocked());
        $this->request('POST', '/course/view.php');
        $this->assertFalse(gate::judged_unlocked());
    }

    /**
     * The posted token from the header, else the field, else the cookie; the trap filled or left empty.
     */
    public function test_posted_token_and_trap(): void {
        $this->request('POST', '/login/index.php');
        $this->assertSame('', gate::posted_token());
        $_COOKIE[gate::TOKEN_COOKIE] = 'from-cookie';
        $this->assertSame('from-cookie', gate::posted_token());
        $_POST[gate::TOKEN_FIELD] = 'from-field';
        $this->assertSame('from-field', gate::posted_token());
        $_SERVER[gate::TOKEN_HEADER] = 'from-header';
        $this->assertSame('from-header', gate::posted_token());
        $this->assertFalse(gate::honeypot_filled());
        $_POST[gate::honeypot_name()] = '';
        $this->assertFalse(gate::honeypot_filled());
        $_POST[gate::honeypot_name()] = 'filled by a script';
        $this->assertTrue(gate::honeypot_filled());
    }

    /**
     * A token issued for this visitor checks once, its nonce spent in the plugin's table; another browser's is forged;
     * none is missing.
     */
    public function test_token_once(): void {
        global $DB;
        $this->request('POST', '/login/index.php');
        $token = gate::issue();
        $age = -1;
        $this->assertSame('ok', gate::check($token, $age));
        $this->assertGreaterThanOrEqual(0, $age);
        $this->assertSame(1, $DB->count_records('local_senuaguard_nonce'));
        $this->assertSame('replayed', gate::check($token));
        $other = gate::issue();
        $_SERVER['HTTP_USER_AGENT'] = 'another browser';
        $this->assertSame('forged', gate::check($other));
        $this->assertSame('missing', gate::check(''));
        $this->assertSame('malformed', gate::check('not.a.token'));
    }

    /**
     * The gate lets a post with a valid token through and writes its row first (no key: passed, no-key); off judges
     * nothing; a signed-in person's forum post is written with them, no token needed.
     */
    public function test_judge_lets_through(): void {
        global $DB;
        $this->request('POST', '/login/index.php');
        $_POST = ['username' => 'e2e', 'password' => 'secret', gate::TOKEN_FIELD => gate::issue()];
        gate::judge();
        $rows = array_values($DB->get_records('local_senuaguard_log'));
        $this->assertCount(1, $rows);
        $this->assertSame(['login', '/login/index.php', 'pass', 0], [$rows[0]->surface, $rows[0]->target, $rows[0]->verdict,
            (int) $rows[0]->userid]);
        $this->assertSame(['no_answer' => 'no-key'], json_decode($rows[0]->reasons, true));
        $this->assertStringNotContainsString('secret', $rows[0]->postfields);
        set_config('mode', 'off', 'local_senuaguard');
        $_POST = ['username' => 'e2e'];
        gate::judge();
        $this->assertSame(1, $DB->count_records('local_senuaguard_log'));
        set_config('mode', 'monitor', 'local_senuaguard');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->request('POST', '/mod/forum/post.php');
        $_POST = ['subject' => 'Hello', 'message' => 'A post'];
        gate::judge();
        $row = $DB->get_record('local_senuaguard_log', ['surface' => 'forum'], '*', MUST_EXIST);
        $this->assertSame((int) $user->id, (int) $row->userid);
        $this->assertSame(0, $DB->count_records('local_senuaguard_refusals'));
    }
}
