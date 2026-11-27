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

use local_senuaguard\local\guard\Contract;

/**
 * The domain proof (every plan's check that the site is its owner's): while the owner has set the token from their
 * Senua Guard sites page, a GET of
 * /.well-known/senua-guard/<token> at the site's root is answered 200 with the token alone (text/plain), and anything
 * else under that prefix 404; while none is set, nothing is served there. Answered in the after_config hook, in any
 * mode, so Moodle serves it when the web server hands it such an address (Moodle's router, r.php, takes every address
 * with no file of its own).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class proof {
    /**
     * The token set, or an empty string.
     *
     * @return string
     */
    public static function token(): string {
        $t = get_config('local_senuaguard', 'proof');
        return is_string($t) ? trim($t) : '';
    }

    /**
     * The address the token is served at, from the site's own address.
     *
     * @param string $token The token.
     * @return string
     */
    public static function address(string $token): string {
        global $CFG;
        return 'https://' . (string) parse_url($CFG->wwwroot, PHP_URL_HOST) . Contract::PROOF_PREFIX . $token;
    }

    /**
     * Answer this request when it is the proof's, and stop; else return.
     */
    public static function serve(): void {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
        $token = self::token();
        $status = Contract::proofStatus($method, (string) parse_url($uri, PHP_URL_PATH), $token);
        if ($status === null) {
            return;
        }
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        if ($status === 200 && strtoupper($method) !== 'HEAD') {
            echo $token;
        }
        exit;
    }
}
