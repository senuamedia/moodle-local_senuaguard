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
 * A key Senua Guard refuses is said on the settings page.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_senuaguard;

use local_senuaguard\local\guard\Client;
use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\Guard;
use local_senuaguard\local\guard\Head;
use local_senuaguard\local\guard\Reading;
use local_senuaguard\local\guard\TransportInterface;
use local_senuaguard\local\guard\VisitorRequest;

/**
 * A key Senua Guard refuses is said on the settings page (0.2.4): the sentence appears after a refused-key answer, is
 * absent with a working key, and clears on a verdict and on a key save. And the dashboard's quieter text holds its
 * contrast.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\key_status
 * @covers     \local_senuaguard\verdict
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\key_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\verdict::class)]
final class key_status_test extends \advanced_testcase {
    /** The key the tests use: never shown. */
    private const KEY = 'sgk_live_0123456789abcdefSECRET';

    /** The sentence a refused key shows. */
    private const SENTENCE = 'Senua Guard refused this key. The key is wrong, has been revoked, or its site is not yet proven, '
        . 'so posts are passing unjudged. On every plan a key works only for its one proved site: prove the site is yours '
        . 'first (the Domain proof setting). Otherwise check the key on your sites page at senuaguard.au, then paste it '
        . 'here again.';

    /** The sentence a saved, working key shows. */
    private const SAVED = 'Key: a key is saved.';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('key', self::KEY, 'local_senuaguard');
    }

    /**
     * One post judged through the plugin's flow on a new row in $mode, the service answering $status and $line (or a
     * reading, for a failure); a monitor ask is run as the response's end would run it.
     *
     * @param string $mode The mode.
     * @param int|string $status The answer's status, or an unjudged reading.
     * @param string $line The answer's verdict line ('' for none).
     * @return array{0: string, 1: array<string, mixed>} The outcome, and the row.
     */
    private function post(string $mode, int|string $status, string $line = ''): array {
        set_config('mode', $mode, 'local_senuaguard');
        $config = verdict::config();
        $this->assertNotNull($config);
        $deferred = new \ArrayObject();
        $defer = static function (callable $task) use ($deferred): void {
            $deferred->append($task);
        };
        $guard = new Guard($config, new counters(), new Client($config, self::transport($status, $line)), $defer);
        $request = new VisitorRequest('POST', '/login/index.php', [['Host', 'school.example']], 'username=sam', '203.0.113.7');
        $id = log::write(0, $mode);
        $outcome = verdict::act($id, $guard, $request);
        foreach ($deferred as $task) {
            $task();
        }
        return [$outcome, (array) log::get($id)];
    }

    /**
     * A transport that answers every exchange with one fixed answer: no request leaves the box.
     *
     * @param int|string $status The status, or an unjudged reading.
     * @param string $line The verdict line ('' for none).
     * @return TransportInterface
     */
    private static function transport(int|string $status, string $line): TransportInterface {
        return new class ($status, $line) implements TransportInterface {
            /** @var Head|string the answer */
            private Head|string $answer;

            /**
             * Answer with a status and a verdict line, or with a reading.
             *
             * @param int|string $status The status, or an unjudged reading.
             * @param string $line The verdict line.
             */
            public function __construct(int|string $status, string $line) {
                if (is_string($status)) {
                    $this->answer = $status;
                    return;
                }
                $this->answer = new Head($status, 0);
                $this->answer->verdict = $line === '' ? null : $line;
            }

            /**
             * Answer.
             *
             * @param Config $config The configuration.
             * @param string $request The request's bytes.
             * @param float $deadline The deadline.
             * @return Head|string
             */
            public function exchange(Config $config, string $request, float $deadline): Head|string {
                return $this->answer;
            }
        };
    }

    /**
     * The settings page's line about the key: its text and its class.
     *
     * @return array{0: string, 1: string, 2: string} The text, the class ('' for none) and the item's HTML.
     */
    private function item(): array {
        $html = key_status::summary_item();
        $item = '/^<li id="senua-guard-key-status"(?: class="([^"]*)")?[^>]*>([^<]*)<\/li>$/';
        $this->assertSame(1, preg_match($item, $html, $m), $html);
        return [html_entity_decode($m[2], ENT_QUOTES), (string) $m[1], $html];
    }

    /**
     * The value the plugin's settings hold for the refusal, false for none.
     *
     * @return mixed
     */
    private function stored(): mixed {
        return get_config('local_senuaguard', key_status::SETTING);
    }

    /**
     * With a working key the page says a key is saved, never the refusal.
     */
    public function test_a_working_key(): void {
        foreach (['enforce', 'monitor'] as $mode) {
            [$outcome, $row] = $this->post($mode, 200, 'ALLOW id=3');
            $this->assertSame(Guard::PASS, $outcome);
            $this->assertSame('allow', $row['verdict']);
            $this->assertFalse(key_status::refused());
            $this->assertFalse($this->stored(), 'nothing is stored for a working key');
            $this->assertSame([self::SAVED, ''], array_slice($this->item(), 0, 2));
        }
    }

    /**
     * A key Senua Guard refuses (401, or 403 with no verdict): the post goes on, and the page says so in place of
     * the saved-key sentence.
     */
    public function test_a_refused_key_is_said(): void {
        foreach (['enforce', 'monitor'] as $mode) {
            foreach ([[401, ''], [403, ''], [403, 'ALLOW id=3'], [401, 'BLOCK id=4']] as [$code, $line]) {
                unset_config(key_status::SETTING, 'local_senuaguard');
                $before = time();
                [$outcome, $row] = $this->post($mode, $code, $line);
                $this->assertSame(Guard::PASS, $outcome, 'the post goes on');
                $this->assertSame(['pass', ['no_answer' => 'key']], [$row['verdict'], $row['reasons']]);
                $this->assertTrue(key_status::refused());
                $this->assertGreaterThanOrEqual($before, (int) $this->stored());
                [$said, $class, $html] = $this->item();
                $this->assertSame(self::SENTENCE, $said, "$mode $code");
                $this->assertSame('alert alert-danger', $class);
                $this->assertStringNotContainsString('a key is saved', $html, 'not the saved-key sentence');
                $this->assertStringNotContainsString(self::KEY, $html);
            }
        }
    }

    /**
     * A verdict clears it (ALLOW, BLOCK, the hold, and a new site's abstain: the service took the key; the journey's
     * E-JRN-7, senuaguard FB-1); an answer that says nothing about the key keeps it.
     */
    public function test_a_verdict_clears_it(): void {
        $silents = [[Reading::UNJUDGED_TIMEOUT, ''], [500, 'ALLOW'], [429, ''], [200, ''], [401, '']];
        $verdicts = [[200, 'ALLOW id=3'], [403, 'BLOCK id=8'], [403, 'BLOCK spam id=7'], [200, 'ALLOW abstain no-baseline']];
        foreach (['enforce', 'monitor'] as $mode) {
            foreach ($verdicts as [$code, $line]) {
                $this->post($mode, 401);
                $first = $this->stored();
                $this->assertTrue(key_status::refused());
                foreach ($silents as [$silent, $said]) {
                    $this->post($mode, $silent, $said);
                    $this->assertSame($first, $this->stored(), 'kept, with its first time');
                }
                $this->assertSame(self::SENTENCE, $this->item()[0]);
                $this->post($mode, $code, $line);
                $this->assertFalse(key_status::refused(), "$mode $line");
                $this->assertFalse($this->stored());
                $this->assertSame([self::SAVED, ''], array_slice($this->item(), 0, 2));
            }
        }
    }

    /**
     * A key save clears it: the settings page's key setting carries the callback Moodle calls when the key changes;
     * a save that leaves the key as it is, and another setting's save, keep it.
     */
    public function test_a_key_save_clears_it(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->setAdminUser();
        $this->post('enforce', 401);
        $this->assertTrue(key_status::refused());

        $root = admin_get_root(true, true);
        $key = $root->locate('local_senuaguard_settings')->settings->local_senuaguardkey;
        $this->assertInstanceOf(\local_senuaguard\admin\setting_apikey::class, $key);
        // E-JRN-5 (senuaguard FB-8): the page never draws the saved key, only that one is saved.
        $html = $key->output_html(self::KEY);
        $this->assertStringNotContainsString(self::KEY, $html);
        $this->assertStringContainsString(get_string('key_saved', 'local_senuaguard'), $html);
        $this->assertStringContainsString('value=""', $html);

        // The page saved with the key's field left empty, and another setting changed: the key kept, nothing cleared.
        $same = ['s_local_senuaguard_key' => '', 's_local_senuaguard_mode' => 'monitor'];
        admin_write_settings((object) $same);
        $this->assertSame('monitor', get_config('local_senuaguard', 'mode'));
        $this->assertSame(self::KEY, verdict::key());
        $this->assertTrue(key_status::refused(), 'an empty key field is not a save');

        // Another key saved through the page: cleared.
        admin_write_settings((object) ['s_local_senuaguard_key' => 'sgk_live_another']);
        $this->assertSame('sgk_live_another', verdict::key());
        $this->assertFalse(key_status::refused());
        $this->assertSame(self::SAVED, $this->item()[0]);

        // The callback itself, as the suite's own setter calls it.
        $this->post('enforce', 401);
        $this->assertTrue(key_status::refused());
        key_status::saved();
        $this->assertFalse(key_status::refused());
        $this->assertFalse($this->stored());
    }

    /**
     * What is shown and kept: never the key; config.php's key; no key; and the row gone with the plugin's settings.
     */
    public function test_what_is_shown_and_kept(): void {
        global $CFG;
        $this->post('enforce', 401);
        $html = $this->item()[2];
        $stored = (string) $this->stored();
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/', $stored, 'a time, nothing else');
        for ($i = 0; $i + 6 <= strlen(self::KEY); $i++) {
            $this->assertStringNotContainsString(substr(self::KEY, $i, 6), $html . "\n" . $stored);
        }

        // The key in config.php is corrected there.
        $CFG->local_senuaguard_key = self::KEY;
        $this->assertSame(
            'Senua Guard refused this key. The key is wrong, has been revoked, or its site is not yet proven, '
            . 'so posts are passing unjudged. On every plan a key works only for its one proved site: prove the site is '
            . 'yours first (the Domain proof setting). Otherwise check the key on your sites page at senuaguard.au, then '
            . 'correct it in config.php.',
            $this->item()[0]
        );
        unset($CFG->local_senuaguard_key);

        // With no key in force nothing is said of one, whatever was remembered.
        unset_config('key', 'local_senuaguard');
        $this->assertTrue(key_status::refused());
        $this->assertSame(['Key: no key saved yet, so nothing is sent to Senua Guard.', ''], array_slice($this->item(), 0, 2));

        // A stored value that is no time reads as none.
        foreach (['x', '-5', ''] as $bad) {
            set_config(key_status::SETTING, $bad, 'local_senuaguard');
            $this->assertFalse(key_status::refused(), $bad);
        }

        // Moodle's uninstaller removes the plugin's settings, this one among them.
        set_config(key_status::SETTING, '1700000000', 'local_senuaguard');
        unset_all_config_for_plugin('local_senuaguard');
        $this->assertFalse($this->stored());
    }

    /**
     * The dashboard's quieter text is the shared app's corrected token, and no other file of the plugin redefines a
     * dashboard token.
     */
    public function test_text_contrast(): void {
        $plugin = dirname(__DIR__);
        $app = (string) file_get_contents($plugin . '/dashboard/app.css');
        $this->assertSame(1, preg_match('/--sgd-faint:\s*(#[0-9a-f]{6});/', $app, $m));
        $this->assertSame('#5f6b7d', $m[1]);
        $this->assertEqualsWithDelta(3.5, self::ratio('#7f8a99', '#ffffff'), 0.01, "the formula gives the campaign's own figure");
        $this->assertGreaterThanOrEqual(4.5, self::ratio($m[1], '#ffffff'));
        $this->assertStringStartsWith('senua-cyber-js 1fb6c99 ', (string) file_get_contents($plugin . '/dashboard/VERSION'));
        $seen = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($plugin, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (str_ends_with($path, '/dashboard/app.css') || str_ends_with($path, '/dashboard/app.js') || $path === __FILE__) {
                continue;
            }
            $seen++;
            $this->assertStringNotContainsString('--sgd-', (string) file_get_contents($path), $path);
        }
        $this->assertGreaterThan(40, $seen);
    }

    /**
     * Two colours' contrast ratio (WCAG 2).
     *
     * @param string $a One colour, #rrggbb.
     * @param string $b The other.
     * @return float
     */
    private static function ratio(string $a, string $b): float {
        $l = [];
        foreach ([$a, $b] as $hex) {
            $c = [];
            foreach ([1, 3, 5] as $i) {
                $v = hexdec(substr($hex, $i, 2)) / 255;
                $c[] = $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }
            $l[] = 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        }
        return (max($l) + 0.05) / (min($l) + 0.05);
    }
}
