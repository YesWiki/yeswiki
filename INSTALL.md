# YesWiki installation

Not much to it (as long as it works, ahem). Unpack/upload the distribution files
into a directory that can be accessed via the web. Then go to the corresponding URL.
A web-based installer will walk you through the rest.

**Requirements**: PHP 8.3 or newer, one of the databases below, and a browser from 2023 or later.

### Minimum versions

| | Minimum | Set by | Tested in CI |
|---|---|---|---|
| PHP | 8.3 | `composer.json` | 8.3 |
| MySQL | 8.0 | `WITH RECURSIVE` in the search; 5.7 has no recursive queries | 8.4 |
| MariaDB | 10.2.7 | recursive queries (10.2.2), the `JSON` column type and functions (10.2.7) | no |
| PostgreSQL | 12 | the search index is a generated column (`GENERATED ALWAYS AS (...) STORED`) | 16 |
| SQLite | 3.27, with FTS5 and JSON1 | `remove_diacritics 2` in the full-text index (3.27), `ON CONFLICT ... DO` (3.24), `json_extract` (JSON1) | the runner's |
| Browsers, to run | Chrome/Edge 97, Firefox 104, Safari 15.4 | ES2022 loaded as native modules, `Array.prototype.findLastIndex()` and `.at()` | current Chromium, Firefox, WebKit |
| Browsers, to look right | Chrome/Edge 111, Firefox 121, Safari 16.2 | `color-mix()` in the core colours, `:has()` in the stylesheets | same |

What breaks below each one:

- **MySQL 5.7**: the install runs, then the first search fails on the recursive query.
- **MariaDB before 10.2.7**: the install fails at the migration that makes columns `JSON`.
- **PostgreSQL 11 and older**: the install fails creating the search index.
- **SQLite before 3.27, or without FTS5**: the install fails creating the full-text index. Without JSON1, every query on entry fields fails. JSON1 is built in since 3.38 and a compile option before it. Check your version with `php -r 'echo (new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn();'`.
- **Browsers before the "to run" line**: the scripts do not load, so editing, forms and the admin do not work.
- **Browsers between the two lines**, Firefox ESR 115 among them: pages work but some rules are dropped. The facet menus, for one, open neither on hover nor on focus.

The floors are what the SQL needs. Use a release its upstream still supports: MySQL 8.4, MariaDB 10.11 or later. MariaDB has no CI leg; it is covered by the MySQL leg and by `MySqlDialect` avoiding MySQL-only syntax, such as the 8.0.20 row alias in upserts.

### PHP extensions

`composer.json` is the authority and `ExtensionManifestTest` keeps it honest: every extension core
calls into is named there, and this list is checked against it.

**Required** — the wiki does not run without these:

```
ctype
curl
dom
fileinfo
filter
gd
hash
iconv
json
libxml
mbstring
openssl
pcre
pdo
session
simplexml
tokenizer
xml
xmlreader
xmlwriter
zip
```

**A database driver** — at least one, matching the database you are pointing the wiki at. The
installer only offers a driver whose extension is loaded:

| extension    | database                                            |
| ------------ | --------------------------------------------------- |
| `pdo_mysql`  | MySQL / MariaDB                                     |
| `pdo_pgsql`  | PostgreSQL                                          |
| `pdo_sqlite` | SQLite — no server to set up, good for a small wiki |

**Optional** — core checks for each at run time and does without, at a cost:

| extension      | what it buys you                                                                              |
| -------------- | --------------------------------------------------------------------------------------------- |
| `imap`         | the IMAP importer can read a mailbox (with `php-imap/php-imap`)                               |
| `intl`         | search folds accents across more scripts; without it, an `iconv` transliteration covers fewer |
| `ldap`         | LDAP sign-in providers can ask a directory; without it, they sign nobody in                   |
| `zend-opcache` | saving a setting takes effect at once instead of when the opcode cache next revalidates       |

Most of the required list is compiled into any distribution's PHP. The ones a shared host
sometimes leaves out are `gd`, `zip` and `intl`. To check a server before installing:

```sh
php -m
```

and from a git checkout, once `composer install` has run, this checks the whole set including what
the vendor libraries need:

```sh
composer check-platform-reqs
```

