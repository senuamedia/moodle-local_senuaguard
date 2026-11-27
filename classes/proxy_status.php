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

use local_senuaguard\local\guard\ProxyStatus;

/**
 * A proxy or CDN in front of the site that Moodle has not been told about, said to the owner on the settings page.
 *
 * The plugin reads the visitor's address as Moodle reports it (getremoteaddr) and never from a request field: a
 * visitor can write any field. Behind a proxy Moodle has not been told to read, that address is the proxy's for every
 * visitor, and a form's unlock, tied to the address that opened it, fails whenever the proxy's own address differs
 * between opening a form and sending it. The owner's own request for the settings page is read by the bundled core's
 * one reader: when it carries a field a proxy writes for the visitor's address, and no address in any such field is
 * the one Moodle reads, the page says so, with what to set. No field is believed and nothing is stored.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class proxy_status {
    /** The id of the settings page's line about the proxy. */
    public const ELEMENT = 'senua-guard-proxy-status';

    /**
     * The sentence for a request, or '' when it shows no such proxy.
     *
     * @param array $server The request, as $_SERVER holds it.
     * @param string $visitor The address Moodle reads for this request's visitor.
     * @return string
     */
    public static function sentence(array $server, string $visitor): string {
        $seen = ProxyStatus::seen($server, $visitor);
        if ($seen === null) {
            return '';
        }
        return get_string('proxyseen', 'local_senuaguard', (object) [
            'field' => $seen[0],
            'value' => \core_text::substr($seen[1], 0, 200),
            'visitor' => $seen[2],
        ]);
    }

    /**
     * The settings page's line about the proxy for the current request: a list item with the id
     * senua-guard-proxy-status in Moodle's warning alert, or nothing.
     *
     * @return string The item's HTML, '' for none.
     */
    public static function summary_item(): string {
        $sentence = self::sentence($_SERVER, gate::visitor());
        if ($sentence === '') {
            return '';
        }
        return \html_writer::tag('li', s($sentence), ['id' => self::ELEMENT, 'class' => 'alert alert-warning', 'role' => 'status']);
    }
}
