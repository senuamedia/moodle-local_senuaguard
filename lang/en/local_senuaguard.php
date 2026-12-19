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
 * English strings for Senua Guard.
 *
 * @package    local_senuaguard
 * @copyright  2026 Senua AI Pty Ltd
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['api'] = 'API address';
$string['api_desc'] = 'Empty: Senua Guard\'s own API, https://api.senuaguard.au, so only the key is needed. Or your own instance\'s address.';
$string['badmark'] = 'That mark is not allowed.';
$string['basics'] = 'Basics';
$string['basics_desc'] = 'Every form on the site stays locked until a visitor interacts with the page. A post without a valid token, or with the hidden trap field filled, is refused before Moodle handles it. Each post that gets through is kept in this site\'s own review log (Senua Guard, Dashboard).';
$string['connection'] = 'Connection';
$string['connection_desc'] = 'With your API key, each post that gets through the lock (log-ins, sign-ups, forgotten-password and support requests, guest posts) and every signed-in person\'s forum post and message is sent to Senua Guard for its verdict, kept on its row in the review log. The key is the only setting needed; until it is set, nothing is sent.';
$string['dashboard'] = 'Dashboard';
$string['gateloggedin'] = 'Lock forms for signed-in users too';
$string['gateloggedin_desc'] = 'Off by default: a signed-in person\'s posts already need their session, and a long quiz attempt can outlast any form token. Turn on only for sites where signed-in accounts post spam.';
$string['key'] = 'API key';
$string['key_desc'] = 'The key from your Senua Guard plan. Setting $CFG->local_senuaguard_key in config.php instead keeps it out of the database.';
$string['key_none'] = 'No key is saved.';
$string['key_saved'] = 'A key is saved. It is never shown here: type a new one to replace it, or leave the field empty to keep it.';
$string['keyed'] = 'Send the keyed request';
$string['keyed_desc'] = 'Off by default. On, each word of a post, and the visitor\'s address, is replaced by a code made with a secret only this site holds before anything is sent, so Senua Guard never receives the text. The review log still shows the words.';
$string['logfailed'] = 'Senua Guard could not write to its review log. Posts are still checked and your visitors are not affected, but nothing is being recorded. Check that the site\'s database has room, is not read-only, and still has the plugin\'s tables. This message goes when a post is recorded.';
$string['mode'] = 'Protection';
$string['mode_desc'] = 'Monitor asks Senua Guard for each post\'s verdict after the page has gone and records it, refusing nothing more than the form lock does; enforce asks before the post lands: a post judged BLOCK is refused with 403, a forum post judged spam is held (a reply kept as a private reply to its author, a new discussion with its display period ended, so only its author and the course\'s teachers see it), and any other answer, or none within the longest wait, lets it through; off turns the lock off, records nothing and sends nothing.';
$string['mode_enforce'] = 'Enforce (forms locked; posts judged BLOCK refused, forum posts judged spam held)';
$string['mode_monitor'] = 'Monitor (forms locked; verdicts recorded, none refused)';
$string['mode_off'] = 'Off (forms not locked, nothing recorded, nothing sent)';
$string['moved'] = 'Let a visitor through when their address changed';
$string['moved_desc'] = 'A form is unlocked for the address and the browser that opened it. A person\'s address can change before they send the form: a phone leaving wifi, or a proxy or CDN this site has not been told about. Off: such a post is refused and the person reloads the page. On: it is let through when everything else about the unlock is right, counted on the dashboard and noted on its row in the review log. On, the address no longer limits where an unlock can be used.';
$string['newsecret'] = 'Make a new secret';
$string['newsecret_desc'] = 'Only when this site\'s secret may be known outside it, such as a leaked backup. Every code changes, so Senua Guard learns the site again from the posts you mark after. The secret is never shown.';
$string['newsecret_label'] = 'Make a new secret when saved';
$string['notfound'] = 'No such submission.';
$string['notsent'] = 'Not sent';
$string['pluginname'] = 'Senua Guard';
$string['privacy:metadata:local_senuaguard_log'] = 'Each post that got past Senua Guard\'s form lock, kept on this site for its administrators\' review. A row is a person\'s when they posted it signed in, when it was posted before anyone signed in and its fields hold their email address (a sign-up or a forgotten-password request), or, for its mark alone, when they marked it. Its other tables hold only counts and spent random numbers, nothing about a person.';
$string['privacy:metadata:local_senuaguard_log:confidence'] = 'Senua Guard\'s confidence in its verdict.';
$string['privacy:metadata:local_senuaguard_log:created_gmt'] = 'When the post was received.';
$string['privacy:metadata:local_senuaguard_log:declared_gmt'] = 'When the post was reported back to Senua Guard after it was marked.';
$string['privacy:metadata:local_senuaguard_log:gatemode'] = 'The protection mode in force when it was received.';
$string['privacy:metadata:local_senuaguard_log:keyed'] = 'What was sent to Senua Guard for the post\'s verdict, kept so an administrator\'s mark can be sent back as the same request: the post as it was sent (its address, headers and fields, never a cookie, a password or the key), or with the keyed request on, codes made with the site\'s own secret; and the forum post a hold kept back.';
$string['privacy:metadata:local_senuaguard_log:mark'] = 'The mark an administrator gave it in the dashboard: allowed or spam.';
$string['privacy:metadata:local_senuaguard_log:marked_by'] = 'The administrator who marked it.';
$string['privacy:metadata:local_senuaguard_log:marked_gmt'] = 'When it was marked.';
$string['privacy:metadata:local_senuaguard_log:postfields'] = 'The posted fields, with password and card values never kept.';
$string['privacy:metadata:local_senuaguard_log:reasons'] = 'Why Senua Guard gave its verdict, or why there was none.';
$string['privacy:metadata:local_senuaguard_log:surface'] = 'The kind of form it was sent from: a log-in, a sign-up, a forum post, a message and the like.';
$string['privacy:metadata:local_senuaguard_log:target'] = 'The address the form posted to.';
$string['privacy:metadata:local_senuaguard_log:token_age_ms'] = 'How long after the form was unlocked it was sent.';
$string['privacy:metadata:local_senuaguard_log:user_agent'] = 'The browser that sent it.';
$string['privacy:metadata:local_senuaguard_log:userid'] = 'The signed-in person who sent it, when there was one.';
$string['privacy:metadata:local_senuaguard_log:verdict'] = 'Senua Guard\'s verdict on it.';
$string['privacy:metadata:local_senuaguard_log:visitor'] = 'The address it was sent from.';
$string['privacy:metadata:senuaguard'] = 'With an API key set, each judged post is sent to the Senua Guard API (https://api.senuaguard.au, run by Senua AI Pty Ltd, unless another address is set) for its verdict. With the keyed request on, every word of what is listed here is sent only as a code made with the site\'s own secret, which is never sent, and an administrator\'s Allow or Mark as spam sends the same codes again with the mark.';
$string['privacy:metadata:senuaguard:body'] = 'The post\'s body as sent: the form\'s fields, with every password\'s value replaced on the site, so no password is sent. A forum post\'s message is also sent once more in a field of its own (at most 8 KiB), never with the keyed request.';
$string['privacy:metadata:senuaguard:headers'] = 'The post\'s request headers, except cookies, authorisation and the headers that carry an IP address: the browser and its languages among them.';
$string['privacy:metadata:senuaguard:target'] = 'The address the form posted to, with its query.';
$string['privacy:metadata:senuaguard:visitor'] = 'The IP address it was sent from.';
$string['proof'] = 'Domain proof';
$string['proof_desc'] = 'Every plan: paste the token from your Senua Guard sites page. While it is set, the site answers https://&lt;your domain&gt;/.well-known/senua-guard/&lt;token&gt; with it, so Senua Guard can check the site is yours (the web server must send that address to Moodle: its router, r.php). Empty: nothing is served there.';
$string['proof_served'] = 'Served at {$a} while set, so Senua Guard can check the site is yours; clear it once the sites page says the domain is proven.';
$string['proxyseen'] = 'Your request for this page came through a proxy or CDN: it carries {$a->field} ({$a->value}), and Moodle reads your address as {$a->visitor}. If {$a->visitor} is not your own address, Moodle has not been told about that proxy, and every visitor looks like the proxy to it and to Senua Guard. A form is unlocked for the address that opened it, so visitors can be refused whenever the proxy\'s own address changes between opening a form and sending it. In Site administration, Server, HTTP, set "Logged IP address source" to the field your proxy writes and "Ignore reverse proxies" to the proxy\'s addresses, or set your web server to take the visitor\'s address from the proxy you trust (the install guide, "Behind a proxy or CDN", has the setting for each one). Then reload this page.';
$string['refused'] = 'This form could not be sent. Please reload the page and try again.';
$string['reload'] = 'Reload the dashboard and try again.';
$string['retentiondays'] = 'Keep the review log (days)';
$string['retentiondays_desc'] = 'Rows older than this are deleted every day.';
$string['settings'] = 'Settings';
$string['signinadmin'] = 'Sign in as a site administrator.';
$string['site'] = 'Site label';
$string['site_desc'] = 'Names this site to Senua Guard: lower-case letters, digits and hyphens. Empty: made from the site\'s address.';
$string['summary'] = 'What is set';
$string['summary_basics'] = '{$a->mode}. Forms unlock for {$a->time}; the review log keeps {$a->days} days.';
$string['summary_connection'] = 'Connection: {$a->api}, as {$a->site}.';
$string['summary_key'] = 'Key: a key is saved.';
$string['summary_key_none'] = 'Key: no key saved yet, so nothing is sent to Senua Guard.';
$string['summary_key_refused'] = 'Senua Guard refused this key. The key is wrong, has been revoked, or its site is not yet proven, so posts are passing unjudged. On every plan a key works only for its one proved site: prove the site is yours first (the Domain proof setting). Otherwise check the key on your sites page at senuaguard.au, then paste it here again.';
$string['summary_key_refused_config'] = 'Senua Guard refused this key. The key is wrong, has been revoked, or its site is not yet proven, so posts are passing unjudged. On every plan a key works only for its one proved site: prove the site is yours first (the Domain proof setting). Otherwise check the key on your sites page at senuaguard.au, then correct it in config.php.';
$string['summary_keyed'] = 'The keyed request is on: posts are sent only as codes made with this site\'s secret.';
$string['summary_moved'] = 'Visitors whose address changed since they opened a form are let through.';
$string['summary_signedin'] = 'Signed-in users\' posts are locked too.';
$string['taskpurge'] = 'Delete Senua Guard review log rows past their retention';
$string['taskresendmarks'] = 'Send Senua Guard the review marks it has not yet taken';
$string['timeoutms'] = 'Longest wait for a verdict (milliseconds)';
$string['timeoutms_desc'] = 'Enforce mode only. A post whose verdict takes longer goes through, so a slow answer never stops a visitor.';
$string['tokenlimit'] = 'Token requests per address per hour';
$string['tokenlimit_desc'] = 'How many times one address may ask for a form\'s unlock in an hour. Past it, the address is told to wait and gets no unlock until the hour since its first request has passed, so a script asking over and over cannot fill the review log. 0 turns the limit off.';
$string['tokenvalidity'] = 'Form unlock lasts';
$string['tokenvalidity_desc'] = 'How long a form stays unlocked after the visitor\'s first interaction. A post after that is refused and the visitor reloads the page.';
