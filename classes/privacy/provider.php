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

namespace local_senuaguard\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API: what the plugin keeps of a person, and what it sends.
 *
 * The review log is the plugin's only store of personal data. Its other tables hold refusals counted by the hour, the
 * reason and the surface, spent random nonces and running totals: nothing about a person. A row is a person's in three
 * ways: they posted it signed in (userid); it was posted before anyone signed in and its fields hold their email
 * address as a value (a sign-up or a forgotten-password request: WordPress's privacy tools find a commenter's rows by
 * address the same way); or they marked it in the dashboard (marked_by), which makes the mark theirs and the post not.
 * Export gives each person what is theirs; delete removes the rows they posted or that name them, and takes their name
 * off the marks they made (the marks stay, as the site's review). Rows naming no Moodle user are deleted by the daily
 * task after the retention setting. With a key, each judged post is sent to the Senua Guard API: the external location.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** The review log. */
    private const TABLE = 'local_senuaguard_log';

    /**
     * What the plugin keeps, and what it sends.
     *
     * @param collection $collection The collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(self::TABLE, [
            'created_gmt' => 'privacy:metadata:local_senuaguard_log:created_gmt',
            'surface' => 'privacy:metadata:local_senuaguard_log:surface',
            'target' => 'privacy:metadata:local_senuaguard_log:target',
            'postfields' => 'privacy:metadata:local_senuaguard_log:postfields',
            'visitor' => 'privacy:metadata:local_senuaguard_log:visitor',
            'user_agent' => 'privacy:metadata:local_senuaguard_log:user_agent',
            'userid' => 'privacy:metadata:local_senuaguard_log:userid',
            'token_age_ms' => 'privacy:metadata:local_senuaguard_log:token_age_ms',
            'gatemode' => 'privacy:metadata:local_senuaguard_log:gatemode',
            'verdict' => 'privacy:metadata:local_senuaguard_log:verdict',
            'confidence' => 'privacy:metadata:local_senuaguard_log:confidence',
            'reasons' => 'privacy:metadata:local_senuaguard_log:reasons',
            'mark' => 'privacy:metadata:local_senuaguard_log:mark',
            'marked_by' => 'privacy:metadata:local_senuaguard_log:marked_by',
            'marked_gmt' => 'privacy:metadata:local_senuaguard_log:marked_gmt',
            'declared_gmt' => 'privacy:metadata:local_senuaguard_log:declared_gmt',
            'keyed' => 'privacy:metadata:local_senuaguard_log:keyed',
        ], 'privacy:metadata:local_senuaguard_log');
        $collection->add_external_location_link('senuaguard', [
            'target' => 'privacy:metadata:senuaguard:target',
            'headers' => 'privacy:metadata:senuaguard:headers',
            'body' => 'privacy:metadata:senuaguard:body',
            'visitor' => 'privacy:metadata:senuaguard:visitor',
        ], 'privacy:metadata:senuaguard');
        return $collection;
    }

    /**
     * A person's email address, or an empty string.
     *
     * @param int $userid The person.
     * @return string
     */
    private static function email(int $userid): string {
        global $DB;
        $email = $DB->get_field('user', 'email', ['id' => $userid]);
        return is_string($email) ? trim($email) : '';
    }

    /**
     * The condition on a row's fields holding an email address as a value, and its parameter: the address quoted, as
     * the row's JSON holds a string, compared in lower case, so a longer address that ends in it is not taken for it.
     *
     * @param string $email The address (not empty).
     * @param string $col The fields' column.
     * @return array [string, array]
     */
    private static function naming(string $email, string $col = 'postfields'): array {
        global $DB;
        return [
            $DB->sql_position(':sgemail', 'LOWER(' . $col . ')') . ' > 0',
            ['sgemail' => '"' . \core_text::strtolower($email) . '"'],
        ];
    }

    /**
     * The condition on the review log (as l) that finds a person's rows, and its parameters: posted by them signed in,
     * naming them while no one was signed in, or marked by them.
     *
     * @param int $userid The person.
     * @return array [string, array]
     */
    private static function mine(int $userid): array {
        $where = ['l.userid = :sguser', 'l.marked_by = :sgmarker'];
        $params = ['sguser' => $userid, 'sgmarker' => $userid];
        $email = self::email($userid);
        if ($email !== '') {
            [$named, $more] = self::naming($email, 'l.postfields');
            $where[] = '(l.userid = 0 AND ' . $named . ')';
            $params += $more;
        }
        return ['(' . implode(' OR ', $where) . ')', $params];
    }

    /**
     * The contexts holding a person's rows: the system context, when there are any.
     *
     * @param int $userid The person.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        if ($userid <= 0) {
            return $list;
        }
        [$where, $params] = self::mine($userid);
        $list->add_from_sql(
            'SELECT ctx.id FROM {context} ctx WHERE ctx.contextlevel = :sglevel
            AND EXISTS (SELECT 1 FROM {' . self::TABLE . '} l WHERE ' . $where . ')',
            $params + ['sglevel' => CONTEXT_SYSTEM]
        );
        return $list;
    }

    /**
     * The people with rows in a context: who posted signed in, who marked, and whose email address a row posted while
     * no one was signed in holds as a value.
     *
     * @param userlist $userlist The list.
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;
        if ($userlist->get_context()->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        $userlist->add_from_sql('userid', 'SELECT userid FROM {' . self::TABLE . '} WHERE userid > 0', []);
        $userlist->add_from_sql('marked_by', 'SELECT marked_by FROM {' . self::TABLE . '} WHERE marked_by > 0', []);
        $quoted = $DB->sql_concat("'\"'", 'LOWER(u.email)', "'\"'");
        $userlist->add_from_sql(
            'id',
            'SELECT u.id FROM {user} u JOIN {' . self::TABLE . '} l ON l.userid = 0
                AND ' . $DB->sql_position($quoted, 'LOWER(l.postfields)') . " > 0
              WHERE u.deleted = 0 AND u.email <> ''",
            []
        );
    }

    /**
     * Export a person's rows: those they posted signed in (with the address and browser they posted from), those that
     * name them (their fields and verdict: the address and browser may be someone else's), and their marks (the mark
     * and when; the post is not theirs).
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_SYSTEM) {
                continue;
            }
            $posts = [];
            foreach ($DB->get_records(self::TABLE, ['userid' => $userid], 'id') as $r) {
                $posts[] = [
                    'received' => $r->created_gmt, 'surface' => $r->surface, 'form' => $r->target,
                    'fields' => json_decode((string) $r->postfields, true), 'address' => $r->visitor,
                    'browser' => $r->user_agent, 'verdict' => $r->verdict,
                    'confidence' => $r->confidence === null ? null : (float) $r->confidence, 'mark' => $r->mark,
                ];
            }
            $named = [];
            $email = self::email($userid);
            if ($email !== '') {
                [$cond, $params] = self::naming($email);
                foreach ($DB->get_records_select(self::TABLE, 'userid = 0 AND ' . $cond, $params, 'id') as $r) {
                    $named[] = [
                        'received' => $r->created_gmt, 'surface' => $r->surface, 'form' => $r->target,
                        'fields' => json_decode((string) $r->postfields, true), 'verdict' => $r->verdict,
                    ];
                }
            }
            $marks = [];
            $fields = 'id, created_gmt, target, mark, marked_gmt';
            foreach ($DB->get_records(self::TABLE, ['marked_by' => $userid], 'id', $fields) as $r) {
                $marks[] = ['received' => $r->created_gmt, 'form' => $r->target, 'mark' => $r->mark, 'marked' => $r->marked_gmt];
            }
            if (!$posts && !$named && !$marks) {
                continue;
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_senuaguard')],
                (object) ['posts' => $posts, 'named' => $named, 'marks' => $marks]
            );
        }
    }

    /**
     * Delete what is a person's: the rows they posted signed in or that name them, and their name on their marks.
     *
     * @param int $userid The person.
     */
    private static function forget(int $userid): void {
        global $DB;
        if ($userid <= 0) {
            return;
        }
        $DB->delete_records(self::TABLE, ['userid' => $userid]);
        $email = self::email($userid);
        if ($email !== '') {
            [$cond, $params] = self::naming($email);
            $DB->delete_records_select(self::TABLE, 'userid = 0 AND ' . $cond, $params);
        }
        $DB->set_field(self::TABLE, 'marked_by', 0, ['marked_by' => $userid]);
    }

    /**
     * Delete every person's data in a context: each person get_users_in_context finds, forgotten. Rows that name no
     * Moodle user are kept until the retention setting deletes them.
     *
     * @param \context $context The context.
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        $userlist = new userlist($context, 'local_senuaguard');
        self::get_users_in_context($userlist);
        foreach ($userlist->get_userids() as $userid) {
            self::forget((int) $userid);
        }
    }

    /**
     * Delete a person's data.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel === CONTEXT_SYSTEM) {
                self::forget((int) $contextlist->get_user()->id);
            }
        }
    }

    /**
     * Delete several people's data.
     *
     * @param approved_userlist $userlist The approved people.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_context()->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            self::forget((int) $userid);
        }
    }
}
