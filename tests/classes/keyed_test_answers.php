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
 * A transport that records each request and gives its answers in turn (a head, or the reading of no answer), the last
 * one again after.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class keyed_test_answers implements TransportInterface {
    /** @var list<string> the requests sent */
    public array $sent = [];

    /** @var array<int, Head|string> the answers, in turn */
    private array $answers;

    /**
     * Give these answers in turn.
     *
     * @param array $answers The answers: each a head, or the reading of no answer.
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
     * @return Head|string
     */
    public function exchange(Config $config, string $request, float $deadline) {
        $this->sent[] = $request;
        return $this->answers[min(count($this->sent), count($this->answers)) - 1];
    }
}
