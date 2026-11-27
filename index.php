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
 * The Senua Guard dashboard: the shared dashboard app (dashboard/, the same in every Senua Guard client) over this
 * site's review log, through api.php, for site administrators.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_senuaguard_dashboard');
$v = (string) get_config('local_senuaguard', 'version');
$PAGE->requires->css(new moodle_url('/local/senuaguard/dashboard/app.css', ['v' => $v]));
$PAGE->requires->js(new moodle_url('/local/senuaguard/dashboard/xlsx.js', ['v' => $v]));
$PAGE->requires->js(new moodle_url('/local/senuaguard/dashboard/app.js', ['v' => $v]));

$config = [
    'api' => (new moodle_url('/local/senuaguard/api.php'))->out(false),
    'nonce' => sesskey(),
    'header' => 'X-Senua-Guard-Admin',
    'platform' => 'Moodle',
    'counts' => \local_senuaguard\log::counts(),
];

echo $OUTPUT->header();
echo html_writer::div('', '', ['id' => 'senua-guard-dashboard']);
echo '<script type="application/json" id="senua-guard-config">'
    . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . '</script>';
echo $OUTPUT->footer();