**Important**:
If checked out from git repository, you need to install deps via **both** package managers.  
So after downloading/synchroning files on your server, run `composer install` **and**
`yarn install`.  
You can find information about installation of `composer` [here](https://getcomposer.org).

`yarn install` is not optional for a git checkout: `javascripts/vendor/` and `styles/vendor/` are
gitignored and populated by its `postinstall` hook, so without it htmx, Ace and Leaflet are simply
absent and the wiki loads without its editors or maps.

**Upgrading an existing wiki** rather than installing a new one? See [UPGRADE.md](UPGRADE.md).

## Web installer example

If your site <https://mysite.com> is mapped to the directory `/home/jdoe/www`,  
and you place the YesWiki files into `/home/jdoe/www/wiki`, you should go to  
<https://mysite.com/wiki>.

Detailed instructions are available [in the official doc](https://yeswiki.net/?doc#/docs/fr/webmaster?id=installation).

## The first page

A new wiki holds only what it needs to run: the sandbox, the header and footer, the two menus and
the Page, Account and File forms. `files/` is empty. The home page does not exist yet, so the first
time an administrator opens it they are asked what the wiki is for: tick any of the Annuaire,
Agenda, Blog and Ressources forms, or start from an empty wiki. Visitors are told the wiki is being
set up until that choice is made.

From a terminal, `./yeswicli onboarding:apply annuaire agenda` makes the same choice,
`--all` takes every form, and no argument at all starts empty.

## Housekeeping

Everything a wiki does outside a page view goes through one queue in its own database: reindexing
search, delivering ActivityPub activities, mailing digests, syncing data sources, backups and
restores, and the periodic cleanup (old page revisions and Journal entries, expired recovery and
activation keys, the bot guard's counters). Something has to consume that queue, and
`YESWIKI_QUEUE_CONSUMER` says what. There are three modes, and a crontab running
[`messenger:consume --drain`](#--drain-a-crontab-or-by-hand) every minute is a fourth way, with the
setting left at `request`:

| Mode      | What consumes the queue                                                                                       | You set up                                     |
| --------- | ------------------------------------------------------------------------------------------------------------- | ---------------------------------------------- |
| `request` | the end of each page view, once the page has been sent                                                        | nothing (the default)                          |
| `api`     | an HTTP call to `/api/queue/consume`, POST or GET (online cron, monitor)                                      | a call, and a secret                           |
| `worker`  | a process that never returns, `messenger:consume`, kept alive by the YesWiki binary, or by systemd or similar | the setting; and a service, outside the binary |

Nothing has to be chosen: a wiki that says nothing consumes in `request` mode, under the binary
too, which is what keeps a wiki that is installed and forgotten working on shared
hosting with no shell and no cron. The cost is that work only moves when someone visits, so a quiet
wiki lags, and where PHP cannot send the page before the script ends (mod_php, CGI: the PHP that runs inside Apache, or as a plain CGI program) the visitor
waits for the pass to end. A worker has neither problem; an online cron spares the visitor, but its call lasts as long as the pass, so its client needs a long timeout (see `docs/fr/async.md`).

The mode is read from the real environment, then from `private/.env` (see `.env.example`; the only
option on a host where you cannot set environment variables), then from `queue_consumer` in
`yeswiki.config.php`, and falls back to the default:

```sh
YESWIKI_QUEUE_CONSUMER=worker
```

The binary does not set this variable, so each wiki of a farm chooses its mode. `/admin/jobs` shows
the mode in force, not where it was read: when a change seems ignored, look for the variable higher
in that list. That page and `/admin/health` raise an alert when jobs wait and nothing consumes them,
when the value is not a mode, or when the mode needs something that is missing; each alert is
explained in [the admin documentation](docs/fr/async.md).

A pass consumes what was in the queue when it began (and the scheduled tasks it found due), then
stops; what is queued meanwhile waits for the next pass. Several passes may run at once, from
several page views, an `api` call or the jobs page's button, each job being taken by one of them
only. A pass raises PHP's time limit before its first job, by steps up to 20 minutes and as far as
the host lets it, and takes no further job past 80 % of the limit it obtained; what is left waits for
the next pass. It also stops when its memory passes 80 % of `memory_limit`. A job that cannot finish
inside that limit on its own is cut and moved to the failed jobs; `worker` avoids that, as the CLI
has no time limit. A job is never declared killed while its
process still runs, however long it takes: the wiki knows at once when that process is gone, or
an hour and a minute after the job started where it cannot tell (`cache/` not writable).

### `--drain`: a crontab, or by hand

```sh
./yeswicli messenger:consume --drain
```

queues the scheduled tasks that are due (none ahead of its time), consumes what is waiting, then
exits: it never waits for more, and has no time limit, but stops when its memory passes 80 % of
`memory_limit` (run it again for the rest). It exits 0 when it ended normally, 1 on an error and 2
on a bad option.

Run from a crontab every minute, it is a valid way to consume the queue outside page views:

```
* * * * * cd /home/jdoe/www/wiki && ./yeswicli messenger:consume --drain > /dev/null
```

Install it for the user that owns the wiki's files, as the command refuses any other. Its output is
dropped so that cron does not mail you every minute; failures still show on `/admin/jobs` and in the
Journal. It is not a value of `YESWIKI_QUEUE_CONSUMER`: leave the mode at `request`. `/admin/jobs`
then shows that mode, its passes are recorded as `request`, and page views go on consuming beside
them. On a wiki set to `api` or `worker` they do not stand in for that mode: if it stops answering,
the fallback starts all the same. A pass still running a minute later does no harm, as the next one
runs beside it and each job is taken by one of them only.

`./yeswicli core:maintenance`, which the alphas ran from a crontab, no longer exists, nor does the
`maintenance_trigger` setting, which `./yeswicli migrate` removes: replace that crontab line with
the one above, and remove a `MAINTENANCE_TRIGGER` line in `private/.env`.

### `api`: an online cron

For hosts that offer a web cron but no crontab. Open `/admin/jobs` while the mode is `api` and
press "Générer un secret": it is written to the wiki's configuration as `queue_consume_secret` and
shown once. Then have the service call:

```sh
curl -X POST -H 'X-YesWiki-Queue-Secret: THE-SECRET' 'https://mysite.com/wiki/?api/queue/consume'
```

If the service can only schedule a GET without custom headers, as some hosts' crons do, put the
secret in the URL instead. Calling a GET that changes things bends HTTP on purpose, for those hosts.
The secret then ends up in access logs, so prefer the header when the service allows it:

```sh
curl 'https://mysite.com/wiki/?api/queue/consume&secret=THE-SECRET'
```

The route answers `401` to a missing or wrong secret (and to everybody while none is set), and `200` otherwise, even
while another pass runs (both run side by side), with
`{"handled": 3, "remaining": 0, "durationMs": 412, "stopReason": "empty"}`. Have it called every
minute, or as often as the service allows. A call lasts as long as the jobs that were waiting when it began, which nothing bounds, so
give the service a long timeout. Replacing the secret from the same page cuts off the old one at
once.

### `worker`: a process that stays up

Under the YesWiki binary, see [below](#worker-under-the-yeswiki-binary): the binary keeps the
process up, and there is no service to write.

`messenger:consume` waits for messages and runs them as they come, and queues the scheduled tasks
itself. It stops after `--time-limit` seconds (default 3600), when its memory passes
`--memory-limit` (default 128M), or after `--limit` messages, and the process manager starts it
again. These are checked between two messages and never cut one. PHP's own `memory_limit` does: keep
it well above `--memory-limit`, hence the `-d memory_limit=256M` in the unit below.

First tell the wiki itself that this is the mode, where the web side reads it: put
`YESWIKI_QUEUE_CONSUMER=worker` in `private/.env` (or `'queue_consumer' => 'worker'` in
`yeswiki.config.php`). The service below does not need to carry the variable, and one set only in
the unit would never reach php-fpm or Apache: visitors would keep consuming at the end of their page
views, and `/admin/jobs` would show `request`. Then a systemd unit,
`/etc/systemd/system/yeswiki-queue.service`:

```ini
[Unit]
Description=YesWiki background jobs for mysite.com
After=network.target mysql.service

[Service]
# The user that owns the wiki's files, i.e. the one the web server runs as
User=www-data
WorkingDirectory=/home/jdoe/www/wiki
ExecStart=/usr/bin/php -d memory_limit=256M /home/jdoe/www/wiki/src/commands/console messenger:consume --time-limit=3600 --memory-limit=128M
Restart=always
RestartSec=5
TimeoutStopSec=30

[Install]
WantedBy=multi-user.target
```

then `systemctl enable --now yeswiki-queue`. With the `pcntl` PHP extension, SIGTERM lets the
message in hand finish before the process exits; without it, the message is cut, and the next pass
moves it to the failed jobs as killed. Run one unit per wiki. `/admin/jobs` lists the consumers that ran and raises an alert
if one restarts in a loop.

The consumer stops by itself, between two messages, once the wiki's configuration changed (a
setting saved, `private/.env` edited) or its compiled container was emptied (`migrate` after an
upgrade, `cache:clear`), and exits 0, for its unit to start one on what is there now: keep
`Restart=always`. Setting the wiki's status (a backup, a hibernation) is such a change too. After an
upgrade, `systemctl restart yeswiki-queue` makes that immediate.

### `worker` under the YesWiki binary

Under the YesWiki binary (`yeswiki serve`, a farm included), a wiki consumes in `request` mode
unless it asks for `worker` with `YESWIKI_QUEUE_CONSUMER=worker` in its `private/.env`: a consumer
kept alive is a PHP process per wiki, whose memory a wiki pays only if it wants work that moves
without visits, or jobs longer than a page's time limit. There is no service to write: the binary
starts `messenger:consume --supervised` for every wiki it serves, and a wiki in another mode exits
it at once and is left alone until the binary restarts, or, for a farm, until it is reloaded. For the wikis in `worker`, it relays the
consumer's output to its own log prefixed with the wiki's name, and restarts it with a growing delay
(up to a minute) if it keeps exiting. A farm reloaded with SIGHUP starts and stops consumers with its
list of wikis, and is when a wiki's change to or from `worker` takes effect; a wiki closed and
reopened starts its new consumer at once, beside the old one while that one leaves. A systemd unit
kept from before the binary is not needed: remove it. Left in place it does no harm, as both
consumers run and each message is claimed by one of them only, but it is one more PHP process for
the same work.

## Installation through Docker

Instructions can be found [here](./docker/README.md)
