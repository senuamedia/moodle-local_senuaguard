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

/**
 * The token route: POST /local/senuaguard/token.php answers {"token": "..."}. It needs no sign-in and makes no session:
 * it is what unlocks a form for anyone (the token is bound to the visitor's address and browser, and used once).
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

require(__DIR__ . '/../../config.php');

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || \local_senuaguard\gate::mode() === 'off') {
    http_response_code(405);
    echo json_encode(['code' => 'senua_guard_method']);
    exit;
}
// The route limited per address (senuaguard FB-5): past it, 429 with no token, counted.
$wait = \local_senuaguard\gate::token_flood();
if ($wait > 0) {
    \local_senuaguard\log::count('refused_token_flood');
    http_response_code(429);
    header('Retry-After: ' . $wait);
    echo json_encode([
        'code' => 'senua_guard_token_flood',
        'message' => 'Too many token requests from this address. Try again later.',
    ]);
    exit;
}
echo json_encode(['token' => \local_senuaguard\gate::issue()]);
