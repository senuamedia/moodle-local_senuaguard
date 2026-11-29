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
 * A spam verdict holds the forum post, never refuses the person.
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
 * A spam verdict holds the post (CHECKS.md M34): in enforce mode a forum post judged "BLOCK spam" is held (a reply as a
 * private reply to its own author, a new discussion with its display period ended), never refused; every other block
 * is refused as before; monitor mode acts on nothing.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\hold
 * @covers     \local_senuaguard\verdict
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\hold::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
final class hold_test extends \advanced_testcase {
    /** @var \ArrayObject<int, callable> the monitor asks deferred by the flow */
    private \ArrayObject $deferred;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        require_once($CFG->dirroot . '/mod/forum/externallib.php');
        $this->deferred = new \ArrayObject();
        hold::reset();
    }

    protected function tearDown(): void {
        hold::reset();
        parent::tearDown();
    }

    /**
     * Judge a forum post on a new row in $mode over a transport answering $status and $line.
     *
     * @param string $mode The mode.
     * @param int $status The answer's status.
     * @param string $line The answer's verdict line.
     * @param string $uri The post's address (the forum's by default).
     * @return array{0: string, 1: int, 2: TransportInterface} The outcome, the row, the transport.
     */
    private function act(string $mode, int $status, string $line, string $uri = '/mod/forum/post.php'): array {
        // The post's address: the forum's (a post Moodle can hold, 0.3.0), or another form's.
        $_SERVER['REQUEST_URI'] = $uri;
        set_config('mode', $mode, 'local_senuaguard');
        set_config('key', 'test-key', 'local_senuaguard');
        $config = verdict::config();
        $this->assertNotNull($config);
        $transport = self::transport($status, $line);
        $deferred = $this->deferred;
        $defer = static function (callable $task) use ($deferred): void {
            $deferred->append($task);
        };
        $guard = new Guard($config, new counters(), new Client($config, $transport), $defer);
        $request = new VisitorRequest('POST', '/mod/forum/post.php', [
            ['Host', 'school.example'],
            ['Content-Type', 'application/x-www-form-urlencoded'],
        ], 'reply=1&message%5Btext%5D=Buy+cheap+pills', '203.0.113.7');
        $request->text = 'Buy cheap pills';
        $id = log::write(0, $mode);
        return [verdict::act($id, $guard, $request), $id, $transport];
    }

    /**
     * A transport that answers every exchange with $status and $line and records each request in its $sent.
     *
     * @param int $status The status.
     * @param string $line The verdict line.
     * @return TransportInterface
     */
    private static function transport(int $status, string $line): TransportInterface {
        return new class ($status, $line) implements TransportInterface {
            /** @var list<string> the requests sent */
            public array $sent = [];

            /** @var Head the answer */
            private Head $answer;

            /**
             * Answer with a status and a verdict line.
             *
             * @param int $status The status.
             * @param string $line The verdict line.
             */
            public function __construct(int $status, string $line) {
                $this->answer = new Head($status, 0);
                $this->answer->verdict = $line;
            }

            /**
             * Record the request and answer.
             *
             * @param Config $config The configuration.
             * @param string $request The request's bytes.
             * @param float $deadline The deadline.
             * @return Head
             */
            public function exchange(Config $config, string $request, float $deadline): Head {
                $this->sent[] = $request;
                return $this->answer;
            }
        };
    }

    /**
     * A row's verdict, reasons and mode.
     *
     * @param int $id The row.
     * @return array{0: string, 1: mixed, 2: string}
     */
    private function read(int $id): array {
        $r = log::get($id);
        $this->assertNotNull($r);
        return [(string) $r['verdict'], $r['reasons'], (string) $r['mode']];
    }

    /**
     * A course with a forum, its teacher, a student who posts and another student, and a discussion the teacher began.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass, 3: \stdClass, 4: \stdClass, 5: \stdClass}
     *     The forum, its course module, the teacher, the poster, the other student, the discussion.
     */
    private function forum(): array {
        set_config('forum_enabletimedposts', 1);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $forum = $gen->create_module('forum', ['course' => $course->id, 'type' => 'general']);
        $cm = get_coursemodule_from_instance('forum', $forum->id);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $poster = $gen->create_and_enrol($course, 'student');
        $other = $gen->create_and_enrol($course, 'student');
        $discussion = $gen->get_plugin_generator('mod_forum')->create_discussion(
            ['course' => $course->id, 'forum' => $forum->id, 'userid' => $teacher->id]
        );
        return [$forum, $cm, $teacher, $poster, $other, $discussion];
    }

    /**
     * Enforce: a spam verdict is HOLD, never refused; its row is "hold"; asked, hold and held are counted.
     */
    public function test_enforce_holds_a_spam_verdict(): void {
        [$outcome, $id, $transport] = $this->act('enforce', 403, 'BLOCK spam id=7');
        $this->assertSame(Guard::HOLD, $outcome);
        $this->assertStringContainsString("\r\nX-Senua-Text: Buy+cheap+pills\r\n", $transport->sent[0]);
        $this->assertSame(['hold', ['id' => '7', 'reason' => 'spam'], 'enforce'], $this->read($id));
        $counts = log::counts();
        $this->assertSame(
            [1, 1, 1, 0],
            [$counts['asked'] ?? 0, $counts['hold'] ?? 0, $counts['held'] ?? 0, $counts['enforced'] ?? 0]
        );
        // The gate holds the post on HOLD, and holds nothing on PASS.
        $act = new \ReflectionMethod(gate::class, 'act');
        $act->invoke(null, Guard::PASS);
        $this->assertFalse(hold::held());
        $act->invoke(null, Guard::HOLD);
        $this->assertTrue(hold::held());
    }

    /**
     * A held reply is a private reply to its own author: seen by its author and the teacher, never by another student.
     */
    public function test_a_held_reply_is_kept_from_the_participants(): void {
        global $DB;
        [$forum, $cm, $teacher, $poster, $other, $discussion] = $this->forum();
        $this->setUser($poster);
        hold::start();
        $held = \mod_forum_external::add_discussion_post($discussion->firstpost, 'Re: hello', 'Buy cheap pills');
        $post = $DB->get_record('forum_posts', ['id' => $held['postid']], '*', MUST_EXIST);
        $this->assertSame((int) $poster->id, (int) $post->privatereplyto);
        $d = $DB->get_record('forum_discussions', ['id' => $discussion->id], '*', MUST_EXIST);
        // Moodle reads a private reply's viewer from the session's user, so each viewer is signed in to look.
        foreach ([[$poster, true], [$teacher, true], [$other, false]] as [$viewer, $sees]) {
            $this->setUser($viewer);
            $this->assertSame($sees, forum_user_can_see_post($forum, $d, $post, $viewer, $cm, false));
        }
        $this->setUser($poster);
        // The discussion itself is untouched.
        $this->assertSame(0, (int) $d->timeend);
        // A reply in a request that is not held is public.
        hold::reset();
        $public = \mod_forum_external::add_discussion_post($discussion->firstpost, 'Re: hello', 'Thanks, useful');
        $this->assertSame(0, (int) $DB->get_field('forum_posts', 'privatereplyto', ['id' => $public['postid']]));
    }

    /**
     * A held new discussion has its display period ended: the teacher sees it, another student does not.
     */
    public function test_a_held_discussion_is_kept_from_the_participants(): void {
        global $DB;
        [$forum, $cm, $teacher, $poster, $other] = $this->forum();
        $context = \context_module::instance($cm->id);
        $this->setUser($poster);
        hold::start();
        $held = \mod_forum_external::add_discussion($forum->id, 'Cheap pills', 'Buy cheap pills');
        $d = $DB->get_record('forum_discussions', ['id' => $held['discussionid']], '*', MUST_EXIST);
        $this->assertGreaterThan(0, (int) $d->timeend);
        $this->assertLessThan(time(), (int) $d->timeend);
        $this->assertFalse(forum_user_can_see_timed_discussion($d, $other, $context));
        $this->assertTrue(forum_user_can_see_timed_discussion($d, $teacher, $context));
        // Its first post is not made a private reply.
        $this->assertSame(0, (int) $DB->get_field('forum_posts', 'privatereplyto', ['id' => $d->firstpost]));
        hold::reset();
        $public = \mod_forum_external::add_discussion($forum->id, 'A question', 'When is the test?');
        $this->assertSame(0, (int) $DB->get_field('forum_discussions', 'timeend', ['id' => $public['discussionid']]));
    }

    /**
     * Enforce (0.3.0, M66 amending M34): Shield's own block, and a block with any other reason, hold a forum post and
     * refuse a sign-up as before.
     */
    public function test_every_other_block_holds_a_forum_post_and_refuses_a_signup(): void {
        foreach (['BLOCK id=8', 'BLOCK scam id=4', 'BLOCK Spam id=4'] as $line) {
            [$outcome, $id] = $this->act('enforce', 403, $line);
            $this->assertSame(Guard::HOLD, $outcome, $line);
            $this->assertSame('hold', $this->read($id)[0], $line);
            [$outcome, $id] = $this->act('enforce', 403, $line, '/login/signup.php');
            $this->assertSame(Guard::REFUSE, $outcome, $line);
            $this->assertSame('block', $this->read($id)[0], $line);
        }
        hold::reset();
        [$outcome] = $this->act('enforce', 200, 'ALLOW id=3');
        $this->assertSame(Guard::PASS, $outcome);
        $config = verdict::config();
        $this->assertNotNull($config);
        $guard = new Guard($config, new counters(), new Client($config, self::transport(403, 'BLOCK spam id=7')));
        $this->assertFalse(verdict::judge(0, $guard, new VisitorRequest('POST', '/mod/forum/post.php', [], '', '203.0.113.7')));
        $this->assertFalse(hold::held());
    }

    /**
     * Monitor: nothing is acted on; the ask after the response keeps the row as "hold" in monitor mode.
     */
    public function test_monitor_is_unchanged(): void {
        [$outcome, $id, $transport] = $this->act('monitor', 403, 'BLOCK spam id=9');
        $this->assertSame(Guard::PASS, $outcome);
        $this->assertCount(0, $transport->sent);
        $this->assertCount(1, $this->deferred);
        $task = $this->deferred[0];
        $task();
        $this->assertSame(['hold', ['id' => '9', 'reason' => 'spam'], 'monitor'], $this->read($id));
    }

    /**
     * The review log's list counts held posts apart and filters them; the report's periods count them.
     */
    public function test_the_log_counts_holds(): void {
        [, $id] = $this->act('enforce', 403, 'BLOCK spam id=7');
        $this->act('enforce', 403, 'BLOCK id=8', '/login/signup.php');
        $this->assertSame(1, log::page([])['counts']['hold']);
        $this->assertSame([$id], array_column(log::page(['verdict' => 'hold'])['rows'], 'id'));
        $this->assertSame(1, array_sum(array_column(log::report([])['periods'], 'hold')));
    }
}
