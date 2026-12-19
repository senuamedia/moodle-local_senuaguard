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

use local_senuaguard\local\guard\Answer;
use local_senuaguard\local\guard\Client;
use local_senuaguard\local\guard\Config;
use local_senuaguard\local\guard\Contract;
use local_senuaguard\local\guard\Guard;
use local_senuaguard\local\guard\Keyed;
use local_senuaguard\local\guard\Mode;
use local_senuaguard\local\guard\Reading;
use local_senuaguard\local\guard\VisitorRequest;

/**
 * Senua Guard's verdict on a post, asked through the shared PHP core (classes/local/guard: the verdict API, version 1)
 * with the request as it arrived, each answer kept on the post's review-log row. Monitor asks after the response has
 * gone (in Moodle's shutdown, after PHP-FPM's fastcgi_finish_request) and never refuses; enforce asks now, within the
 * bound, and a BLOCK is refused with 403; a spam verdict (BLOCK spam) holds the forum post, never refusing the person
 * (hold); every other answer, and every failure, lets the post through. Off, or no key:
 * nothing is sent. Only the key is needed: the API address defaults to Senua Guard's own, the site label to one made
 * from the site's address ($CFG->wwwroot).
 *
 * With the keyed request on (the setting "keyed", off by default), version 2 is asked instead: every run of the
 * request's text is renamed to a keyed label under the site secret, kept in the plugin's configuration as a password
 * setting and never sent, so Senua Guard never receives the text; a block's positions are kept on the row as the
 * post's own words, and an administrator's mark is sent back as the same keyed request.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verdict {
    /** The version sent in X-Senua-Client. */
    public const VERSION = '0.3.0';

    /**
     * The password fields of Moodle's own forms: the log-in's and the sign-up's password, the change-password form's
     * password, newpassword1 and newpassword2, and the forgotten-password reset's newpassword1 and newpassword2. Their
     * values are replaced in the request sent to Senua Guard, so no password leaves the site; a form's other password
     * fields are declared by the page script.
     */
    public const PASSWORD_FIELDS = ['password', 'newpassword1', 'newpassword2'];

    /**
     * The setting the site secret is kept under: 64 lower-case hex digits, made on this site, never shown or sent, and
     * apart from the form token's secret.
     */
    public const SECRET = 'keyedsecret';

    /**
     * A setting, as text.
     *
     * @param string $name The setting.
     * @return string
     */
    private static function setting(string $name): string {
        $v = get_config('local_senuaguard', $name);
        return is_string($v) ? trim($v) : '';
    }

    /**
     * The key: config.php's $CFG->local_senuaguard_key when it is set (out of the database), else the setting.
     *
     * @return string
     */
    public static function key(): string {
        global $CFG;
        $file = $CFG->local_senuaguard_key ?? '';
        $file = is_string($file) ? trim($file) : '';
        return $file !== '' ? $file : self::setting('key');
    }

    /**
     * The API address in force: the setting, or Senua Guard's own when it is empty.
     *
     * @return string
     */
    public static function api(): string {
        $api = self::setting('api');
        return $api !== '' ? $api : Contract::DEFAULT_API;
    }

    /**
     * The site label in force: the setting, or one made from the site's own address when it is empty.
     *
     * @return string
     */
    public static function site(): string {
        global $CFG;
        $site = self::setting('site');
        return $site !== '' ? $site : Contract::siteFromHost((string) parse_url($CFG->wwwroot, PHP_URL_HOST));
    }

    /**
     * The bound on the whole ask, in milliseconds (100 by default).
     *
     * @return int
     */
    public static function bound(): int {
        $ms = self::setting('timeoutms');
        return is_numeric($ms) ? (int) $ms : 100;
    }

    /**
     * Whether the keyed request is on (off by default).
     *
     * @return bool
     */
    public static function keyed(): bool {
        return self::setting('keyed') === '1';
    }

    /**
     * The site secret, made when there is none yet (at install, or when the stored value is no secret): 32 bytes from
     * PHP's cryptographic random source, as 64 lower-case hex digits.
     *
     * @return string
     */
    public static function secret(): string {
        $s = get_config('local_senuaguard', self::SECRET);
        if (is_string($s) && Keyed::secretOk($s)) {
            return $s;
        }
        $s = Keyed::makeSecret();
        set_config(self::SECRET, $s, 'local_senuaguard');
        return $s;
    }

    /**
     * Make a new site secret (the settings' "Make a new secret"). Every label changes, so Senua Guard learns the site
     * again from the marks made after it: done only when the secret may be known outside the site.
     */
    public static function new_secret(): void {
        set_config(self::SECRET, Keyed::makeSecret(), 'local_senuaguard');
    }

    /**
     * The configuration, or null with the reason: "off", "unset" (no key) or the refused setting's message.
     *
     * @param string|null $reason Set when null is returned.
     * @return Config|null
     */
    public static function config(?string &$reason = null): ?Config {
        $mode = gate::mode();
        if ($mode === Mode::OFF) {
            $reason = 'off';
            return null;
        }
        if (self::key() === '') {
            $reason = 'unset';
            return null;
        }
        $keyed = self::keyed();
        try {
            return new Config(
                self::api(),
                self::key(),
                self::site(),
                'moodle/' . self::VERSION,
                $mode,
                self::bound(),
                1048576,
                $keyed,
                $keyed ? self::secret() : ''
            );
        } catch (\InvalidArgumentException $e) {
            $reason = $e->getMessage();
            return null;
        }
    }

    /**
     * How a monitor ask runs after the response: in Moodle's own shutdown (its database still open), after PHP-FPM's
     * fastcgi_finish_request has finished the response where PHP-FPM serves the site.
     *
     * @param callable $task The ask.
     */
    public static function defer(callable $task): void {
        \core_shutdown_manager::register_function(static function () use ($task): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $task();
        });
    }

    /**
     * Ask for the verdict on the current request and keep each answer on row $id (0: none). True when the request is
     * to be refused (enforce mode and a BLOCK); a spam verdict is never refused (act).
     *
     * @param int $id The review log's row.
     * @param Guard|null $guard The flow to use (tests); else the core's over the plugin's settings.
     * @param VisitorRequest|null $request The request (tests); else the current one, as it arrived.
     * @return bool
     */
    public static function judge(int $id, ?Guard $guard = null, ?VisitorRequest $request = null): bool {
        return self::act($id, $guard, $request) === Guard::REFUSE;
    }

    /**
     * Ask for the verdict on the current request, keep each answer on row $id (0: none), and say what the plugin does
     * with the post: Guard::REFUSE (enforce mode and a BLOCK: 403), Guard::HOLD (enforce mode and a spam verdict: the
     * forum post is held, hold) or Guard::PASS.
     *
     * @param int $id The review log's row.
     * @param Guard|null $guard The flow to use (tests); else the core's over the plugin's settings.
     * @param VisitorRequest|null $request The request (tests); else the current one, as it arrived.
     * @return string
     */
    public static function act(int $id, ?Guard $guard = null, ?VisitorRequest $request = null): string {
        $reason = null;
        $config = self::config($reason);
        if ($config === null) {
            if ($reason !== 'off' && $reason !== 'unset') {
                log::count(Reading::UNJUDGED_CONFIG);
            }
            if ($id > 0) {
                $why = $reason === 'unset' ? 'no-key' : ($reason === 'off' ? 'off' : 'config');
                log::verdict($id, 'pass', null, ['no_answer' => $why]);
            }
            return Guard::PASS;
        }
        if ($request === null) {
            $input = file_get_contents('php://input');
            $request = VisitorRequest::fromGlobals(
                $_SERVER,
                is_string($input) ? $input : '',
                $_POST,
                $_FILES,
                $config->maxBody,
                gate::visitor()
            );
        }
        if ($request->text === null) {
            // A forum post's message, from Moodle's own forum, sent as X-Senua-Text; none for any other post.
            $request->text = gate::message();
        }
        // A forum post is the post Moodle can hold (hold: a private reply, or a discussion's display period ended): any
        // BLOCK on it holds it; every other post (a sign-up, a log-in, a message) is refused on a BLOCK.
        $request->holdable = gate::surface() === 'forum';
        $request->replacePasswords(self::PASSWORD_FIELDS);
        $guard = $guard ?? new Guard($config, new counters(), self::client($config), [self::class, 'defer']);
        return $guard->act($request, static function (Answer $a) use ($id): void {
            // A key Senua Guard refuses is remembered for the settings page; a verdict clears it.
            key_status::status()->read($a->reading);
            if ($id > 0) {
                // With the keyed request, a block's positions as the post's own words; and what was sent (the keyed
                // request, or version 1's request as sent), for a mark.
                $reasons = Reading::logReasons($a->reading, $a->id, $a->reason) + Reading::logPositions($a);
                log::verdict($id, Reading::logVerdictOf($a), null, $reasons);
                $kept = $a->sent ?? $a->kept;
                if ($kept !== null) {
                    log::keep_sent($id, $kept);
                }
            }
        });
    }

    /** @var \local_senuaguard\local\guard\TransportInterface|null How Senua Guard is asked with no flow or client given. */
    public static $transport = null;

    /**
     * The core's client over $config: every request through Moodle's own curl class (http_transport), or the test
     * transport when one is set.
     *
     * @param Config $config The configuration.
     * @return Client
     */
    public static function client(Config $config): Client {
        return new Client($config, self::$transport ?? new http_transport());
    }

    /**
     * Allow on row $id: its held forum post released, when Guard's hold is still on it (a reply's private reply to its
     * own author, a discussion's ended display period, each as Guard set it; a teacher who changed or deleted it has
     * decided already). True when a post was released.
     *
     * @param int $id The row.
     * @return bool
     */
    public static function release(int $id): bool {
        global $DB;
        $held = log::held_of($id);
        if ($held === null) {
            return false;
        }
        [$kind, $oid, $was] = $held;
        $done = false;
        if ($kind === 'post') {
            $post = $DB->get_record('forum_posts', ['id' => $oid], 'id, userid, privatereplyto');
            if ($post && (int) $post->privatereplyto === (int) $post->userid && (int) $post->userid === $was) {
                $DB->set_field('forum_posts', 'privatereplyto', 0, ['id' => $oid]);
                $done = true;
            }
        } else if ($kind === 'discussion') {
            $d = $DB->get_record('forum_discussions', ['id' => $oid], 'id, timeend');
            if ($d && (int) $d->timeend === $was) {
                $DB->set_field('forum_discussions', 'timeend', 0, ['id' => $oid]);
                $done = true;
            }
        }
        if ($done) {
            log::released($id);
        }
        return $done;
    }

    /**
     * Send an administrator's mark on row $id back to Senua Guard's declare route: Allow as normal, Mark as spam as
     * spam. Only a row judged with the keyed request, under the site's present secret, is sent, and only while the
     * keyed request is on; anything else sends nothing (a request renamed under an earlier secret cannot be sent
     * again, and the mark stays on the site). The row's declared_gmt is set when Senua Guard takes it.
     *
     * @param int $id The row.
     * @param string $mark "allowed", "spam" or "none".
     * @param Client|null $client How Senua Guard is asked (tests); else the core's, over the plugin's settings.
     * @return string "declared", the reason Senua Guard did not take it, or why nothing was sent: "not-sent" (the mark
     *                "none"), "not-keyed" (the setting off, no key, or a row not judged with the keyed request),
     *                "secret-changed".
     */
    public static function declare_mark(int $id, string $mark, ?Client $client = null): string {
        $to = ['allowed' => Keyed::NORMAL, 'spam' => Keyed::SPAM];
        if (!isset($to[$mark])) {
            return 'not-sent';
        }
        $config = self::config();
        if ($config === null) {
            return 'not-keyed';
        }
        if (!$config->keyed) {
            // Version 1: the request kept on the row as it was sent.
            $kept = log::kept_of($id);
            if ($kept === null) {
                return 'not-kept';
            }
            $result = ($client ?? self::client($config))->declareApi($kept, $to[$mark]);
        } else {
            if (!Keyed::secretOk($config->secret)) {
                return 'not-keyed';
            }
            $sent = log::sent_of($id);
            if ($sent === null) {
                return 'not-keyed';
            }
            if (Keyed::secretId($config->secret) !== $sent['secret_id']) {
                return 'secret-changed';
            }
            $result = ($client ?? self::client($config))->declare($sent, $to[$mark]);
        }
        if ($result === Keyed::DECLARED) {
            log::declared($id);
        }
        return $result;
    }

    /**
     * Send again every mark Senua Guard has not taken (CLI-18; the hourly scheduled task resend_marks): each row marked
     * allowed or spam with no declared_gmt, through declare_mark, so a mark set back to "none", a row whose secret
     * changed or the setting off sends nothing. Runs from Moodle's cron, never in a visitor's request.
     *
     * @param Client|null $client How Senua Guard is asked (tests); else the core's, over the plugin's settings.
     * @return int The marks Senua Guard took.
     */
    public static function resend_marks(?Client $client = null): int {
        $took = 0;
        foreach (log::unsent_marks() as $row) {
            if (self::declare_mark($row['id'], $row['mark'], $client) === Keyed::DECLARED) {
                $took++;
            }
        }
        return $took;
    }
}
