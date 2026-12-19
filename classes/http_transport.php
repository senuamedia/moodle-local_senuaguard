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

use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\PlatformHttp;
use local_senuaguard\local\guard\Reading;
use local_senuaguard\local\guard\TransportInterface;

/**
 * How the plugin asks Senua Guard: Moodle's own curl class.
 *
 * Every request to Senua Guard (a verdict, asked now or after the response; the keyed request; an administrator's mark)
 * is sent with Moodle's \curl, so the site's proxy settings (Site administration, Server, HTTP) and its blocked hosts and
 * ports apply to it. The bundled core builds the request as the contract says (CONTRACT.md); this sends it and reads the
 * answer's status and Senua Guard's fields. Through \curl's own options (setopt) the contract's needs are set back: the
 * address as built, exactly the built request's fields in their order, the wait left before the bound in milliseconds;
 * a redirect is never followed (senuaguard docs/CLIENT_FEEDBACK_CHANGES.md FB-4); the server's certificate and name are
 * verified, which \curl leaves off by default.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class http_transport implements TransportInterface {
    /**
     * A transport over \curl.
     *
     * @param \Closure|null $curl How the client is made (tests): a \curl or a stand-in with its methods. Else \curl's.
     */
    public function __construct(
        /** @var \Closure|null How the client is made. */
        private readonly ?\Closure $curl = null
    ) {
    }

    /**
     * Send the request and read the answer's head.
     *
     * @param Config $config The configuration.
     * @param string $request The request as the bundled core built it.
     * @param float $deadline The microtime(true) by which the exchange ends.
     * @return \local_senuaguard\local\guard\Head|string The answer's head, or the unjudged reading of the failure.
     */
    public function exchange(Config $config, string $request, float $deadline) {
        global $CFG;
        $parts = PlatformHttp::parts($request);
        if ($parts === null) {
            return Reading::UNJUDGED_CONNECT;
        }
        if ($deadline - microtime(true) <= 0) {
            return Reading::UNJUDGED_TIMEOUT;
        }
        [$method, $target, $fields, $body] = $parts;
        if ($method !== 'POST') {
            // The core sends Senua Guard nothing but POSTs (the gate judges posts; marks and the keyed request are posts).
            return Reading::UNJUDGED_CONNECT;
        }
        $url = PlatformHttp::url($config, $target);
        require_once($CFG->libdir . '/filelib.php');
        $curl = $this->curl !== null ? ($this->curl)() : new \curl();
        // Moodle's \curl leaves the server's certificate unverified unless told (its resetopt sets
        // CURLOPT_SSL_VERIFYPEER to 0): Senua Guard's certificate and name are checked, as the contract's TLS requires.
        $curl->setopt(PlatformHttp::curlOptionsByName($url, $fields, $deadline)
            + ['CURLOPT_MAXREDIRS' => 0, 'CURLOPT_SSL_VERIFYPEER' => 1, 'CURLOPT_SSL_VERIFYHOST' => 2]);
        $curl->post($url, $body);
        $errno = (int) $curl->get_errno();
        if ($errno !== 0 || !empty($curl->error)) {
            return PlatformHttp::failure((string) $curl->error, $deadline, $errno);
        }
        $info = $curl->get_info();
        $got = [];
        foreach ((array) $curl->getResponse() as $name => $value) {
            $first = is_array($value) ? reset($value) : $value;
            if (is_string($name) && is_string($first)) {
                $got[strtolower($name)] = $first;
            }
        }
        $status = is_array($info) ? (int) ($info['http_code'] ?? 0) : 0;
        return PlatformHttp::head($status, static function (string $name) use ($got): ?string {
            return $got[$name] ?? null;
        });
    }
}
