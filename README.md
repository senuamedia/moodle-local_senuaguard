# Senua Guard for Moodle

Senua Guard (`local_senuaguard`) is a local plugin for Moodle 5.0 and 5.1 that protects the site's forms from spam and
abuse. Every form on the site stays locked until a person interacts with the page; a post without a valid token, or
with the hidden trap field filled, is refused before Moodle handles it; every post that gets through is kept in the
site's own review log, with a dashboard, reports and downloads; and, with your Senua Guard API key, log-ins, sign-ups,
the other posts the lock lets through and signed-in people's forum posts and messages are sent to Senua Guard for a
verdict, kept on each post's row, and in enforce mode a forum post judged `BLOCK` is held for the course's teachers,
while any other post judged `BLOCK` is refused; an administrator's Allow releases a held forum post, and every Allow and
Mark as spam is sent to Senua Guard.

## Requirements

- Moodle 5.0 or 5.1, on PHP 8.3 or later.
- Nothing else: the shared PHP client core is bundled in `classes/local/guard` (declared in `thirdpartylibs.xml`).
- For verdicts: a Senua Guard plan and its API key. The form lock and the review log work without one.

## Installation

1. Copy this repository's files to `local/senuaguard` in your Moodle (Moodle 5.1: `public/local/senuaguard`), or install the
   release's zip at Site administration > Plugins > Install plugins.
2. Visit Site administration > Notifications, or run `php admin/cli/upgrade.php`. No setting is needed for the lock.

Uninstall it at Site administration > Plugins > Plugins overview (or `php admin/cli/uninstall_plugins.php
--plugins=local_senuaguard --run`): Moodle removes its four tables, the review log among them, and its settings.

## Configuration

Site administration > Plugins > Local plugins > Senua Guard:

- **Settings**: "What is set" first, then the protection mode (Monitor, the default; Enforce; Off), how long a form
  stays unlocked, how many token requests one address may make in an hour (600 by default, 0 for no limit: past it
  the token route answers 429 with no token and the dashboard counts it; the plugin's own table keeps a keyed digest of
  each request's address, never the address, and the daily task removes rows past the hour), how many days the review
  log keeps a post, whether signed-in users' posts are locked too, the API address (empty: Senua Guard's own,
  `https://api.senuaguard.au`), the site label (empty: one made from the site's address), the API key (the only setting
  verdicts need; the page never shows a saved key, only that one is saved: type a new one to replace it, or leave the
  field empty to keep it; `$CFG->local_senuaguard_key` in `config.php` instead keeps it out of the database), the
  domain proof, the longest wait for a verdict, and "Send the keyed request" (off by default)
  with "Make a new secret when saved" (below). If Senua Guard refuses the key (a wrong key, one that has been revoked,
  or one whose site is not yet proven: on every plan a key works only for its one proved site), posts go through
  unjudged and "What is set" says so in place of "Key: a key is saved.": "Senua Guard refused this key. The key is
  wrong, has been revoked, or its site is not yet proven, so posts are passing unjudged. On every plan a key works only
  for its one proved site: prove the site is yours first (the Domain proof setting). Otherwise check the key on your
  sites page at senuaguard.au, then paste it here again." The message goes once a different key is saved, or once Senua
  Guard judges a post. Only the time the refusal was first seen is kept.
- **Dashboard**: the review log, its filters, the reports and their downloads, for site administrators.

With "Send the keyed request" on (off by default), the post's method, address, headers and body, and the visitor's
address, are sent only as codes made on the site with its own secret, so Senua Guard never receives the text: every
word is replaced by its code, and the header names and the punctuation between words are kept. The site's host as the
visitor used it, the key, the label, `moodle/<version>`, the mode and the secret's id (which reveals nothing of the
secret) are sent as they are. The secret is made when the plugin is installed (or by the upgrade, on a site installed
before), kept in the plugin's configuration as a password setting, never shown and never sent; "Make a new secret when
saved" replaces it, only when it may be known outside the site, since every code changes and Senua Guard learns the
site again from the posts marked after. A block's positions are shown in the review log over the post's own words, and
an administrator's Allow or Mark as spam is sent back as the same coded request. Upgrading from an earlier release runs
the plugin's upgrade, which adds the review log's column for the keyed request.

The modes:

- **Monitor** (the default): the lock refuses a post without a valid token as in every mode; no post is refused or
  held for its verdict. The verdict is asked in Moodle's own shutdown, after the response (on PHP-FPM, once
  `fastcgi_finish_request` has finished it; under another server, such as PHP's built-in one, at the end of the request,
  so the visitor waits at most the longest wait), and is recorded only.
