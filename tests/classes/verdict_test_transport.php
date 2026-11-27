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

namespace local_senuaguard\tests;

use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\Head;
use local_senuaguard\local\guard\TransportInterface;

/**
 * A transport that answers every exchange the same way and records it.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verdict_test_transport implements TransportInterface {
    /** @var list<string> the requests sent */
    public array $sent = [];

    /** @var Head|string the answer: a head, or an unjudged reading */
    private Head|string $answer;

    /**
     * Answer with a status and a verdict line, or with a reading for a failure.
     *
     * @param int|string $status A status, or an unjudged reading.
     * @param string|null $line The verdict line.
     */
    public function __construct(int|string $status, ?string $line) {
        if (is_string($status)) {
            $this->answer = $status;
            return;
        }
        $h = new Head($status, 0);
        $h->verdict = $line;
        $this->answer = $h;
    }

    /**
     * Record the request and answer.
     *
     * @param Config $config The configuration.
     * @param string $request The request's bytes.
     * @param float $deadline The deadline.
     * @return Head|string
     */
    public function exchange(Config $config, string $request, float $deadline) {
        $this->sent[] = $request;
        return $this->answer;
    }
}
