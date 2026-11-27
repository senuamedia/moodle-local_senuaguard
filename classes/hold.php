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
 * A spam verdict holds the post, never refuses the person (enforce mode and a spam verdict, the core's Guard::HOLD).
 *
 * Moodle's forum keeps no moderation queue. Its own states that keep a post from the forum's participants while the
 * forum's teachers still see it are used, each set as the post is created (the forum's own events, in the request the
 * post was judged in):
 * - a held reply is saved as a private reply to its own author (Moodle's private replies): its author sees it as
 *   posted, every other participant never sees it, and those with mod/forum:readprivatereplies (the course's teachers
 *   and managers by default) see it marked private and can delete it;
 * - a held new discussion has its display period ended (Moodle's timed posts, on by default): it is hidden from every
 *   participant without mod/forum:viewhiddentimedposts, never mailed, and listed for its author; the course's teachers
 *   see it, and release it by clearing its display period (Edit, Display period) or delete it. With timed posts off a
 *   held discussion stays visible.
 * The person sees Moodle's own outcome of a saved post; the review log keeps the row as "hold".
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hold {
    /** @var bool Whether this request's post is held. */
    private static bool $held = false;

    /** @var int The review log's row of the held post (0: none). */
    private static int $row = 0;

    /**
     * Hold this request's post (the gate, in enforce mode: a spam verdict, or any BLOCK on a forum post).
     *
     * @param int $row The post's review-log row (0: none), which keeps the held post so Allow can release it.
     */
    public static function start(int $row = 0): void {
        self::$held = true;
        self::$row = $row;
    }

    /**
     * Whether this request's post is held.
     *
     * @return bool
     */
    public static function held(): bool {
        return self::$held;
    }

    /**
     * Hold nothing (a new request's state; tests).
     */
    public static function reset(): void {
        self::$held = false;
        self::$row = 0;
    }

    /**
     * A forum post created: a held reply becomes a private reply to its own author (a discussion's first post is held
     * with its discussion, discussion_created).
     *
     * @param \mod_forum\event\post_created $event The forum's event.
     */
    public static function post_created(\mod_forum\event\post_created $event): void {
        global $DB;
        if (!self::$held) {
            return;
        }
        $post = $DB->get_record('forum_posts', ['id' => $event->objectid], 'id, parent, userid');
        if (!$post || (int) $post->parent === 0) {
            return;
        }
        $DB->set_field('forum_posts', 'privatereplyto', (int) $post->userid, ['id' => (int) $post->id]);
        if (self::$row > 0) {
            log::held(self::$row, 'post', (int) $post->id, (int) $post->userid);
        }
    }

    /**
     * A forum discussion created: a held one has its display period ended, the second before it was held.
     *
     * @param \mod_forum\event\discussion_created $event The forum's event.
     */
    public static function discussion_created(\mod_forum\event\discussion_created $event): void {
        global $DB;
        if (!self::$held) {
            return;
        }
        $end = time() - 1;
        $DB->set_field('forum_discussions', 'timeend', $end, ['id' => $event->objectid]);
        if (self::$row > 0) {
            log::held(self::$row, 'discussion', (int) $event->objectid, $end);
        }
    }
}
