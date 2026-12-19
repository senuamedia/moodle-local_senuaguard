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
 * Site administration > Plugins > Local plugins > Senua Guard: the dashboard and the settings.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $ADMIN->add('localplugins', new admin_category('local_senuaguard', new lang_string('pluginname', 'local_senuaguard')));
    $ADMIN->add('local_senuaguard', new admin_externalpage(
        'local_senuaguard_dashboard',
        new lang_string('dashboard', 'local_senuaguard'),
        new moodle_url('/local/senuaguard/index.php'),
        'moodle/site:config'
    ));

    $settings = new admin_settingpage('local_senuaguard_settings', new lang_string('settings', 'local_senuaguard'));
    if ($ADMIN->fulltree) {
        // What is set comes first, so the page shows the settings in force before any field (Moodle's settings pages
        // have no sections to close; the summary is read from the stored values each time the page is drawn).
        $sg = get_config('local_senuaguard');
        $sgmode = isset($sg->mode) && in_array($sg->mode, ['monitor', 'enforce', 'off'], true) ? $sg->mode : 'monitor';
        $sglines = [get_string('summary_basics', 'local_senuaguard', (object) [
            'mode' => ucfirst($sgmode),
            'time' => format_time((int) ($sg->tokenvalidity ?? HOURSECS)),
            'days' => (int) ($sg->retentiondays ?? 90),
        ])];
        if (!empty($sg->gateloggedin)) {
            $sglines[] = get_string('summary_signedin', 'local_senuaguard');
        }
        if (\local_senuaguard\gate::lets_moved()) {
            $sglines[] = get_string('summary_moved', 'local_senuaguard');
        }
        $sglines[] = get_string('summary_connection', 'local_senuaguard', (object) [
            'api' => \local_senuaguard\verdict::api(),
            'site' => \local_senuaguard\verdict::site(),
        ]);
        // The key's line has an id of its own and says when Senua Guard refuses the key (key_status::summary_item).
        $sgitems = array_map(static fn(string $line): string => html_writer::tag('li', s($line)), $sglines);
        $sgitems[] = \local_senuaguard\key_status::summary_item();
        // A review log that cannot be written is said first (log::failed_item: nothing while the log works).
        $sgfailed = \local_senuaguard\log::failed_item();
        if ($sgfailed !== '') {
            array_unshift($sgitems, $sgfailed);
        }
        // A proxy or CDN Moodle has not been told about, read from this request alone (the owner's own): said first.
        $sgproxy = \local_senuaguard\proxy_status::summary_item();
        if ($sgproxy !== '') {
            array_unshift($sgitems, $sgproxy);
        }
        if (\local_senuaguard\verdict::keyed()) {
            $sgitems[] = html_writer::tag('li', s(get_string('summary_keyed', 'local_senuaguard')));
        }
        $settings->add(new admin_setting_heading(
            'local_senuaguard/summary',
            new lang_string('summary', 'local_senuaguard'),
            html_writer::tag('ul', implode('', $sgitems), ['class' => 'local-senuaguard-summary'])
        ));

        $settings->add(new admin_setting_heading(
            'local_senuaguard/basics',
            new lang_string('basics', 'local_senuaguard'),
            new lang_string('basics_desc', 'local_senuaguard')
        ));
        $settings->add(new admin_setting_configselect(
            'local_senuaguard/mode',
            new lang_string('mode', 'local_senuaguard'),
            new lang_string('mode_desc', 'local_senuaguard'),
            'monitor',
            [
                'monitor' => new lang_string('mode_monitor', 'local_senuaguard'),
                'enforce' => new lang_string('mode_enforce', 'local_senuaguard'),
                'off' => new lang_string('mode_off', 'local_senuaguard'),
            ]
        ));
        $settings->add(new admin_setting_configduration(
            'local_senuaguard/tokenvalidity',
            new lang_string('tokenvalidity', 'local_senuaguard'),
            new lang_string('tokenvalidity_desc', 'local_senuaguard'),
            HOURSECS,
            MINSECS
        ));
        $settings->add(new admin_setting_configtext(
            'local_senuaguard/tokenlimit',
            new lang_string('tokenlimit', 'local_senuaguard'),
            new lang_string('tokenlimit_desc', 'local_senuaguard'),
            '600',
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'local_senuaguard/retentiondays',
            new lang_string('retentiondays', 'local_senuaguard'),
            new lang_string('retentiondays_desc', 'local_senuaguard'),
            90,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_senuaguard/gateloggedin',
            new lang_string('gateloggedin', 'local_senuaguard'),
            new lang_string('gateloggedin_desc', 'local_senuaguard'),
            0
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_senuaguard/moved',
            new lang_string('moved', 'local_senuaguard'),
            new lang_string('moved_desc', 'local_senuaguard'),
            0
        ));

        $settings->add(new admin_setting_heading(
            'local_senuaguard/connection',
            new lang_string('connection', 'local_senuaguard'),
            new lang_string('connection_desc', 'local_senuaguard')
        ));
        $api = new admin_setting_configtext(
            'local_senuaguard/api',
            new lang_string('api', 'local_senuaguard'),
            new lang_string('api_desc', 'local_senuaguard'),
            '',
            PARAM_URL
        );
        $settings->add($api);
        $settings->add(new admin_setting_configtext(
            'local_senuaguard/site',
            new lang_string('site', 'local_senuaguard'),
            new lang_string('site_desc', 'local_senuaguard'),
            '',
            PARAM_ALPHANUMEXT
        ));
        // The key, never sent back to the page; a key typed clears what was remembered about the one before.
        $settings->add(new \local_senuaguard\admin\setting_apikey());
        $sgproof = \local_senuaguard\proof::token();
        $settings->add(new admin_setting_configtext(
            'local_senuaguard/proof',
            new lang_string('proof', 'local_senuaguard'),
            $sgproof !== ''
                ? new lang_string('proof_served', 'local_senuaguard', \local_senuaguard\proof::address($sgproof))
                : new lang_string('proof_desc', 'local_senuaguard'),
            '',
            '/^([0-9a-fA-F]{32})?$/'
        ));
        $settings->add(new admin_setting_configtext(
            'local_senuaguard/timeoutms',
            new lang_string('timeoutms', 'local_senuaguard'),
            new lang_string('timeoutms_desc', 'local_senuaguard'),
            100,
            PARAM_INT
        ));
        // The keyed request (off by default), and its site secret: a password setting drawn only as "Make a new secret
        // when saved", its value never on the page.
        $settings->add(new admin_setting_configcheckbox(
            'local_senuaguard/keyed',
            new lang_string('keyed', 'local_senuaguard'),
            new lang_string('keyed_desc', 'local_senuaguard'),
            0
        ));
        $settings->add(new \local_senuaguard\admin\setting_keyedsecret());
    }
    $ADMIN->add('local_senuaguard', $settings);
}
