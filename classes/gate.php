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

use local_senuaguard\local\guard\Fields;
use local_senuaguard\local\guard\Guard;
use local_senuaguard\local\guard\Sanitize;
use local_senuaguard\local\guard\Token;

/**
 * The gate in front of every protected form: a post without a valid token, or with
 * the honeypot filled, is refused before it lands. The page's script (forms.js) unlocks a form only after a person's
 * interaction, by fetching a token from token.php.
 *
 * The token, the posted token and the trap field are the shared PHP core's (senua-cyber-php src/Guard, bundled in
 * classes/local/guard; its commit in classes/local/guard/VERSION), the same in every Senua Guard client. What is
 * Moodle's: the secret in the plugin's configuration, the visitor's address as Moodle reads it, the spent nonces in the
 * plugin's table, the routes and surfaces.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class gate {
    /** The form field a token travels in. */
    public const TOKEN_FIELD = Token::FIELD;
    /** The header a script's request carries its token in ($_SERVER's name). */
    public const TOKEN_HEADER = 'HTTP_X_SENUA_GUARD_TOKEN';
    /** The cookie the page script sets when a form is sent. */
    public const TOKEN_COOKIE = Token::COOKIE;
    /** The hidden field listing a form's password and card fields. */
    public const SENSITIVE = Token::SENSITIVE;

    /**
     * The site's token secret (32 random bytes, hex), made once.
     *
     * @return string
     */
    public static function secret(): string {
        $s = get_config('local_senuaguard', 'secret');
        if (!is_string($s) || strlen($s) !== 64) {
            $s = Token::newSecret();
            set_config('secret', $s, 'local_senuaguard');
        }
        return $s;
    }

    /**
     * The mode: monitor (default), enforce or off.
     *
     * @return string
     */
    public static function mode(): string {
        $m = get_config('local_senuaguard', 'mode');
        return in_array($m, ['monitor', 'enforce', 'off'], true) ? $m : 'monitor';
    }

    /**
     * How long a token stays valid, in seconds (at least 60; an hour by default).
     *
     * @return int
     */
    public static function validity(): int {
        $v = (int) get_config('local_senuaguard', 'tokenvalidity');
        return max(60, $v > 0 ? $v : HOURSECS);
    }

    /**
     * The honeypot field's name: stable for the site, unguessable across sites.
     *
     * @return string
     */
    public static function honeypot_name(): string {
        return Token::honeypotName(self::secret());
    }

    /**
     * The visitor's address, through Moodle's own reading (its reverse-proxy settings).
     *
     * @return string
     */
    public static function visitor(): string {
        return (string) getremoteaddr('');
    }

    /**
     * The visitor's browser.
     *
     * @return string
     */
    private static function agent(): string {
        return isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
    }

    /**
     * A request value as text: a string as it is, anything else empty.
     *
     * @param mixed $v The value.
     * @return string
     */
    private static function text($v): string {
        return is_string($v) ? $v : '';
    }

    /**
     * A fresh token for this visitor.
     *
     * @return string
     */
    public static function issue(): string {
        return Token::issue(self::secret(), self::visitor(), self::agent(), time(), null, self::lets_moved());
    }

    /**
     * Whether "Let a visitor through when their address changed" is on (off by default).
     *
     * @return bool
     */
    public static function lets_moved(): bool {
        return (string) get_config('local_senuaguard', 'moved') === '1';
    }

    /**
     * Check a token and use it up: "ok", "missing", "malformed", "forged", "expired" or "replayed"; and, with "Let a
     * visitor through when their address changed" on, "moved": good but for the address, the page script's cookie
     * holding the same token.
     *
     * @param string $token The token as posted.
     * @param int $agems Set to the token's age in milliseconds when it is well formed.
     * @return string
     */
    public static function check(string $token, int &$agems = 0): string {
        $who = self::visitor();
        if (!self::lets_moved()) {
            return Token::check($token, self::secret(), $who, self::agent(), time(), self::validity(), new nonces(), $agems);
        }
        $cookie = self::text($_COOKIE[self::TOKEN_COOKIE] ?? '');
        $life = self::validity();
        return Token::check($token, self::secret(), $who, self::agent(), time(), $life, new nonces(), $agems, true, $cookie);
    }

    /**
     * The posted token: the header a script's request carries, else the form field, else the cookie. The gate reads
     * the raw post: it runs before any page has declared its parameters.
     *
     * @return string
     */
    public static function posted_token(): string {
        return Fields::postedToken(
            self::text($_SERVER[self::TOKEN_HEADER] ?? ''),
            $_POST,
            self::text($_COOKIE[self::TOKEN_COOKIE] ?? '')
        );
    }

    /**
     * Whether the honeypot came back filled: as a field, inside a field holding the whole form serialized, or as the
     * cookie's "trap".
     *
     * @return bool
     */
    public static function honeypot_filled(): bool {
        return Fields::honeypotFilled(
            $_POST,
            self::honeypot_name(),
            self::text($_COOKIE[self::TOKEN_COOKIE] ?? ''),
            self::text($_SERVER[self::TOKEN_HEADER] ?? '')
        );
    }

    /**
     * The request's path, from the site's root.
     *
     * @return string
     */
    public static function path(): string {
        global $CFG;
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $root = (string) parse_url($CFG->wwwroot, PHP_URL_PATH);
        if ($root !== '' && $root !== '/' && strpos($path, $root) === 0) {
            $path = substr($path, strlen($root));
        }
        return $path === '' ? '/' : $path;
    }

    /**
     * Whether the lock covers the person using this page: someone not signed in, the guest user, or a signed-in person
     * when the "gate signed-in users" setting is on. The page script goes to the same people.
     *
     * @return bool
     */
    public static function covers(): bool {
        return !isloggedin() || isguestuser() || (bool) get_config('local_senuaguard', 'gateloggedin');
    }

    /**
     * Whether this request must pass the gate. Every POST from someone the lock covers does, but for Moodle's machine
     * routes (web services, the mobile app's token, cron) and this plugin's own. An Authorization header exempts nothing:
     * Moodle signs no one in from it on these pages (its web services, which take a token, are machine routes by path).
     * A signed-in person's posts are locked only with the "gate signed-in users" setting on (a quiz attempt can outlast
     * any token).
     *
     * @return bool
     */
    public static function applies(): bool {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return false;
        }
        $path = self::path();
        foreach (['/webservice/', '/login/token.php', '/admin/cron.php', '/local/senuaguard/', '/admin/tool/mobile/'] as $p) {
            if (strpos($path, $p) === 0) {
                return false;
            }
        }
        if (!self::covers()) {
            return false;
        }
        if (
            in_array($path, ['/lib/ajax/service.php', '/lib/ajax/service-nologin.php'], true)
            && self::read_only_calls((string) file_get_contents('php://input'))
        ) {
            return false;
        }
        return true;
    }

    /**
     * Whether an AJAX body is Moodle's list of calls, every one a function Moodle defines as read-only and needing no
     * sign-in: the calls a page makes as it loads (M31). Any other function (a write, one needing a sign-in, a name
     * Moodle does not know) or any other body is not, so it stays locked.
     *
     * @param string $body The request's body.
     * @return bool
     */
    public static function read_only_calls(string $body): bool {
        $calls = json_decode($body, true);
        if (!is_array($calls) || $calls === [] || !array_is_list($calls)) {
            return false;
        }
        foreach ($calls as $call) {
            $name = is_array($call) && isset($call['methodname']) && is_string($call['methodname']) ? $call['methodname'] : '';
            if ($name === '') {
                return false;
            }
            $info = \core_external\external_api::external_function_info($name, IGNORE_MISSING);
            if (!$info || ($info->type ?? '') !== 'read' || !empty($info->loginrequired)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The surface a post was sent to, read from Moodle's own entry points.
     *
     * @return string
     */
    public static function surface(): string {
        $path = self::path();
        $map = [
            '/login/index.php' => 'login',
            '/login/signup.php' => 'registration',
            '/login/forgot_password.php' => 'password-reset',
            '/user/contactsitesupport.php' => 'support',
            '/mod/forum/post.php' => 'forum',
            '/lib/ajax/service-nologin.php' => 'ajax',
            '/lib/ajax/service.php' => 'ajax',
        ];
        if (isset($map[$path]) && $map[$path] === 'ajax') {
            $post = self::ajax_post();
            return $post !== '' ? $post : 'ajax';
        }
        return $map[$path] ?? 'form';
    }

    /**
     * The web service functions behind Moodle's own forum and messaging screens, as its AJAX calls name them.
     */
    private const POST_FUNCTIONS = [
        'mod_forum_add_discussion' => 'forum',
        'mod_forum_add_discussion_post' => 'forum',
        'core_message_send_instant_messages' => 'message',
        'core_message_send_messages_to_conversation' => 'message',
    ];

    /**
     * What an AJAX call to Moodle's services posts: "forum" or "message" when a call in it is one of
     * POST_FUNCTIONS, else an empty string. The body is the JSON list of calls Moodle's own script sends.
     *
     * @return string
     */
    private static function ajax_post(): string {
        if (!in_array(self::path(), ['/lib/ajax/service.php', '/lib/ajax/service-nologin.php'], true)) {
            return '';
        }
        $calls = json_decode((string) file_get_contents('php://input'), true);
        foreach (is_array($calls) ? $calls : [] as $call) {
            $name = is_array($call) && isset($call['methodname']) && is_string($call['methodname']) ? $call['methodname'] : '';
            if (isset(self::POST_FUNCTIONS[$name])) {
                return self::POST_FUNCTIONS[$name];
            }
        }
        return '';
    }

    /**
     * The forum's own web service functions whose call carries a forum post's message (args.message): the inline reply
     * and a new discussion, as Moodle's forum screens call them.
     */
    private const FORUM_MESSAGE_FUNCTIONS = ['mod_forum_add_discussion', 'mod_forum_add_discussion_post'];

    /**
     * The current post's message, from Moodle's own forum (message_of on this request's path, form and body).
     *
     * @return string|null
     */
    public static function message(): ?string {
        $path = self::path();
        $ajax = in_array($path, ['/lib/ajax/service.php', '/lib/ajax/service-nologin.php'], true);
        $message = self::message_of($path, $_POST, $ajax ? (string) file_get_contents('php://input') : '');
        // Made safe to store as it is read (bytes that are not UTF-8 and control characters removed, the text kept as
        // typed: a spam reading reads the words and links as written; senuaguard FB-2).
        return $message !== null ? Sanitize::text($message) : null;
    }

    /**
     * A forum post's message as Moodle's own forum posts it: the post form's message editor (message[text], at
     * /mod/forum/post.php), or the message argument of the forum's own call (an inline reply, a new discussion) in an
     * AJAX body; null for every other post (a log-in, a sign-up, a password reset, any other form or call), which
     * carries no message. Senua Guard's verdict request carries it as X-Senua-Text; nothing of it is stored.
     *
     * @param string $path The request's path from the site's root (path()).
     * @param array $post The posted form ($_POST).
     * @param string $body The request's body (read for an AJAX call only).
     * @return string|null
     */
    public static function message_of(string $path, array $post, string $body): ?string {
        if ($path === '/mod/forum/post.php') {
            $editor = $post['message'] ?? null;
            return is_array($editor) && isset($editor['text']) && is_string($editor['text']) ? $editor['text'] : null;
        }
        if (!in_array($path, ['/lib/ajax/service.php', '/lib/ajax/service-nologin.php'], true)) {
            return null;
        }
        $calls = json_decode($body, true);
        foreach (is_array($calls) ? $calls : [] as $call) {
            $name = is_array($call) && isset($call['methodname']) && is_string($call['methodname']) ? $call['methodname'] : '';
            if (in_array($name, self::FORUM_MESSAGE_FUNCTIONS, true)) {
                $args = $call['args'] ?? null;
                return is_array($args) && isset($args['message']) && is_string($args['message']) ? $args['message'] : null;
            }
        }
        return null;
    }

    /**
     * Whether a POST the lock does not cover is judged all the same: a signed-in person's forum post (the post form,
     * or Moodle's inline reply) or message: the plugin judges sign-ups, forum posts, messages and log-ins.
     *
     * @return bool
     */
    public static function judged_unlocked(): bool {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return false;
        }
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        return self::path() === '/mod/forum/post.php' || self::ajax_post() !== '';
    }

    /**
     * The token route's limit per address ("Token requests per address per hour", 600 by default; 0 turns it off), as
     * Drupal's flood service limits its own route (senuaguard FB-5): the seconds to wait when this request is past it,
     * 0 when it is answered. The table keeps a keyed digest of the address (16 hexadecimal digits of HMAC-SHA-256 under
     * the site's secret), never the address.
     *
     * @return int
     */
    public static function token_flood(): int {
        $set = get_config('local_senuaguard', 'tokenlimit');
        $limit = is_numeric($set) ? max(0, (int) $set) : 600;
        if ($limit === 0) {
            return 0;
        }
        $addr = substr(hash_hmac('sha256', 'token-flood:' . self::visitor(), self::secret()), 0, 16);
        return log::token_flood($addr, $limit, time());
    }

    /**
     * Whether a post the lock let through is only locked, never written to the review log or judged: a signed-in
     * person's call to Moodle's AJAX services (locked with "gate signed-in users" on) that is none of POST_FUNCTIONS
     * (a forum post or a message), or to the file picker's scripts (`/repository/`), which list and move the person's
     * draft files; the post that uses the files is judged when it is sent (senuaguard FB-12). Moodle's own pages make
     * such calls as a person uses them; none carries a post.
     *
     * @return bool
     */
    public static function lock_only(): bool {
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        $path = self::path();
        if (strpos($path, '/repository/') === 0) {
            return true;
        }
        return in_array($path, ['/lib/ajax/service.php', '/lib/ajax/service-nologin.php'], true)
            && self::ajax_post() === '';
    }

    /**
     * Run the gate on this request: refuse it (403, counted only), or write it to the review log and let it go on.
     */
    public static function judge(): void {
        if (self::mode() === 'off') {
            return;
        }
        if (!self::applies()) {
            // A signed-in person's forum post or message is not locked, but it is judged (and kept in the log).
            if (self::judged_unlocked()) {
                $id = log::write(0, self::mode());
                self::act(verdict::act($id), $id);
            }
            return;
        }
        $agems = 0;
        $moved = false;
        $why = self::refuse_reason($agems, $moved);
        if ($why !== null) {
            log::count('refused');
            log::count('refused_' . $why);
            log::refused($why, self::surface());
            self::refuse();
        }
        if (self::lock_only()) {
            // A signed-in person's AJAX call that posts nothing (a session touch, a preference, a notification read):
            // the lock checked its token, and nothing is written or asked (senuaguard FB-8; the journey's run made 48
            // verdict calls and about 60 rows for a few posts).
            return;
        }
        $id = log::write($agems, self::mode());
        // A post let through although its visitor's address changed (the setting): counted, and said on its row.
        if ($moved) {
            log::count('moved');
        }
        log::moved($moved ? $id : 0);
        self::act(verdict::act($id), $id);
    }

    /**
     * The gate's answer for this request's post: null when it goes on, or why it is refused ("honeypot", or check()'s
     * outcome). $moved is set when it goes on although its visitor's address changed since the form was opened (the
     * setting "Let a visitor through when their address changed").
     *
     * @param int $agems Set to the token's age in milliseconds.
     * @param bool $moved Set when the post goes on with a changed address.
     * @return string|null
     */
    public static function refuse_reason(int &$agems = 0, bool &$moved = false): ?string {
        $moved = false;
        if (self::honeypot_filled()) {
            return 'honeypot';
        }
        $outcome = self::check(self::posted_token(), $agems);
        $moved = $outcome === Token::MOVED;
        return $outcome === Token::OK || $moved ? null : $outcome;
    }

    /**
     * Act on the verdict's outcome: refuse the post (a BLOCK in enforce mode), or hold it (a spam verdict in enforce
     * mode: the forum post is kept from the forum's participants as it is created, hold); else let it go on.
     *
     * @param string $outcome The core's Guard::REFUSE, Guard::HOLD or Guard::PASS.
     * @param int $id The post's row in the review log (0: no row was written).
     */
    private static function act(string $outcome, int $id = 0): void {
        if ($outcome === Guard::REFUSE) {
            self::refuse();
        }
        if ($outcome === Guard::HOLD) {
            hold::start($id);
        }
    }

    /**
     * Answer 403 and stop: in JSON for a script's request, else a short page.
     */
    private static function refuse(): void {
        $msg = get_string('refused', 'local_senuaguard');
        $json = (defined('AJAX_SCRIPT') && AJAX_SCRIPT) || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'json') !== false
            || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'json') !== false || !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
        if (!headers_sent()) {
            http_response_code(403);
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('Content-Type: ' . ($json ? 'application/json' : 'text/html') . '; charset=utf-8');
        }
        if ($json) {
            echo json_encode(['code' => 'senua_guard_refused', 'message' => $msg]);
        } else {
            $title = s(get_string('notsent', 'local_senuaguard'));
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title></head>'
                . '<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem">'
                . '<h1>' . $title . '</h1><p>' . s($msg) . '</p></body></html>';
        }
        exit;
    }
}
