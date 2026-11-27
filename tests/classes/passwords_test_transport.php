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
 * A transport that records each request and answers ALLOW.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class passwords_test_transport implements TransportInterface {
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
}
