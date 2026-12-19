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
 * The hooks and the daily task (CHECKS.md M19): what db/hooks.php and db/tasks.php register, Moodle's command line
 * left alone by both hooks, and the purge task's run.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\hook_callbacks
 * @covers     \local_senuaguard\task\purge
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\hook_callbacks::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\task\purge::class)]
final class hooks_test extends \advanced_testcase {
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
     * The plugin's directory.
     *
     * @return string
     */
    private function dir(): string {
        return (string) \core_component::get_component_directory('local_senuaguard');
    }

    /**
     * The gate runs after Moodle's setup at priority 1000, before any page's own code; the page script with the head.
     */
    public function test_hooks_registered(): void {
        $callbacks = [];
        require($this->dir() . '/db/hooks.php');
        $byhook = [];
        foreach ($callbacks as $c) {
            $byhook[$c['hook']] = $c;
        }
        $this->assertCount(2, $byhook);
        $after = $byhook[\core\hook\after_config::class] ?? null;
        $this->assertNotNull($after);
        $this->assertSame([hook_callbacks::class, 'after_config'], $after['callback']);
        $this->assertSame(1000, $after['priority']);
        $head = $byhook[\core\hook\output\before_standard_head_html_generation::class] ?? null;
        $this->assertNotNull($head);
        $this->assertSame([hook_callbacks::class, 'before_standard_head_html'], $head['callback']);
        $this->assertIsCallable($after['callback']);
        $this->assertIsCallable($head['callback']);
    }

    /**
     * The purge is a daily task at 03:00 (a random minute), known to Moodle's task manager, and runs the log's purge;
     * the marks Senua Guard has not taken are sent again by an hourly task (CLI-18, M30).
     */
    public function test_purge_task(): void {
        global $DB;
        $tasks = [];
        require($this->dir() . '/db/tasks.php');
        $this->assertCount(2, $tasks);
        $this->assertSame(\local_senuaguard\task\purge::class, $tasks[0]['classname']);
        $this->assertSame(['R', '3', '*', '*', '*'], [$tasks[0]['minute'], $tasks[0]['hour'], $tasks[0]['day'],
            $tasks[0]['month'], $tasks[0]['dayofweek']]);
        $this->assertSame(\local_senuaguard\task\resend_marks::class, $tasks[1]['classname']);
        $this->assertSame(['R', '*', '*', '*', '*'], [$tasks[1]['minute'], $tasks[1]['hour'], $tasks[1]['day'],
            $tasks[1]['month'], $tasks[1]['dayofweek']]);
        $resend = \core\task\manager::get_scheduled_task(\local_senuaguard\task\resend_marks::class);
        $this->assertInstanceOf(\local_senuaguard\task\resend_marks::class, $resend);
        $this->assertSame(get_string('taskresendmarks', 'local_senuaguard'), $resend->get_name());
        $task = \core\task\manager::get_scheduled_task(\local_senuaguard\task\purge::class);
        $this->assertInstanceOf(\local_senuaguard\task\purge::class, $task);
        $this->assertSame(get_string('taskpurge', 'local_senuaguard'), $task->get_name());
        $DB->insert_record('local_senuaguard_log', (object) [
            'created_gmt' => gmdate('Y-m-d H:i:s', time() - 200 * DAYSECS), 'surface' => 'login', 'target' => '/login/index.php',
            'postfields' => '{}',
        ]);
        $task->execute();
        $this->assertSame(0, $DB->count_records('local_senuaguard_log'));
    }

    /**
     * On Moodle's command line (cron, the upgrade, these tests) neither hook acts: no post is gated, counted or written,
     * and no script is added to a page.
     */
    public function test_command_line_left_alone(): void {
        global $DB, $PAGE;
        $this->assertTrue(defined('CLI_SCRIPT') && CLI_SCRIPT);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/moodle/login/index.php';
        $_POST = ['username' => 'e2e'];
        hook_callbacks::after_config(new \core\hook\after_config());
        $this->assertSame(0, $DB->count_records('local_senuaguard_log'));
        $this->assertSame(0, $DB->count_records('local_senuaguard_count'));
        $this->assertSame(0, $DB->count_records('local_senuaguard_refusals'));
        $hook = new \core\hook\output\before_standard_head_html_generation($PAGE->get_renderer('core'));
        hook_callbacks::before_standard_head_html($hook);
        $this->assertSame('', $hook->get_output());
    }

    /**
     * CR-3 (senuaguard COVERAGE_REVIEW_CHANGES): the page script in the head of a page for someone the lock covers, and
     * none for a signed-in person while the "gate signed-in users" setting is off. The head hook itself adds nothing on
     * the command line, where PHPUnit runs (test_command_line_left_alone), so what it adds on a page is read here.
     */
    public function test_page_script_where_the_lock_is(): void {
        set_config('mode', 'monitor', 'local_senuaguard');
        $head = function (): string {
            return hook_callbacks::page_script();
        };
        $this->setUser(0);
        $this->assertStringContainsString('window.senuaGuard', $head());
        $this->setGuestUser();
        $this->assertStringContainsString('window.senuaGuard', $head());
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('', $head());
        set_config('gateloggedin', 1, 'local_senuaguard');
        $this->assertStringContainsString('window.senuaGuard', $head());
    }
}
