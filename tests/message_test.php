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

/**
 * The post's message sent with its verdict request.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_senuaguard;

use local_senuaguard\local\guard\Client;
use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\Guard;
use local_senuaguard\local\guard\Head;
use local_senuaguard\local\guard\TransportInterface;
use local_senuaguard\local\guard\VisitorRequest;

/**
 * The post's message (CHECKS.md M32): a forum post's message is sent with its verdict request as X-Senua-Text, from
 * Moodle's own forum (the post form and the forum's own AJAX calls); a log-in, a sign-up, a password reset and any
 * other post send none.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\gate
 * @covers     \local_senuaguard\verdict
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
final class message_test extends \advanced_testcase {
    /** @var array<int, array<mixed>> the request's globals before the test */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->saved = [$_SERVER, $_POST];
        set_config('mode', 'enforce', 'local_senuaguard');
        set_config('key', 'test-key', 'local_senuaguard');
    }

    protected function tearDown(): void {
        [$_SERVER, $_POST] = $this->saved;
        parent::tearDown();
    }

    /**
     * The request the plugin sends for a post to $path with the form $post, as bytes.
     *
     * @param string $path The post's path from the site's root.
     * @param array $post The posted form.
     * @return string
     */
    private function sent(string $path, array $post): string {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/moodle' . $path;
        $_POST = $post;
        $config = verdict::config();
        $this->assertNotNull($config);
        $transport = new class implements TransportInterface {
            /** @var list<string> the requests sent */
            public array $sent = [];

            /**
             * Record the request and answer ALLOW.
             *
             * @param Config $config The configuration.
             * @param string $request The request's bytes.
             * @param float $deadline The deadline.
             * @return Head|string
             */
            public function exchange(Config $config, string $request, float $deadline) {
                $this->sent[] = $request;
                $h = new Head(200, 0);
                $h->verdict = 'ALLOW';
                return $h;
            }
        };
        $guard = new Guard($config, new counters(), new Client($config, $transport));
        $request = new VisitorRequest('POST', '/moodle' . $path, [
            ['Host', 'school.example'],
            ['Content-Type', 'application/x-www-form-urlencoded'],
        ], http_build_query($post), '203.0.113.7');
        $this->assertFalse(verdict::judge(0, $guard, $request));
        $this->assertCount(1, $transport->sent);
        return $transport->sent[0];
    }

    /**
     * A forum post from the post form: its message editor's text, form-urlencoded on one line (HTML, a line break,
     * UTF-8); the request's own bytes as posted.
     */
    public function test_a_forum_post_sends_its_message(): void {
        $text = "<p>See my notes, \u{2019}caf\u{e9}\u{2019}</p>\r\n<p>Thanks</p>";
        $post = [
            'subject' => 'Week 3',
            'message' => ['text' => $text, 'format' => '1', 'itemid' => '123'],
            'forum' => '2',
            'sesskey' => 'abc',
        ];
        $sent = $this->sent('/mod/forum/post.php', $post);
        $this->assertStringContainsString(
            "\r\nX-Senua-Text: %3Cp%3ESee+my+notes%2C+%E2%80%99caf%C3%A9%E2%80%99%3C%2Fp%3E%0D%0A%3Cp%3EThanks%3C%2Fp%3E\r\n",
            $sent
        );
        $this->assertStringEndsWith("\r\n\r\n" . http_build_query($post), $sent);
    }

    /**
     * The forum's own AJAX calls (an inline reply, a new discussion) carry the message in their arguments; any other
     * call, or a body that is not Moodle's list of calls, carries none.
     */
    public function test_the_forum_calls(): void {
        $call = static function (string $name, array $args): string {
            return (string) json_encode([['index' => 0, 'methodname' => $name, 'args' => $args]]);
        };
        $reply = $call('mod_forum_add_discussion_post', ['postid' => 5, 'subject' => 'Re: x', 'message' => '<p>A reply</p>']);
        $topic = $call('mod_forum_add_discussion', ['forumid' => 2, 'subject' => 'x', 'message' => 'New topic text']);
        $chat = $call('core_message_send_instant_messages', ['messages' => [['touserid' => 3, 'text' => 'hi']]]);
        $reset = $call('core_auth_request_password_reset', ['email' => 'a@b.c']);
        $none = $call('mod_forum_add_discussion_post', ['postid' => 5]);
        foreach (['/lib/ajax/service.php', '/lib/ajax/service-nologin.php'] as $path) {
            $this->assertSame('<p>A reply</p>', gate::message_of($path, [], $reply));
            $this->assertSame('New topic text', gate::message_of($path, [], $topic));
            $this->assertNull(gate::message_of($path, [], $chat));
            $this->assertNull(gate::message_of($path, [], $reset));
            $this->assertNull(gate::message_of($path, [], $none));
            $this->assertNull(gate::message_of($path, [], 'not json'));
        }
        // The same calls at any other path are not the forum's.
        $this->assertNull(gate::message_of('/local/x/ajax.php', [], $topic));
    }

    /**
     * Posts that carry no message send no field: the log-in, the sign-up, the forgotten password, a forum post with no
     * message or an empty one, and any other form, even one with a field named "message" (a site's own form is never
     * read).
     */
    public function test_no_message_no_field(): void {
        $signup = ['username' => 'jane', 'password' => 'pw-1', 'email' => 'jane@example.com', 'firstname' => 'Jane'];
        $posts = [
            ['/login/index.php', ['username' => 'jane', 'password' => 'pw-1', 'logintoken' => 't']],
            ['/login/signup.php', $signup],
            ['/login/forgot_password.php', ['username' => 'jane', 'email' => '']],
            ['/mod/forum/post.php', ['delete' => '5', 'confirm' => '5', 'sesskey' => 'abc']],
            ['/mod/forum/post.php', ['subject' => 'x', 'message' => ['text' => '', 'format' => '1']]],
            ['/mod/forum/post.php', ['subject' => 'x', 'message' => 'not the editor']],
            ['/user/contactsitesupport.php', ['name' => 'Jane', 'message' => 'a form field']],
            ['/local/feedback/index.php', ['message' => ['text' => 'a plugin form field']]],
        ];
        foreach ($posts as [$path, $post]) {
            $this->assertStringNotContainsString('X-Senua-Text', $this->sent($path, $post), $path);
        }
    }
}
