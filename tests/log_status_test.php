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
 * A review log that cannot be written is said to the owner: the post is not stopped (the write gives no row and throws
 * nothing), the time is remembered in the plugin's settings and said on the settings page, and both go when a row is
 * written again.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\log
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\log::class)]
final class log_status_test extends \advanced_testcase {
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
     * A failed write is remembered and said until a row is written again. The row the table refuses carries a mode
     * longer than its column, as a missing table or a full disk refuses every row.
     */
    public function test_a_failed_write_is_said_until_a_row_is_written(): void {
        $this->assertSame(0, log::failed_since(), 'nothing remembered on a working log');
        $this->assertSame('', log::failed_item(), 'no line on a working log');

        $this->assertSame(0, log::write(0, str_repeat('x', 300)), 'no row, and nothing thrown at the visitor');
        $since = log::failed_since();
        $this->assertGreaterThan(0, $since, 'the failure is remembered');
        $this->assertSame((string) $since, get_config('local_senuaguard', log::FAILED), 'as the time it was first seen');
        $item = log::failed_item();
        $this->assertStringStartsWith('<li id="senua-guard-log-status" class="alert alert-danger" role="alert">', $item);
        $this->assertStringContainsString('Senua Guard could not write to its review log.', html_entity_decode(strip_tags($item)));

        $this->assertSame(0, log::write(0, str_repeat('x', 300)));
        $this->assertSame($since, log::failed_since(), 'a second failure keeps the first time');

        $this->assertGreaterThan(0, log::write(0, 'monitor'), 'a row is written again');
        $this->assertSame(0, log::failed_since());
        $this->assertFalse(get_config('local_senuaguard', log::FAILED), 'the settings keep nothing of it');
        $this->assertSame('', log::failed_item(), 'the line is gone');
    }
}