- **Enforce** asks before Moodle handles the post, waiting at most the longest wait (100 ms by default): a post judged
  `BLOCK` (a sign-up, a log-in, a message) is refused with 403. A forum post judged `BLOCK` (as spam by its message,
  or for anything else) is held, never refused, and Allow in the review log releases it. Moodle's
  forum keeps no moderation queue, so its own states that keep a post from the participants while the course's
  teachers see it are used: a held reply is saved as a private reply to its own author (its author sees it as posted;
  those with `mod/forum:readprivatereplies`, teachers and managers by default, see it marked private and can delete
  it), and a held new discussion has its display period ended (hidden from everyone without
  `mod/forum:viewhiddentimedposts`, never mailed; its teachers release it by clearing the display period, or delete
  it; with Moodle's timed posts off it stays visible). The person sees Moodle's own outcome of a saved post, and the
  review log keeps it as Held. Every other answer, and none in time, lets it through.
- **Off**, or no key, sends nothing.

How it works:

- **The lock.** Every page gets the page script (through Moodle's standard head hook). It adds a hidden token field and
  a hidden trap field to every POST form and, at the visitor's first interaction, fetches a token from
  `local/senuaguard/token.php` (bound to the visitor's address and browser, used once). Moodle's own AJAX calls carry a
  token in a header.
- **Refused before it lands.** Moodle's `after_config` hook runs the gate before any page's code: a post from an
  anonymous visitor (the log-in, sign-up, forgotten-password and support forms, guest posts) without a valid token is
  answered 403 and counted only. Web services, the mobile app, cron and signed-in people's posts are not locked (a quiz
  attempt can outlast any token); a setting locks signed-in people's posts too.
- **The posts judged**: log-ins and sign-ups, and every other post the lock checks and lets through (forgotten-password
  and support requests, guest posts); and signed-in people's forum posts (the post form and Moodle's inline reply) and
  messages, which the lock does not cover but which are judged and kept in the log all the same. Never asked: page
  views, posts the lock refused, web services, the mobile app's token, cron, this plugin's own routes, and signed-in
  people's other posts. With signed-in people locked too, Moodle's AJAX calls from their pages carry a token as every
  locked post does, but only a forum post or a message among them is written to the log and judged.
- **Moodle's own HTTP client.** Every request to Senua Guard goes through Moodle's `curl` class, so the proxy set in
  Site administration, Server, HTTP, and the blocked hosts and ports of Site administration, Security, HTTP security,
  apply to it (Senua Guard's API is `https://api.senuaguard.au`, on port 443). The plugin has the class verify Senua
  Guard's certificate and name, which Moodle's `curl` class does not do by default.

## The domain proof (every plan)

On every plan a key judges only once Senua Guard has checked the site is yours: paste the one-time token from the Senua
Guard sites page into Settings, Domain proof, and the plugin answers `https://<domain>/.well-known/senua-guard/<token>`
with the token alone (`text/plain`), and anything else under `/.well-known/senua-guard/` with 404, until the field is
cleared; with it empty the plugin serves nothing there. The web server must hand that address to Moodle's `index.php`
with a rule of its own. Moodle's router, `r.php`, is not enough: it runs without Moodle's full setup, so the plugin's
hook never sees the address and the router answers its own 404 (the journey's E-JRN-6). With Moodle's routing set up
(`FallbackResource /r.php`), add the rule before it:

- Apache: `RewriteEngine On` and `RewriteRule ^\.well-known/senua-guard/ /index.php [L]`, in the site's configuration
  or its `.htaccess`.
- nginx: `location ^~ /.well-known/senua-guard/ { rewrite ^ /index.php last; }`.

Otherwise put the token in a file at that address by hand, as the sites page says.

## Privacy

- **Kept on the site**: the review log, in the site's own database. Each post that gets through is written to it first,
  with its fields (never a password or card value), then given its verdict. Rows are deleted after the retention
  setting (90 days by default) by a daily task.
- **Moodle's privacy tools** (the plugin's privacy provider) export and erase a person's rows: those they posted signed
  in, those posted before they signed in whose fields hold their email address (a sign-up, a forgotten-password
  request), and the marks they made in the dashboard (erase takes their name off a mark and keeps the mark).
- **Sent to Senua Guard**, with a key, in monitor or enforce mode: the post's method and address, its request headers
  except cookies, `Authorization` and the headers that carry an IP address (`X-Forwarded-For` and the like), its body
  as sent except that no password leaves the site (the value of each
  password field, Moodle's `password`, `newpassword1` and `newpassword2` and every field the page script marks as a
  password or card field, is replaced by one fixed value), the visitor's address as Moodle reads it, the site's host,
  the key, the label, `moodle/<version>` and the mode, to the address set; and for a forum post (the post form, or
  the forum's own inline reply and new discussion), its message a second time in a field of its own (`X-Senua-Text`,
  at most 8 KiB, never with the keyed request), so Senua Guard's spam reading reads the message alone. A log-in, a
  sign-up and a password reset carry no message. The privacy provider declares it as an external location.
- **Marks sent to Senua Guard:** what was sent for a post's verdict (as above: no cookie, `Authorization` or password
  value) is kept with its row for as long as the row, and when an administrator marks the post Allow or Mark as spam
  it is sent to Senua Guard again with the mark, so the service learns from it; a mark the service has not taken is
  sent again by the hourly task.

## Tests

The plugin's PHPUnit tests use
Moodle's own test bases (`advanced_testcase` and the privacy provider's test case): with Moodle's PHPUnit set up,
`vendor/bin/phpunit --testsuite local_senuaguard_testsuite`.

## What it does not do

Senua Guard reduces spam, abuse and attacks; it does not stop all of them, and some unwanted requests will still get
through. Use it as one layer of your site's defence, alongside keeping your platform and its extensions updated,
strong passwords with two-factor sign-in, tested backups and your host's security. To the extent the law allows,
Senua AI is not liable for a compromise of your site or for lost business. The software is provided under its licence
without warranty, and the Senua Guard service under its terms (https://senuaguard.au/terms/), which keep your rights
under the Australian Consumer Law.

## Support

Report bugs and ask for features in this repository's issues
(https://github.com/senuamedia/moodle-local_senuaguard/issues), or email senuaguard@senuaai.com. Guides for installing
and using Senua Guard are at https://senuaguard.au/support/kb/.

## Licence

GNU GPL v3 or later. The page script (`forms.js`) is Apache-2.0 OR GPL-2.0-or-later and the dashboard (`dashboard/`)
Apache-2.0, both Senua AI's own, used here under the GPL v3. Copyright 2026 Senua AI Pty
Ltd.
