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
use local_senuaguard\local\guard\Head;
use local_senuaguard\local\guard\Reading;

/**
 * Every client's feedback, applied here (senuaguard docs/CLIENT_FEEDBACK_CHANGES.md; CHECKS.md M73 to M76): the review
 * log's fields made safe to store, every request through Moodle's own curl class, the token route limited per address,
 * and a signed-in person's AJAX call that posts nothing locked without a row.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_senuaguard\http_transport
 * @covers     \local_senuaguard\gate
 * @covers     \local_senuaguard\log
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\http_transport::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_senuaguard\log::class)]
final class feedback_test extends \advanced_testcase {
    /** The built request the transport is given. */
    private const REQUEST = "POST /__senua/verdict/conform/a/../b HTTP/1.1\r\nHost: shop.example\r\n"
        . "User-Agent: Mozilla/5.0\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: 9\r\n\r\ncomment=a";

    /** @var array the request's globals before the test */
    private array $saved = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->saved = [$_SERVER, $_POST];
    }

    protected function tearDown(): void {
        [$_SERVER, $_POST] = $this->saved;
        parent::tearDown();
    }

    /**
     * M73 (FB-3): control characters and bytes that are not UTF-8 go at any depth; the text stays.
     */
    public function test_the_log_keeps_what_is_safe_to_store(): void {
        $kept = log::clean([
            "na\x00me" => "Ana\x07 caf\xC3\xA9 \xFF",
            'message' => ['text' => "Buy <a href=\"http://x.example\">now</a>\r\nline\x1b"],
            'password' => 'hunter2',
            'sesskey' => 'abc',
        ]);
        $this->assertSame("Ana caf\xC3\xA9 ", $kept['name']);
        $this->assertSame("Buy <a href=\"http://x.example\">now</a>\r\nline", $kept['message']['text']);
        $this->assertArrayNotHasKey('sesskey', $kept);
        $this->assertNotSame('hunter2', $kept['password'] ?? null);
    }

    /**
     * M74 (FB-4): Moodle's curl is given the contract's options and the answer is read back; failures as before.
     */
    public function test_through_moodles_curl(): void {
        $stand = new class {
            /** @var array<string, mixed> the options set */
            public array $options = [];
            /** @var array{0: string, 1: string}|null the post */
            public ?array $posted = null;
            /** @var string the error, as \curl keeps it */
            public $error = '';
            /** @var int cURL's error number */
            public int $errno = 0;
            /** @var int the answer's status */
            public int $status = 200;
            /**
             * Set options as \curl does.
             *
             * @param array $o The options.
             */
            public function setopt($o): void {
                $this->options = $o + $this->options;
            }
            /**
             * Post as \curl does.
             *
             * @param string $url The address.
             * @param string $body The body.
             * @return string
             */
            public function post($url, $body) {
                $this->posted = [$url, $body];
                return 'ok';
            }
            /**
             * cURL's error number.
             *
             * @return int
             */
            public function get_errno() {
                return $this->errno;
            }
            /**
             * The exchange's information.
             *
             * @return array
             */
            public function get_info() {
                return ['http_code' => $this->status];
            }
            /**
             * The answer's fields as \curl parses them.
             *
             * @return array
             */
            public function getResponse() {
                return ['HTTP/1.1' => '200 OK', 'X-Senua-Verdict' => ' ALLOW id=7 '];
            }
        };
        $config = new Config('https://senuaguard.example', 'test-key', 'conform', 'test/0.3.14', 'enforce');
        $head = (new http_transport(static fn () => $stand))->exchange($config, self::REQUEST, microtime(true) + 5);
        $this->assertInstanceOf(Head::class, $head);
        $this->assertSame([200, 'ALLOW id=7'], [$head->status, $head->verdict]);
        $this->assertSame(['https://senuaguard.example/__senua/verdict/conform/a/../b', 'comment=a'], $stand->posted);
        $this->assertSame('https://senuaguard.example/__senua/verdict/conform/a/../b', $stand->options['CURLOPT_URL']);
        $this->assertSame([
            'Host: shop.example', 'User-Agent: Mozilla/5.0', 'Content-Type: application/x-www-form-urlencoded',
            'Accept:', 'Accept-Encoding:', 'Expect:', 'Connection:',
        ], $stand->options['CURLOPT_HTTPHEADER']);
        $this->assertFalse($stand->options['CURLOPT_FOLLOWLOCATION']);
        $this->assertSame(0, $stand->options['CURLOPT_MAXREDIRS']);
        $this->assertSame([1, 2], [$stand->options['CURLOPT_SSL_VERIFYPEER'], $stand->options['CURLOPT_SSL_VERIFYHOST']]);

        $cases = [
            [7, 'Failed to connect to senuaguard.example port 443: Connection refused', Reading::UNJUDGED_CONNECT],
            [28, 'Operation timed out after 100 milliseconds', Reading::UNJUDGED_TIMEOUT],
            [60, 'SSL certificate problem: unable to get local issuer certificate', Reading::UNJUDGED_TLS],
            [0, 'The URL is blocked.', Reading::UNJUDGED_CONNECT],
        ];
        foreach ($cases as [$errno, $error, $reading]) {
            $fail = clone $stand;
            $fail->errno = $errno;
            $fail->error = $error;
            $failing = new http_transport(static fn () => $fail);
            $this->assertSame($reading, $failing->exchange($config, self::REQUEST, microtime(true) + 5));
        }
        $transport = new http_transport(static fn () => $stand);
        $this->assertSame(Reading::UNJUDGED_TIMEOUT, $transport->exchange($config, self::REQUEST, microtime(true) - 1));
        $this->assertSame(Reading::UNJUDGED_CONNECT, $transport->exchange($config, 'not a request', microtime(true) + 5));
    }

    /**
     * M75 (FB-5): past the limit an address waits; another address, the same after its hour, and 0 are answered; the
     * table keeps a digest, never the address.
     */
    public function test_the_token_route_is_limited(): void {
        global $DB;
        set_config('tokenlimit', '3', 'local_senuaguard');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(0, gate::token_flood());
        }
        $wait = gate::token_flood();
        $this->assertGreaterThanOrEqual(1, $wait);
        $this->assertLessThanOrEqual(HOURSECS, $wait);
        $addrs = $DB->get_fieldset_sql('SELECT DISTINCT addr FROM {local_senuaguard_tokens}');
        $this->assertCount(1, $addrs);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) reset($addrs));
        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
        $this->assertSame(0, gate::token_flood());
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $DB->execute('UPDATE {local_senuaguard_tokens} SET t = t - ?', [HOURSECS]);
        $this->assertSame(0, gate::token_flood());
        set_config('tokenlimit', '0', 'local_senuaguard');
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, gate::token_flood());
        }
        unset_config('tokenlimit', 'local_senuaguard');
        $DB->execute('UPDATE {local_senuaguard_tokens} SET t = t - ?', [2 * HOURSECS]);
        log::purge();
        $this->assertSame(0, $DB->count_records('local_senuaguard_tokens'));
    }

    /**
     * M76 (FB-8): a signed-in person's AJAX call that posts nothing is only locked; a call from someone not signed in,
     * and a form post, are written and judged as before.
     */
    public function test_a_signed_in_call_that_posts_nothing_is_only_locked(): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/moodle/lib/ajax/service.php';
        $this->assertFalse(gate::lock_only(), 'not signed in');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue(gate::lock_only());
        $_SERVER['REQUEST_URI'] = '/moodle/mod/forum/post.php';
        $this->assertFalse(gate::lock_only(), 'a form post');
    }

    /**
     * M84 (FB-12): a signed-in person's call to the file picker's scripts (the editor lists its draft area before every
     * forum post) is only locked; someone not signed in there, and a form post, are written and judged as before.
     */
    public function test_a_signed_in_file_picker_call_is_only_locked(): void {
        global $CFG;
        $root = (string) parse_url($CFG->wwwroot, PHP_URL_PATH);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = $root . '/repository/draftfiles_ajax.php?action=list';
        $this->assertFalse(gate::lock_only(), 'not signed in');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue(gate::lock_only(), 'the draft area listed');
        $_SERVER['REQUEST_URI'] = $root . '/repository/repository_ajax.php?action=upload';
        $this->assertTrue(gate::lock_only(), 'a repository call');
        $_SERVER['REQUEST_URI'] = $root . '/mod/forum/post.php';
        $this->assertFalse(gate::lock_only(), 'a form post');
    }
}
