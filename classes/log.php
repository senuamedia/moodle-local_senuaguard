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
use local_senuaguard\local\guard\Fields;
use local_senuaguard\local\guard\Keyed;
use local_senuaguard\local\guard\Report;
use local_senuaguard\local\guard\Sanitize;

/**
 * The review log and its companions: every post that passed the gate is written here first, then given its verdict;
 * refused posts are counted by the hour, reason and surface. The site's own audit
 * trail, in the site's own database: Senua Guard's backend keeps none of it. Never a password or card value.
 *
 * The fields kept, the filters and the report's periods are the shared PHP core's (classes/local/guard), read as the
 * shared dashboard's contract says (senua-cyber-js dashboard/README.md); the queries are Moodle's. The report's
 * periods are made in PHP, so they are the same on every database Moodle supports.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class log {
    /** The review log's table. */
    public const TABLE = 'local_senuaguard_log';
    /** Field names whose values are never kept, whatever the form declares: the core's, and Moodle's new-password fields. */
    public const SENSITIVE = [...Fields::SENSITIVE, 'newpassword1', 'newpassword2'];
    /** The marks. */
    private const MARKS = Report::MARKS;
    /** The refusal reasons. */
    private const REASONS = ['missing', 'malformed', 'forged', 'expired', 'replayed', 'honeypot'];

    /**
     * Spend a token's nonce: true the first time, false when it was spent before.
     *
     * @param string $nonce The nonce.
     * @param int $expires When the record may go.
     * @return bool
     */
    public static function spend(string $nonce, int $expires): bool {
        global $DB;
        try {
            $DB->insert_record('local_senuaguard_nonce', (object) ['nonce' => $nonce, 'expires' => $expires], false);
            return true;
        } catch (\dml_write_exception $e) {
            return false;
        }
    }

    /**
     * Add one to a running count.
     *
     * @param string $name The count.
     */
    public static function count(string $name): void {
        global $DB;
        $name = substr($name, 0, 32);
        $bumped = $DB->execute('UPDATE {local_senuaguard_count} SET n = n + 1 WHERE name = ?', [$name]);
        if ($bumped && $DB->record_exists('local_senuaguard_count', ['name' => $name])) {
            return;
        }
        try {
            $DB->insert_record('local_senuaguard_count', (object) ['name' => $name, 'n' => 1], false);
        } catch (\dml_write_exception $e) {
            $DB->execute('UPDATE {local_senuaguard_count} SET n = n + 1 WHERE name = ?', [$name]);
        }
    }

    /**
     * The running counts: refused, and refused by reason.
     *
     * @return array<string, int>
     */
    public static function counts(): array {
        global $DB;
        $out = ['refused' => 0];
        foreach (self::REASONS as $r) {
            $out['refused_' . $r] = 0;
        }
        foreach ($DB->get_records('local_senuaguard_count', null, '', 'name, n') as $r) {
            $out[$r->name] = (int) $r->n;
        }
        return $out;
    }

    /**
     * Count a post refused before it landed, by the hour (UTC), the reason and the surface.
     *
     * @param string $reason Why.
     * @param string $surface Where it was sent.
     */
    public static function refused(string $reason, string $surface): void {
        global $DB;
        $key = ['hour_gmt' => gmdate('Y-m-d H:00:00'), 'reason' => substr($reason, 0, 16), 'surface' => substr($surface, 0, 32)];
        $sql = 'UPDATE {local_senuaguard_refusals} SET n = n + 1'
            . ' WHERE hour_gmt = :hour_gmt AND reason = :reason AND surface = :surface';
        $DB->execute($sql, $key);
        if ($DB->record_exists('local_senuaguard_refusals', $key)) {
            return;
        }
        try {
            $DB->insert_record('local_senuaguard_refusals', (object) ($key + ['n' => 1]), false);
        } catch (\dml_write_exception $e) {
            $DB->execute($sql, $key);
        }
    }

    /**
     * The posted fields to keep: every field but the gate's own and Moodle's session key, without the values of password
     * and card fields at any depth; a field holding a whole form serialized is unpacked and cleaned the same way (the
     * shared core's rule). Every name and value is made safe to store before and after it (Sanitize::tree: bytes that
     * are not UTF-8 and control characters removed, the text kept as typed, since the log is the administrator's record
     * of what was posted, escaped wherever it is shown; senuaguard FB-3).
     *
     * @param array $post The fields.
     * @param array $sensitive The names whose values are not kept.
     * @return array
     */
    public static function clean(array $post, array $sensitive = self::SENSITIVE): array {
        $kept = Fields::clean(Sanitize::tree($post), gate::honeypot_name(), array_values($sensitive), ['sesskey']);
        return Sanitize::tree($kept);
    }

    /**
     * The post's fields: the form's, or a script's JSON body.
     *
     * @return array
     */
    private static function posted(): array {
        $post = $_POST;
        $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (!$post && strpos($type, 'json') !== false) {
            $body = json_decode((string) file_get_contents('php://input'), true);
            $post = is_array($body) ? $body : [];
        }
        return self::clean($post);
    }

    /**
     * Write a row for the current request, before Guard is asked. Returns its id (0 when the write failed).
     *
     * @param int $agems The token's age.
     * @param string $mode The mode in force.
     * @return int
     */
    public static function write(int $agems, string $mode): int {
        global $DB, $USER;
        try {
            $id = (int) $DB->insert_record(self::TABLE, (object) [
                'created_gmt' => gmdate('Y-m-d H:i:s'),
                'surface' => gate::surface(),
                'target' => \core_text::substr(gate::path(), 0, 255),
                'postfields' => json_encode(
                    self::posted(),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
                ),
                'visitor' => substr(gate::visitor(), 0, 64),
                'user_agent' => \core_text::substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                'userid' => (isloggedin() && !isguestuser()) ? (int) $USER->id : 0,
                'token_age_ms' => $agems,
                'gatemode' => $mode,
                'verdict' => 'pending',
            ]);
        } catch (\dml_exception $e) {
            self::remember(true);
            return 0;
        }
        self::remember(false);
        return $id;
    }

    /** @var string The plugin setting that keeps the time the log first refused a row. */
    const FAILED = 'logfailed';

    /**
     * The time the log first refused a row, 0 when it is not known to be failing. A post is checked and let through
     * whether or not its row can be written (the table gone, the database full or read-only): a visitor never pays
     * for a broken log. The owner is told on the settings page until a row is written again.
     *
     * @return int
     */
    public static function failed_since(): int {
        $value = get_config('local_senuaguard', self::FAILED);
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /**
     * Remember that a row could not be written, or that one was written again.
     *
     * @param bool $failed Whether the write failed.
     */
    private static function remember(bool $failed): void {
        try {
            $since = self::failed_since();
            if ($failed && $since === 0) {
                set_config(self::FAILED, (string) time(), 'local_senuaguard');
            } else if (!$failed && $since !== 0) {
                unset_config(self::FAILED, 'local_senuaguard');
            }
        } catch (\dml_exception $e) {
            // A database that takes no write keeps none of this either.
            return;
        }
    }

    /**
     * The settings page's line about a log that cannot be written: a list item with the id senua-guard-log-status in
     * Moodle's danger alert, or nothing while the log works.
     *
     * @return string The item's HTML, '' for none.
     */
    public static function failed_item(): string {
        if (self::failed_since() === 0) {
            return '';
        }
        return \html_writer::tag(
            'li',
            s(get_string('logfailed', 'local_senuaguard')),
            ['id' => 'senua-guard-log-status', 'class' => 'alert alert-danger', 'role' => 'alert']
        );
    }

    /** @var int The row of this request's post when it was let through although its visitor's address changed (0: none). */
    private static $movedrow = 0;

    /**
     * Remember that a row's post was let through although its visitor's address changed since the form was opened:
     * the row's reasons then say so with its verdict.
     *
     * @param int $id The row (0: none, or no row was written).
     */
    public static function moved(int $id): void {
        self::$movedrow = $id;
    }

    /**
     * Set a row's verdict, confidence and reasons.
     *
     * @param int $id The row.
     * @param string $verdict allow, block or pass.
     * @param float|null $confidence Guard's confidence, or null.
     * @param array $reasons Why.
     */
    public static function verdict(int $id, string $verdict, ?float $confidence, array $reasons): void {
        global $DB;
        if ($id > 0 && $id === self::$movedrow) {
            $reasons['moved'] = 'address';
        }
        $DB->update_record(self::TABLE, (object) ['id' => $id, 'verdict' => $verdict, 'confidence' => $confidence,
            'reasons' => json_encode($reasons)]);
    }

    /**
     * Keep on a row what was sent for its keyed verdict (the core's Answer::$sent: the secret's id, the visitor's
     * label, the visitor's Host and the keyed request, labels only and no key), so an administrator's mark can be sent
     * back as the same request.
     *
     * @param int $id The row.
     * @param array $sent What was sent.
     */
    public static function keep_sent(int $id, array $sent): void {
        global $DB;
        $DB->set_field(self::TABLE, 'keyed', (string) json_encode($sent, JSON_UNESCAPED_SLASHES), ['id' => $id]);
    }

    /**
     * What was sent for a row's keyed verdict, or null: a row judged with version 1, or never asked.
     *
     * @param int $id The row.
     * @return array|null
     */
    public static function sent_of(int $id): ?array {
        $sent = self::record_of($id);
        return Keyed::sentOk($sent) ? $sent : null;
    }

    /**
     * The request kept on a row as version 1 sent it (the core's Contract::kept), or null: a row judged with the keyed
     * request, asked before 0.3.0, or never asked.
     *
     * @param int $id The row.
     * @return array|null
     */
    public static function kept_of(int $id): ?array {
        $kept = self::record_of($id);
        return Contract::keptOk($kept) && is_array($kept) ? $kept : null;
    }

    /**
     * What a row keeps for its mark, decoded, or null.
     *
     * @param int $id The row.
     * @return mixed
     */
    private static function record_of(int $id) {
        global $DB;
        $kept = $DB->get_field(self::TABLE, 'keyed', ['id' => $id]);
        return is_string($kept) ? json_decode($kept, true) : null;
    }

    /**
     * Merge parts into what a row keeps for its mark (the held post, its release), keeping what is there.
     *
     * @param int $id The row.
     * @param array $more The parts to set.
     */
    private static function record_merge(int $id, array $more): void {
        global $DB;
        $was = self::record_of($id);
        $json = (string) json_encode($more + (is_array($was) ? $was : []), JSON_UNESCAPED_SLASHES);
        $DB->set_field(self::TABLE, 'keyed', $json, ['id' => $id]);
    }

    /**
     * Keep on a row the post its hold kept: a reply ("post", its id, its author the hold made it private to) or a
     * discussion ("discussion", its id, the display period's end the hold set).
     *
     * @param int $id The row.
     * @param string $kind "post" or "discussion".
     * @param int $oid Its id.
     * @param int $was What the hold set (the author, or the end).
     */
    public static function held(int $id, string $kind, int $oid, int $was): void {
        self::record_merge($id, ['held' => [$kind, $oid, $was]]);
    }

    /**
     * The post a row's hold kept, as [kind, id, what the hold set], or null.
     *
     * @param int $id The row.
     * @return array|null
     */
    public static function held_of(int $id): ?array {
        $r = self::record_of($id);
        $h = is_array($r) ? ($r['held'] ?? null) : null;
        $ok = is_array($h) && is_string($h[0] ?? null) && is_int($h[1] ?? null) && is_int($h[2] ?? null);
        return $ok ? [$h[0], $h[1], $h[2]] : null;
    }

    /**
     * Record that a row's held post was released.
     *
     * @param int $id The row.
     */
    public static function released(int $id): void {
        self::record_merge($id, ['released' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Whether a row's held post was released.
     *
     * @param int $id The row.
     * @return bool
     */
    public static function was_released(int $id): bool {
        $r = self::record_of($id);
        return is_array($r) && is_string($r['released'] ?? null);
    }

    /**
     * Record that Senua Guard took the administrator's mark on a row.
     *
     * @param int $id The row.
     */
    public static function declared(int $id): void {
        global $DB;
        $DB->set_field(self::TABLE, 'declared_gmt', gmdate('Y-m-d H:i:s'), ['id' => $id]);
    }

    /**
     * Set a row's mark by the current user. False when the mark is not one of the three.
     *
     * @param int $id The row.
     * @param string $mark allowed, spam or none.
     * @return bool
     */
    public static function mark(int $id, string $mark): bool {
        global $DB, $USER;
        if (!in_array($mark, self::MARKS, true)) {
            return false;
        }
        // A changed mark is not yet taken by Senua Guard: its declared_gmt is cleared with it, and kept when the same
        // mark is set again (CLI-18: a taken mark is never sent again).
        $old = $DB->get_field(self::TABLE, 'mark', ['id' => $id]);
        $row = (object) ['id' => $id, 'mark' => $mark, 'marked_by' => (int) $USER->id, 'marked_gmt' => gmdate('Y-m-d H:i:s')];
        if ($old !== $mark) {
            $row->declared_gmt = null;
        }
        $DB->update_record(self::TABLE, $row);
        return true;
    }

    /**
     * The rows whose mark Senua Guard has not taken (CLI-18): marked allowed or spam, judged with the keyed request,
     * with no declared_gmt; oldest mark first.
     *
     * @return array<int, array{id: int, mark: string}>
     */
    public static function unsent_marks(): array {
        global $DB;
        $rows = $DB->get_records_select(
            self::TABLE,
            "mark IN ('allowed', 'spam') AND declared_gmt IS NULL AND keyed IS NOT NULL",
            null,
            'marked_gmt, id',
            'id, mark'
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'mark' => (string) $r->mark];
        }
        return $out;
    }

    /**
     * A row in the contract's shape (fields and reasons as objects), or null.
     *
     * @param int $id The row.
     * @return array|null
     */
    public static function get(int $id): ?array {
        global $DB;
        $r = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$r) {
            return null;
        }
        return [
            'id' => (int) $r->id, 'created_gmt' => $r->created_gmt, 'surface' => $r->surface, 'target' => $r->target,
            'fields' => json_decode((string) $r->postfields, true), 'visitor' => $r->visitor, 'user_agent' => $r->user_agent,
            'token_age_ms' => (int) $r->token_age_ms, 'mode' => $r->gatemode, 'verdict' => $r->verdict,
            'confidence' => $r->confidence === null ? null : (float) $r->confidence,
            'reasons' => $r->reasons === null ? null : json_decode((string) $r->reasons, true), 'mark' => $r->mark,
            'marked_by' => (int) $r->marked_by, 'marked_gmt' => $r->marked_gmt, 'declared_gmt' => $r->declared_gmt,
            'released' => self::was_released((int) $r->id),
        ];
    }

    /**
     * The dashboard's filters, as the shared core reads them, as an SQL condition and its parameters.
     *
     * @param array $p The request's parameters.
     * @return array [string, array]
     */
    public static function where(array $p): array {
        global $DB;
        $f = Report::filters($p);
        $w = ['1 = 1'];
        $a = [];
        if ($f['verdict'] !== null) {
            $w[] = 'verdict = :verdict';
            $a['verdict'] = $f['verdict'];
        }
        if ($f['mark'] !== null) {
            $w[] = 'mark = :mark';
            $a['mark'] = $f['mark'];
        }
        if ($f['from'] !== null) {
            $w[] = 'created_gmt >= :fromgmt';
            $a['fromgmt'] = $f['from'];
        }
        if ($f['to'] !== null) {
            $w[] = 'created_gmt < :togmt';
            $a['togmt'] = $f['to'];
        }
        if ($f['visitor'] !== null && $f['visitor_prefix']) {
            $w[] = $DB->sql_like('visitor', ':visitor', true, true);
            $a['visitor'] = $DB->sql_like_escape($f['visitor']) . '%';
        } else if ($f['visitor'] !== null) {
            $w[] = 'visitor = :visitor';
            $a['visitor'] = $f['visitor'];
        }
        if ($f['target'] !== null) {
            $w[] = $DB->sql_like('target', ':target', true, true);
            $a['target'] = '%' . $DB->sql_like_escape($f['target']) . '%';
        }
        if ($f['conf_min'] !== null) {
            $w[] = 'confidence >= :conflo AND confidence <= :confhi';
            $a['conflo'] = $f['conf_min'];
            $a['confhi'] = $f['conf_max'];
        }
        return [implode(' AND ', $w), $a];
    }

    /**
     * A page of rows, newest first, filtered, and the counts by verdict over the whole log.
     *
     * @param array $p The filters, page (from 1) and per (rows a page, 1 to 200).
     * @return array
     */
    public static function page(array $p): array {
        global $DB;
        [$w, $a] = self::where($p);
        $f = Report::filters($p);
        $per = $f['per'];
        $page = $f['page'];
        $total = (int) $DB->count_records_select(self::TABLE, $w, $a);
        $rows = [];
        $rs = $DB->get_recordset_select(
            self::TABLE,
            $w,
            $a,
            'id DESC',
            'id, created_gmt, surface, target, visitor, verdict, confidence, mark',
            ($page - 1) * $per,
            $per
        );
        foreach ($rs as $r) {
            $rows[] = [
                'id' => (int) $r->id, 'created_gmt' => $r->created_gmt, 'surface' => $r->surface, 'target' => $r->target,
                'visitor' => $r->visitor, 'verdict' => $r->verdict,
                'confidence' => $r->confidence === null ? null : (float) $r->confidence, 'mark' => $r->mark,
            ];
        }
        $rs->close();
        $counts = ['allow' => 0, 'block' => 0, 'pass' => 0, 'pending' => 0, 'hold' => 0];
        foreach ($DB->get_records_sql('SELECT verdict, COUNT(1) AS n FROM {' . self::TABLE . '} GROUP BY verdict') as $r) {
            $counts[$r->verdict] = (int) $r->n;
        }
        return ['rows' => $rows, 'total' => $total, 'counts' => $counts];
    }

    /**
     * The rows of a range, one at a time as arrays; the recordset is closed when they run out, before the next opens.
     *
     * @param string $table The table.
     * @param string $where The condition on the range.
     * @param array $range fromgmt and togmt.
     * @param string $fields The columns.
     * @return \Generator
     */
    private static function rows(string $table, string $where, array $range, string $fields): \Generator {
        global $DB;
        $rs = $DB->get_recordset_select($table, $where, $range, '', $fields);
        try {
            foreach ($rs as $r) {
                yield (array) $r;
            }
        } finally {
            $rs->close();
        }
    }

    /**
     * The report over a time range: every post by period (landed by verdict, and refused), the visitors and form
     * addresses that posted most, the surfaces, the refusals' reasons and the admins' marks. The range, the periods
     * and the counts are the shared core's; the two top lists are Moodle's queries.
     *
     * @param array $p unit, from, to, offset, top.
     * @return array
     */
    public static function report(array $p): array {
        global $DB;
        $g = Report::range($p, time());
        $top = $g['top'];
        $range = ['fromgmt' => $g['from'], 'togmt' => $g['to']];
        $landed = 'created_gmt >= :fromgmt AND created_gmt < :togmt';
        $refused = 'hour_gmt >= :fromgmt AND hour_gmt < :togmt';
        $body = Report::body(
            self::rows(self::TABLE, $landed, $range, 'id, created_gmt, verdict, mark, surface'),
            self::rows('local_senuaguard_refusals', $refused, $range, 'id, hour_gmt, reason, surface, n'),
            $g['unit'],
            $g['offset']
        );
        $topof = static function (string $col) use ($DB, $range, $top): array {
            $sql = "SELECT {$col} AS name, COUNT(1) AS n, SUM(CASE WHEN verdict = 'block' THEN 1 ELSE 0 END) AS blocked,
                           SUM(CASE WHEN mark = 'spam' THEN 1 ELSE 0 END) AS spam
                      FROM {" . self::TABLE . "} WHERE created_gmt >= :fromgmt AND created_gmt < :togmt
                  GROUP BY {$col} ORDER BY COUNT(1) DESC, {$col}";
            $out = [];
            $rs = $DB->get_recordset_sql($sql, $range, 0, $top);
            foreach ($rs as $r) {
                $out[] = ['name' => $r->name, 'n' => (int) $r->n, 'blocked' => (int) $r->blocked, 'spam' => (int) $r->spam];
            }
            $rs->close();
            return $out;
        };
        return [
            'unit' => $g['unit'], 'from' => $g['from'], 'to' => $g['to'], 'offset' => $g['offset'],
            'periods' => $body['periods'],
            'visitors' => $topof('visitor'),
            'targets' => $topof('target'),
            'surfaces' => $body['surfaces'],
            'reasons' => $body['reasons'],
            'marks' => $body['marks'],
        ];
    }

    /**
     * Delete rows and refusal counts older than the retention setting, and spent nonces past their time.
     */
    public static function purge(): void {
        global $DB;
        $days = max(1, (int) (get_config('local_senuaguard', 'retentiondays') ?: 90));
        $before = gmdate('Y-m-d H:i:s', time() - $days * DAYSECS);
        $DB->delete_records_select(self::TABLE, 'created_gmt < ?', [$before]);
        $DB->delete_records_select('local_senuaguard_refusals', 'hour_gmt < ?', [$before]);
        $DB->delete_records_select('local_senuaguard_nonce', 'expires < ?', [time()]);
        $DB->delete_records_select('local_senuaguard_tokens', 't < ?', [time() - HOURSECS]);
    }

    /**
     * A request to the token route from $addr (a keyed digest of the address) at $now: the seconds to wait when the
     * address made $limit requests in the hour before (nothing written), 0 when it is answered (its row written). A
     * database that refuses the read or the write answers the request: a fault of the site's database is not the
     * visitor's.
     *
     * @param string $addr The address's digest.
     * @param int $limit The requests allowed in an hour.
     * @param int $now The time.
     * @return int
     */
    public static function token_flood(string $addr, int $limit, int $now): int {
        global $DB;
        try {
            $seen = $DB->get_record_sql(
                'SELECT COUNT(1) AS n, MIN(t) AS first FROM {local_senuaguard_tokens} WHERE addr = ? AND t > ?',
                [$addr, $now - HOURSECS]
            );
            if ($seen && (int) $seen->n >= $limit) {
                return max(1, (int) $seen->first + HOURSECS - $now);
            }
            $DB->insert_record('local_senuaguard_tokens', (object) ['addr' => $addr, 't' => $now], false);
        } catch (\dml_exception $e) {
            return 0;
        }
        return 0;
    }
}
