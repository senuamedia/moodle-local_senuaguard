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
 * The dashboard's JSON routes (senua-cyber-js dashboard/README.md), after api.php:
 *   GET  /log?verdict=&mark=&from=&to=&visitor=&target=&conf_min=&conf_max=&page=&per=
 *   GET  /log/<id>
 *   POST /log/<id>/mark {mark}
 *   GET  /report?unit=&from=&to=&offset=&top=
 * Every route needs a site administrator signed in and the session key in the X-Senua-Guard-Admin header. With the
 * keyed request on, a change of mark is sent back to Senua Guard (verdict::declare_mark); the request kept for it is
 * never in a route's answer.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

// The routes check the sign-in themselves and answer 401 in JSON (the dashboard's contract), not require_login's redirect.
// phpcs:ignore moodle.Files.RequireLogin.Missing
require(__DIR__ . '/../../config.php');

use local_senuaguard\log;
use local_senuaguard\verdict;

/**
 * Answer in JSON, never cached, and stop.
 *
 * @param int $status The HTTP status.
 * @param mixed $data The answer.
 */
function local_senuaguard_answer(int $status, $data): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    // A row of the review log holds what a visitor typed: a browser reads the answer as JSON and nothing else.
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

if (!isloggedin() || isguestuser() || !has_capability('moodle/site:config', context_system::instance())) {
    local_senuaguard_answer(401, [
        'code' => 'senua_guard_unauthorized',
        'message' => get_string('signinadmin', 'local_senuaguard'),
    ]);
}
$given = isset($_SERVER['HTTP_X_SENUA_GUARD_ADMIN']) ? (string) $_SERVER['HTTP_X_SENUA_GUARD_ADMIN'] : '';
if (!hash_equals(sesskey(), $given)) {
    local_senuaguard_answer(403, ['code' => 'senua_guard_nonce', 'message' => get_string('reload', 'local_senuaguard')]);
}

$path = trim((string) ($_SERVER['PATH_INFO'] ?? optional_param('r', '', PARAM_PATH)), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$query = [];
$names = ['verdict', 'mark', 'from', 'to', 'visitor', 'target', 'conf_min', 'conf_max', 'page', 'per', 'unit', 'offset', 'top'];
foreach ($names as $k) {
    $query[$k] = optional_param($k, '', PARAM_RAW_TRIMMED);
}

if ($method === 'GET' && $path === 'log') {
    local_senuaguard_answer(200, log::page($query));
}
if ($method === 'GET' && $path === 'report') {
    local_senuaguard_answer(200, log::report($query) + ['counts' => log::counts()]);
}
if ($method === 'GET' && preg_match('#^log/(\d{1,15})$#', $path, $m)) {
    $row = log::get((int) $m[1]);
    $missing = ['code' => 'senua_guard_not_found', 'message' => get_string('notfound', 'local_senuaguard')];
    local_senuaguard_answer($row ? 200 : 404, $row ?? $missing);
}
if ($method === 'POST' && preg_match('#^log/(\d{1,15})/mark$#', $path, $m)) {
    $id = (int) $m[1];
    $before = log::get($id);
    if (!$before) {
        local_senuaguard_answer(404, ['code' => 'senua_guard_not_found', 'message' => get_string('notfound', 'local_senuaguard')]);
    }
    $body = json_decode((string) file_get_contents('php://input'), true);
    $mark = is_array($body) && isset($body['mark']) && is_string($body['mark']) ? $body['mark'] : '';
    if (!log::mark($id, $mark)) {
        local_senuaguard_answer(400, ['code' => 'senua_guard_bad_mark', 'message' => get_string('badmark', 'local_senuaguard')]);
    }
    // Allow releases a held forum post (a reply made public, a discussion's display period cleared).
    if ($mark === 'allowed') {
        verdict::release($id);
    }
    if ($before['mark'] !== $mark) {
        // Sent once for each change of mark.
        verdict::declare_mark($id, $mark);
    }
    local_senuaguard_answer(200, log::get($id));
}
local_senuaguard_answer(404, ['code' => 'senua_guard_not_found', 'message' => get_string('notfound', 'local_senuaguard')]);
