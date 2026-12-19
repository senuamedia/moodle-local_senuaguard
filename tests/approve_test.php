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
use local_senuaguard\local\guard\Head;
use local_senuaguard\local\guard\Keyed;
use local_senuaguard\local\guard\TransportInterface;
use local_senuaguard\local\guard\VisitorRequest;

/**
 * Block and hold, approve and train (CHECKS.md M66 to M69): any BLOCK on a forum post holds it; a sign-up is still
 * refused; Allow releases a held reply or discussion; every mark is sent to Senua Guard.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\verdict
 * @covers     \local_senuaguard\hold
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\hold::class)]
final class approve_test extends \advanced_testcase {
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        require_once($CFG->dirroot . '/mod/forum/externallib.php');
        hold::reset();
    }

    protected function tearDown(): void {
        hold::reset();
        verdict::$transport = null;
        parent::tearDown();
    }

    /**
     * Judge a post to $uri on a new row in $mode over a transport answering $status and $line.
     *
     * @param string $uri The post's address.
     * @param string $mode The mode.
     * @param int $status The answer's status.
     * @param string $line The answer's verdict line.
     * @return array{0: string, 1: int}
     */
    private function act(string $uri, string $mode, int $status, string $line): array {
        $_SERVER['REQUEST_URI'] = $uri;
        set_config('mode', $mode, 'local_senuaguard');
        set_config('key', 'test-key', 'local_senuaguard');
        $config = verdict::config();
        $this->assertNotNull($config);
        $transport = self::recorder([self::verdict_head($status, $line)]);
        $defer = static function (): void {
        };
        $guard = new Guard($config, new counters(), new Client($config, $transport), $defer);
        $request = new VisitorRequest('POST', $uri, [
            ['Host', 'school.example'],
            ['Content-Type', 'application/x-www-form-urlencoded'],
            ['Cookie', 'MoodleSession=secret-cookie'],
        ], 'reply=1&message%5Btext%5D=Lovely+thread', '203.0.113.7');
        $id = log::write(0, $mode);
        return [verdict::act($id, $guard, $request), $id];
    }

    /**
     * A verdict's answer.
     *
     * @param int $status The status.
     * @param string $line The verdict line.
     * @return Head
     */
    private static function verdict_head(int $status, string $line): Head {
        $h = new Head($status, 0);
        $h->verdict = $line;
        return $h;
    }

    /**
     * A declare's answer.
     *
     * @param int $status The status.
     * @param string|null $line The X-Senua-Declared line.
     * @return Head
     */
    private static function declared(int $status, ?string $line): Head {
        $h = new Head($status, 0);
        $h->declared = $line;
        return $h;
    }

    /**
     * A transport that gives its answers in turn, the last one again after, and records each request in its $sent.
     *
     * @param array $answers The answers.
     * @return TransportInterface
     */
    private static function recorder(array $answers): TransportInterface {
        return new class ($answers) implements TransportInterface {
            /** @var list<string> the requests sent */
            public array $sent = [];

            /** @var array the answers */
            private array $answers;

            /**
             * The answers it gives.
             *
             * @param array $answers The answers.
             */
            public function __construct(array $answers) {
                $this->answers = $answers;
            }

            /**
             * Record the request and give the next answer.
             *
             * @param Config $config The configuration.
             * @param string $request The request's bytes.
             * @param float $deadline The deadline.
             * @return Head
             */
            public function exchange(Config $config, string $request, float $deadline): Head {
                $this->sent[] = $request;
                return $this->answers[min(count($this->sent), count($this->answers)) - 1];
            }
        };
    }

    /**
     * A course with a forum, a student who posts, and a discussion its teacher began.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass}
     */
    private function forum(): array {
        set_config('forum_enabletimedposts', 1);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $forum = $gen->create_module('forum', ['course' => $course->id, 'type' => 'general']);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $poster = $gen->create_and_enrol($course, 'student');
        $discussion = $gen->get_plugin_generator('mod_forum')->create_discussion(
            ['course' => $course->id, 'forum' => $forum->id, 'userid' => $teacher->id]
        );
        return [$forum, $poster, $discussion];
    }

    /**
     * M66: any BLOCK on a forum post holds it, its row hold with the reason and the request kept; a sign-up is refused.
     */
    public function test_any_block_on_a_forum_post_holds(): void {
        [$outcome, $id] = $this->act('/mod/forum/post.php', 'enforce', 403, 'BLOCK attack id=4');
        $this->assertSame(Guard::HOLD, $outcome);
        $row = log::get($id);
        $this->assertNotNull($row);
        $this->assertSame(['hold', ['id' => '4', 'reason' => 'attack']], [$row['verdict'], $row['reasons']]);
        $kept = log::kept_of($id);
        $this->assertNotNull($kept);
        $this->assertStringNotContainsString('secret-cookie', (string) json_encode($kept));
        [$refused] = $this->act('/login/signup.php', 'enforce', 403, 'BLOCK attack id=4');
        $this->assertSame(Guard::REFUSE, $refused);
        [$monitor] = $this->act('/mod/forum/post.php', 'monitor', 403, 'BLOCK attack id=4');
        $this->assertSame(Guard::PASS, $monitor);
    }

    /**
     * M67: Allow releases a held reply (made public) and a held discussion (its display period cleared), once each; a
     * post a teacher changed already is left as it is.
     */
    public function test_allow_releases_a_held_post(): void {
        global $DB;
        [$forum, $poster, $discussion] = $this->forum();
        $this->setUser($poster);
        [, $id] = $this->act('/mod/forum/post.php', 'enforce', 403, 'BLOCK attack id=4');
        hold::start($id);
        $reply = \mod_forum_external::add_discussion_post($discussion->firstpost, 'Re: hello', 'Lovely thread');
        $this->assertSame((int) $poster->id, (int) $DB->get_field('forum_posts', 'privatereplyto', ['id' => $reply['postid']]));
        $this->assertSame('post', log::held_of($id)[0] ?? null);
        hold::reset();
        $this->assertTrue(verdict::release($id));
        $this->assertSame(0, (int) $DB->get_field('forum_posts', 'privatereplyto', ['id' => $reply['postid']]));
        $this->assertTrue(log::get($id)['released']);
        $this->assertFalse(verdict::release($id));

        [, $id2] = $this->act('/mod/forum/post.php', 'enforce', 403, 'BLOCK attack id=4');
        hold::start($id2);
        $new = \mod_forum_external::add_discussion($forum->id, 'A question', 'Lovely course');
        hold::reset();
        $this->assertGreaterThan(0, (int) $DB->get_field('forum_discussions', 'timeend', ['id' => $new['discussionid']]));
        $this->assertTrue(verdict::release($id2));
        $this->assertSame(0, (int) $DB->get_field('forum_discussions', 'timeend', ['id' => $new['discussionid']]));

        [, $id3] = $this->act('/mod/forum/post.php', 'enforce', 403, 'BLOCK attack id=4');
        hold::start($id3);
        $other = \mod_forum_external::add_discussion($forum->id, 'Another', 'Lovely course');
        hold::reset();
        $DB->set_field('forum_discussions', 'timeend', 42, ['id' => $other['discussionid']]);
        $this->assertFalse(verdict::release($id3));
        $this->assertSame(42, (int) $DB->get_field('forum_discussions', 'timeend', ['id' => $other['discussionid']]));
    }

    /**
     * M68: every mark on a row with the kept request is sent by version 1, the core's bytes; a 503 is sent again by the
     * schedule; a row with no kept request sends nothing.
     */
    public function test_every_mark_is_sent(): void {
        [, $id] = $this->act('/mod/forum/post.php', 'enforce', 200, 'ALLOW id=2');
        $kept = log::kept_of($id);
        $this->assertNotNull($kept);
        $config = verdict::config();
        $this->assertInstanceOf(Config::class, $config);
        $t = self::recorder([self::declared(200, 'normal 1')]);
        $this->assertSame(Keyed::DECLARED, verdict::declare_mark($id, 'allowed', new Client($config, $t)));
        $this->assertSame(Keyed::DECLARED, verdict::declare_mark($id, 'spam', new Client($config, $t)));
        $this->assertSame((new Client($config, $t))->buildApiDeclare($kept, 'normal'), $t->sent[0]);
        $this->assertSame((new Client($config, $t))->buildApiDeclare($kept, 'spam'), $t->sent[1]);
        $this->assertNotNull(log::get($id)['declared_gmt']);

        [, $id2] = $this->act('/login/signup.php', 'enforce', 403, 'BLOCK attack id=9');
        $this->setAdminUser();
        log::mark($id2, 'allowed');
        $answers = self::recorder([new Head(503, 0), self::declared(200, 'normal 2')]);
        $this->assertSame(Keyed::DECLARE_LATER, verdict::declare_mark($id2, 'allowed', new Client($config, $answers)));
        $this->assertSame(1, verdict::resend_marks(new Client($config, $answers)));
        $this->assertSame($answers->sent[0], $answers->sent[1]);

        $old = log::write(0, 'enforce');
        $this->assertSame('not-kept', verdict::declare_mark($old, 'allowed', new Client($config, $t)));
        $this->assertCount(2, $t->sent);
    }
}
