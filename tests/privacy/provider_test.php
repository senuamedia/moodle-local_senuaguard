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
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

global $CFG;
if (!class_exists(\core_privacy\tests\provider_testcase::class)) {
    require_once($CFG->dirroot . '/privacy/tests/provider_testcase.php');
}

/**
 * The privacy provider (CHECKS.md M18): what it declares, and whose rows it finds, exports and deletes.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\privacy\provider
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\privacy\provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass posts signed in */
    private \stdClass $poster;

    /** @var \stdClass named by email in a post sent before signing in */
    private \stdClass $named;

    /** @var \stdClass marks posts in the dashboard */
    private \stdClass $marker;

    /** @var \stdClass has nothing in the log */
    private \stdClass $nobody;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->poster = $gen->create_user(['email' => 'poster@example.com']);
        $this->named = $gen->create_user(['email' => 'named.person@example.com']);
        $this->marker = $gen->create_user(['email' => 'marker@example.com']);
        $this->nobody = $gen->create_user(['email' => 'nobody@example.com']);
    }

    /**
     * A review-log row as the plugin keeps one.
     *
     * @param int $userid The signed-in poster, 0 for none.
     * @param array $fields The fields kept.
     * @param int $markedby Who marked it, 0 for no one.
     * @return int
     */
    private function row(int $userid, array $fields, int $markedby = 0): int {
        global $DB;
        return (int) $DB->insert_record('local_senuaguard_log', (object) [
            'created_gmt' => gmdate('Y-m-d H:i:s'),
            'surface' => $userid ? 'forum' : 'registration',
            'target' => $userid ? '/mod/forum/post.php' : '/login/signup.php',
            'postfields' => json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'visitor' => '203.0.113.7',
            'user_agent' => 'Mozilla/5.0 (test)',
            'userid' => $userid,
            'token_age_ms' => 1200,
            'gatemode' => 'monitor',
            'verdict' => 'allow',
            'mark' => $markedby ? 'spam' : 'none',
            'marked_by' => $markedby,
            'marked_gmt' => $markedby ? gmdate('Y-m-d H:i:s') : null,
        ]);
    }

    /**
     * The rows of each kind: the poster's own (one marked by the marker), one naming the named person by their address
     * in another case, one naming a longer address that ends in theirs, and one naming no one.
     *
     * @return array<string, int>
     */
    private function rows(): array {
        return [
            'posted' => $this->row((int) $this->poster->id, ['message' => 'hello']),
            'marked' => $this->row((int) $this->poster->id, ['message' => 'buy now'], (int) $this->marker->id),
            'named' => $this->row(0, ['email' => 'Named.Person@Example.com', 'password' => '[not kept]']),
            'longer' => $this->row(0, ['email' => 'xnamed.person@example.com']),
            'anonymous' => $this->row(0, ['email' => 'stranger@example.com']),
        ];
    }

    /**
     * The system context's id as a list, or none.
     *
     * @param int $userid The person.
     * @return array
     */
    private function contexts(int $userid): array {
        return array_map('intval', provider::get_contexts_for_userid($userid)->get_contextids());
    }

    /**
     * What an export for a person gives, as plain arrays (null when nothing is exported).
     *
     * @param \stdClass $user The person.
     * @return array|null
     */
    private function exported(\stdClass $user): ?array {
        writer::reset();
        $system = \context_system::instance();
        provider::export_user_data(new approved_contextlist($user, 'local_senuaguard', [$system->id]));
        $w = writer::with_context($system);
        if (!$w->has_any_data()) {
            return null;
        }
        return json_decode(json_encode($w->get_data([get_string('pluginname', 'local_senuaguard')])), true);
    }

    /**
     * The ids of the rows left.
     *
     * @return array
     */
    private function left(): array {
        global $DB;
        return array_map('intval', array_keys($DB->get_records('local_senuaguard_log', null, 'id', 'id')));
    }

    /**
     * The metadata names every column of the review log but its id, each with its string, and the API as an external
     * location with what is sent; Moodle's own check finds the component compliant.
     */
    public function test_metadata(): void {
        global $DB;
        $items = provider::get_metadata(new collection('local_senuaguard'))->get_collection();
        $tables = array_values(array_filter($items, function ($i): bool {
            return $i instanceof database_table;
        }));
        $external = array_values(array_filter($items, function ($i): bool {
            return $i instanceof external_location;
        }));
        $this->assertCount(1, $tables);
        $this->assertCount(1, $external);
        $this->assertSame('local_senuaguard_log', $tables[0]->get_name());
        $declared = array_keys($tables[0]->get_privacy_fields());
        $columns = array_values(array_diff(array_keys($DB->get_columns('local_senuaguard_log')), ['id']));
        sort($declared);
        sort($columns);
        $this->assertSame($columns, $declared);
        $this->assertSame('senuaguard', $external[0]->get_name());
        $this->assertSame(['target', 'headers', 'body', 'visitor'], array_keys($external[0]->get_privacy_fields()));
        $strings = get_string_manager();
        foreach ([$tables[0], $external[0]] as $item) {
            $this->assertTrue($strings->string_exists($item->get_summary(), 'local_senuaguard'), $item->get_summary());
            foreach ($item->get_privacy_fields() as $field => $string) {
                $this->assertTrue($strings->string_exists($string, 'local_senuaguard'), $field);
            }
        }
        $this->assertTrue((new \core_privacy\manager())->component_is_compliant('local_senuaguard'));
    }

    /**
     * The system context holds the rows of who posted signed in, who is named by address and who marked; nobody else.
     */
    public function test_contexts_for_userid(): void {
        $this->rows();
        $system = [(int) \context_system::instance()->id];
        $this->assertSame($system, $this->contexts((int) $this->poster->id));
        $this->assertSame($system, $this->contexts((int) $this->named->id));
        $this->assertSame($system, $this->contexts((int) $this->marker->id));
        $this->assertSame([], $this->contexts((int) $this->nobody->id));
        $this->assertSame([], $this->contexts(0));
    }

    /**
     * The people in the system context are the poster, the named person and the marker; no one is in a course's.
     */
    public function test_users_in_context(): void {
        $this->rows();
        $list = new userlist(\context_system::instance(), 'local_senuaguard');
        provider::get_users_in_context($list);
        $ids = array_map('intval', $list->get_userids());
        sort($ids);
        $want = [(int) $this->poster->id, (int) $this->named->id, (int) $this->marker->id];
        sort($want);
        $this->assertSame($want, $ids);
        $course = $this->getDataGenerator()->create_course();
        $list = new userlist(\context_course::instance($course->id), 'local_senuaguard');
        provider::get_users_in_context($list);
        $this->assertSame([], $list->get_userids());
    }

    /**
     * Each person's export: the poster's posts with their address and browser; the named person's row with its fields
     * and no address or browser; the marker's marks with no fields; nothing for anyone else.
     */
    public function test_export(): void {
        $this->rows();
        $poster = $this->exported($this->poster);
        $this->assertNotNull($poster);
        $this->assertCount(2, $poster['posts']);
        $this->assertSame(['message' => 'hello'], $poster['posts'][0]['fields']);
        $this->assertSame(['203.0.113.7', 'Mozilla/5.0 (test)', 'forum'], [
            $poster['posts'][0]['address'], $poster['posts'][0]['browser'], $poster['posts'][0]['surface'],
        ]);
        $this->assertSame([], $poster['named']);
        $this->assertSame([], $poster['marks']);

        $named = $this->exported($this->named);
        $this->assertNotNull($named);
        $this->assertSame([], $named['posts']);
        $this->assertCount(1, $named['named']);
        $this->assertSame('Named.Person@Example.com', $named['named'][0]['fields']['email']);
        $this->assertSame('[not kept]', $named['named'][0]['fields']['password']);
        $this->assertArrayNotHasKey('address', $named['named'][0]);
        $this->assertArrayNotHasKey('browser', $named['named'][0]);

        $marker = $this->exported($this->marker);
        $this->assertNotNull($marker);
        $this->assertSame([], $marker['posts']);
        $this->assertCount(1, $marker['marks']);
        $this->assertSame('spam', $marker['marks'][0]['mark']);
        $this->assertArrayNotHasKey('fields', $marker['marks'][0]);

        $this->assertNull($this->exported($this->nobody));
    }

    /**
     * Deleting one person: the poster's rows go; the named person's row goes and the longer address's stays; the
     * marker's mark stays with no one's name on it.
     */
    public function test_delete_for_user(): void {
        global $DB;
        $rows = $this->rows();
        $system = \context_system::instance();
        provider::delete_data_for_user(new approved_contextlist($this->marker, 'local_senuaguard', [$system->id]));
        $this->assertCount(5, $this->left());
        $this->assertSame(['spam', 0], [
            $DB->get_field('local_senuaguard_log', 'mark', ['id' => $rows['marked']]),
            (int) $DB->get_field('local_senuaguard_log', 'marked_by', ['id' => $rows['marked']]),
        ]);
        provider::delete_data_for_user(new approved_contextlist($this->named, 'local_senuaguard', [$system->id]));
        $this->assertSame([$rows['posted'], $rows['marked'], $rows['longer'], $rows['anonymous']], $this->left());
        provider::delete_data_for_user(new approved_contextlist($this->poster, 'local_senuaguard', [$system->id]));
        $this->assertSame([$rows['longer'], $rows['anonymous']], $this->left());
        provider::delete_data_for_user(new approved_contextlist($this->nobody, 'local_senuaguard', [$system->id]));
        $this->assertSame([$rows['longer'], $rows['anonymous']], $this->left());
    }

    /**
     * Deleting a list of people takes only theirs; a course context deletes nothing.
     */
    public function test_delete_for_users(): void {
        global $DB;
        $rows = $this->rows();
        $course = $this->getDataGenerator()->create_course();
        $ids = [(int) $this->poster->id, (int) $this->named->id, (int) $this->marker->id];
        provider::delete_data_for_users(new approved_userlist(\context_course::instance($course->id), 'local_senuaguard', $ids));
        $this->assertCount(5, $this->left());
        $ids = [(int) $this->named->id, (int) $this->marker->id];
        provider::delete_data_for_users(new approved_userlist(\context_system::instance(), 'local_senuaguard', $ids));
        $this->assertSame([$rows['posted'], $rows['marked'], $rows['longer'], $rows['anonymous']], $this->left());
        $this->assertSame(0, (int) $DB->get_field('local_senuaguard_log', 'marked_by', ['id' => $rows['marked']]));
    }

    /**
     * Deleting everyone's data in the system context leaves only the rows that name no Moodle user, unmarked by anyone;
     * a course context deletes nothing.
     */
    public function test_delete_for_all_users(): void {
        global $DB;
        $rows = $this->rows();
        $course = $this->getDataGenerator()->create_course();
        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));
        $this->assertCount(5, $this->left());
        provider::delete_data_for_all_users_in_context(\context_system::instance());
        $this->assertSame([$rows['longer'], $rows['anonymous']], $this->left());
        $this->assertSame(0, $DB->count_records_select('local_senuaguard_log', 'marked_by > 0'));
    }
}
