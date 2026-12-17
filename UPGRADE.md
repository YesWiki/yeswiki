# Upgrading to YesWiki Ectoplasme

Ectoplasme is a **major** release. It removes legacy subsystems, renames every French
identifier a page body or a template can contain, and moves data between tables. Upgrading a
Doryphore wiki is not a file swap.

**The goal is that `migrate` does all of it.** Most of it already does — 66 migrations ship with
this release and they cover every schema and stored-content change listed below. What is left in
[Still by hand](#still-by-hand) is the residue, and each entry there says whether a migration can
absorb it and what is tracked to do so. If you find yourself doing something by hand that is not
in that list, that is a bug in this document.

---

## Before you start

**Take a backup, and check you actually have one.**

```bash
./yeswicli core:archive
```

This works on all three drivers. Two things worth knowing if you are upgrading from an earlier
Ectoplasme pre-release rather than from Doryphore:

- **PostgreSQL could not produce a database backup at all** until this release — there is no
  `SHOW CREATE TABLE`, so the table structure was simply never exported. It is rebuilt from the
  system catalogs now.
- **SQLite could produce one, but it could not be restored** once the wiki had a search index. The
  FTS5 virtual table's internal storage was dumped as though it were ordinary data, and replaying
  the archive died part-way through. That is the worse of the two failures, because it surfaced at
  restore time — the archive looked fine right up until the moment it was needed.

If you are holding an archive taken by an earlier Ectoplasme pre-release, take a fresh one after
upgrading and keep that instead. Do not skip this step: everything below is a one-way change.

### Requirements

|            | Doryphore     | Ectoplasme                                                                                          |
| ---------- | ------------- | --------------------------------------------------------------------------------------------------- |
| PHP        | 7.4+          | **8.3+** (8.3, 8.4 and 8.5 are tested in CI)                                                        |
| Database   | MySQL/MariaDB | **MySQL/MariaDB, SQLite or PostgreSQL** — all three are supported and tested                        |
| Extensions |               | `ctype curl fileinfo filter gd iconv json mbstring pcre pdo zip` + the PDO driver for your database |

---

## The upgrade

1. **Back up** (above).
2. **Replace the code.** Either `./yeswicli upgrade`, or the `{{update}}` admin screen, or
   unpack the release over your instance by hand.
3. **Regenerate the autoloader.**

   ```bash
   composer install
   ```

   Not optional, and not covered by replacing the files. PHP namespaces are mapped in
   `vendor/composer/autoload_psr4.php`, which composer writes — it is not read from
   `composer.json` at runtime. Ectoplasme splits the application into eleven namespaces
   Doryphore did not have (`YesWiki\Import\`, `YesWiki\Render\`, `YesWiki\Content\` and the
   rest), so an instance whose files were swapped without this boots with an autoloader that
   cannot see most of the code.

   If you skip it you get a container error naming whichever file sorts first in the first
   namespace it failed on — for example `Expected to find class
"YesWiki\Import\Service\ImapImporter" … but it was not found!`. **That file is fine**; it
   is a symptom, not the cause. YesWiki now detects this at boot and says so instead.

   Restart PHP-FPM afterwards if you run an opcode cache, or it will keep serving the old map.

4. **Run the migrations.**

   ```bash
   ./yeswicli migrate
   ```

   The `{{update}}` screen runs them too, so if you upgraded that way they have already run.

   Coming from Doryphore's own `{{update}}` screen, the wiki finishes the job itself. That
   updater skips `themes/` and never runs a migration, so the requests after it reinstall the
   core through Ectoplasme's updater to bring the default theme, then run `migrate` and show
   what it did. This happens for whoever asks first, signed in or not: before the migrations,
   Ectoplasme cannot tell an admin from anyone else. It only happens while
   `private/doryphore/.move-pending` exists, and a lock keeps a second request out (it gets a
   503 and a `Retry-After`). If a migration fails, the mark stays and the next request tries
   again. On a farm instance the shared program is not touched, and the page says to run the
   update from the source install.

   Run `yeswicli` as the user the web server writes the wiki with, the owner of
   `yeswiki.config.php`. Run as root, it would leave root-owned files the web server can no
   longer write, so it refuses and prints the `sudo -u <owner> …` command to use instead. If
   root already left files behind, `./yeswicli core:fix-ownership`, run as root, gives them back.
   `YESWIKI_CLI_ANY_USER=1` skips the check, for a container that maps users its own way.

   `migrate` ends by emptying `cache/container/` and `cache/templates/`. The compiled container
   is keyed on the config, the kernel and `composer.lock`, not on the source files, so a
   release that adds a service class inside an existing module would otherwise keep serving the
   old container. `./yeswicli cache:clear` does the same on its own, whenever you pull code;
   `./yeswicli cache:clear --all` empties the whole of `cache/`, thumbnails and remote copies
   included, keeping only the lock files of the background queue and of a running backup.

   > **Read the output.** `migrate` prints one line per migration and **exits 0 even when a
   > migration fails** — `MigrationService` collects per-migration errors into a message list
   > rather than aborting. A failure looks like `AU_ERROR | Migration X (date) failed with
error ...`, and the migration stays pending, so fixing the cause and re-running is safe.
   > Do not read a zero exit status as success; grep the output for `AU_ERROR`.

5. **Restart the background queue's consumer, if it runs as a service** (the `worker` mode):

   ```bash
   systemctl restart yeswiki-queue
   ```

   It notices on its own that `migrate` emptied `cache/container/`, stops before its next message
   and is started again by its unit (`Restart=always`), so it does not run old classes against the
   new schema. Restarting it by hand makes that immediate and does not depend on the unit. Under
   the binary there is nothing to do: the upgrade restarts everything.

6. **Work through [Still by hand](#still-by-hand).**
7. **Tell your users about passwords** (see [Passwords](#passwords)) — some of them will be
   signed out and unable to sign back in until they reset.

Migrations are idempotent and re-runnable. `./yeswicli migrate` on an up-to-date wiki prints
`No migrations to run`.

### If you run the self-contained binary

The binary does all seven steps as one command, and it replaces itself on the way:

```bash
yeswiki upgrade
yeswiki upgrade --farm     # every wiki one level under the directory
```

It asks `repository.yeswiki.net` — and nowhere else — whether a newer release has been published,
verifies it offline against a signing key compiled into the binary, renames the new executable over
the old one, and then hands the migration to the binary that just arrived. There is no separate
`composer install`: the code is inside the executable.

**A download that does not verify is deleted rather than installed**, and the running binary is
untouched. That check is not transport security: an ed25519 signature made offline by the project
is the only thing that says a release came from us, and a binary that rewrites its own executable
needs more than a TLS handshake to decide that.

**A read-only deployment does not replace itself**, and says so by name:

```
this binary cannot replace itself: /opt/yeswiki is not writable, so the image or the package
owns this binary. Roll the image, or upgrade the package, and run `yeswiki migrate` afterwards
```

That is decided by writing to the Program root rather than by sniffing for a container, because
`/.dockerenv` and `KUBERNETES_SERVICE_HOST` have both been wrong before and answer wrongly for a
writable container somebody genuinely wants to self-update.

Which leads to the half that applies to every image and package deployment:

```bash
yeswiki migrate            # write the program, migrate, replace nothing
yeswiki migrate --farm
```

Run it **once**, as a job, after the new executable is in place. There is no migration-on-boot:
it would happen inside some visitor's page request, and two replicas starting together would both
try. `yeswiki upgrade --no-download` is the same thing spelled for a machine that upgrades some
other way.

Old programs are kept, so going back is repointing rather than restoring:

```bash
yeswiki upgrade --back-to ~/.local/share/yeswiki/program-5.0.0-alpha1 --farm
```

They are pruned the next time the new version serves, and never below one spare — that spare is
what `--back-to` needs. **Repointing cannot undo a migration that has already run**, which is why
step 1 is still a backup.

---

## What migrations do for you

Nothing in this section needs your attention. It is here so you can tell whether a change you
notice was intended, and so the list of what is _not_ automated is meaningful by contrast.

**Tables.** `acls`, `nature`, `users`, `referrers` and `links` are dropped. Their contents move
into `pages` rows first where they still exist as concepts — users and uploaded files are now
Content, with their own forms. `pages` gains `metadata`, `type` and `parent` columns.

**Page bodies become JSON.** Every `pages.body`, for every revision, of every Content type.
Keywords move out of `triples` into `body.keywords`.

**Form and entry bodies are re-keyed to English.** `bn_id_nature` → `id`, `id_fiche` → `tag`,
and the rest; form templates (`bn_template`) become native JSON field objects; the five
pseudo-fields (`titre`, `acls`, `metadatas`, …) are extracted out of the template into real
form properties.

**Content sitting on a tag the router now owns is renamed off it** — reserved tags, plus
`search`, `dashboard` and `admin`. Such a page was unreachable by its own name; renaming is the
only thing that gives it a URL back. Its triples follow it.

**The search index is created and every Content queued for it.** If it ever looks stale or
incomplete, `./yeswicli search:reindex --all` queues every Content again.

**`maintenance_trigger` and `./yeswicli core:maintenance` are gone.** The housekeeping is a set of
scheduled tasks of the background queue now, consumed as the queue's mode says (the end of page
views by default). The migration removes the setting and chooses no mode in your place. A crontab
that ran `./yeswicli core:maintenance` now fails with "command not defined": replace that line with
`./yeswicli messenger:consume --drain`, run every minute, which leaves the mode at `request`. The
other ways to consume the queue outside page views are the `worker` mode (a process kept alive by
systemd or similar) and the `api` mode (an online cron calling `/api/queue/consume` every minute);
see INSTALL.md, Housekeeping. A `MAINTENANCE_TRIGGER` line in `private/.env` is not migrated and does nothing any
more: remove it. The migration says so as it runs, whenever it removed the setting.

**The background queue keeps what it did in a table of its own,** `queue_history`, beside its
`queue` table, not in the Journal: `/admin/jobs` shows it, and `/admin/logs` lists only the queue's
errors. It keeps 7 days, set by `queue_history_purge_time`; a wiki that ran a development build of
this version and set `journal_queue_purge_time` should rename that setting, which is no longer read.
Backups leave both tables out, and a restore leaves them as they are.

**Page markup becomes Markdown**, with the tags of block actions (`{{section}}`, `{{grid}}`,
`{{col}}`, `{{panel}}`…) each on a line of its own, the only shape the editor shows as a
component. A wiki converted before that last rule can catch up with
`./yeswicli content:reformat`: it saves a new revision of each page it changes, and
`--dry-run` lists them first.

**Layout pages become configuration.** `PageTitre`, `PageMenuHaut` and `PageRapideHaut` become
`layout_*` config keys; `LookWiki` is retired and its links point at `admin/preset`. `PageCss`
becomes `custom/styles/custom.css`: its CSS is written there, or added to the end if the file
already exists and does not hold it yet, and the page is then deleted with all its revisions.
A wiki upgraded before this rule kept the page, and the Markdown conversion later put a `\` at
the end of its lines; a later migration takes those off, folds what is missing into
`custom.css` and deletes the page.

**Your presets are rewritten, and get shorter.** This covers `custom/css-presets/*.css` and
`custom/themes/*/presets/*.css`, whether they still use Doryphore's nine variables
(`--primary-color`, `--main-text-fontfamily`, ...) or an earlier Ectoplasme vocabulary. A
Doryphore preset comes out complete in one step: its colours become `--yw-primary`,
`--yw-secondary` and `--yw-tertiary`, its text colour becomes `--yw-ink-on-light`, its two font
variables become `--yw-font-body` and `--yw-font-heading`, and the six heading colours point at
the brand colours the way margot coloured them (h1 and h2 primary, h3 secondary, h4 to h6 the
second secondary). Its `@font-face` rules are kept and still point at the files in
`custom/fonts/`. A Google Fonts `@import` is replaced by the same fonts downloaded into
`custom/fonts/`; if the download fails (no network, no proxy), the `@import` is kept at the top
of the file and `migrate` says so, so the font still loads from Google rather than silently
falling back.

A Preset used to declare 49 values; it now
declares the 31 that are _decisions_, and core computes the rest — every hover colour, the
muted text, the border shades, the focus ring, the panel and ink behind each status colour,
the shadow colours and the corner radii. The eleven spacing steps become three, and the
measures become sliders rather than lengths you type. What each of your files still said is
carried over; the top bar's and footer's colours, a colour for each of the six heading levels
and the multipliers are seeded from what your preset already implied, so nothing is left blank
and nothing is flagged incomplete. Heading _sizes_ are new — until now a heading's size was the
browser's business and not a Preset's — so they start from core's ramp.

**The `colored-navbar` theme style is gone**, because the top bar's colours are a Preset's
now (`--yw-navbar-bg`, `--yw-navbar-text`). If you were using it, the migration gives your
presets its coloured bar and puts your `favorite_style` back to the theme's default — so the
bar looks the same, and it is now a colour picker on `admin/preset` rather than a stylesheet
in a different screen. margot's default style, `margot.css`, also drew the bar in the primary
colour, so a wiki on it gets the same coloured bar.

Spacing is also **two numbers per step now** — vertical and horizontal — because text is wider
than it is tall. Your converted preset gets its old value on the vertical axis and core's ratio
on the horizontal, so it stays proportionally as tight or as roomy as you had it.

**Expect the spacing to shift.** Collapsing eleven steps to three remaps 890 rules: the
widest gaps get narrower (`6rem` → `2rem`) and the commonest one tightens slightly (`1rem` →
`0.75rem`). Headings also get explicit sizes where they previously took the browser's, so a
heading may be a little larger. All three are one slider each on `admin/preset` if the result
is not what you want.

**Per-action ACLs are re-keyed to the new action names.** This one is worth knowing about
because of what it prevents: per-action permissions live in your config under
`permissions.action.<name>`, and renaming `{{gererdroits}}` to `{{adminacls}}` would have
orphaned the entry and fallen back to `*` — everybody. A restriction silently becoming
world-readable is why this was not deferred with the rest of the rename work.

**Your config file is read as-is.** `wakka.config.php` is still found if you have not renamed it
to `yeswiki.config.php`; `$wakkaConfig` is accepted as well as `$yeswikiConfig`; `mysql_host`
and friends map to `db_host`, `wakka_name` to `yeswiki_name`; `debug: 'yes'` becomes `true`; and
`base_url` values containing `/wakka.php?wiki=` are rewritten. There is nothing to edit.

**Old template names in stored content still resolve.** `{{entrylist template="liste.tpl.html"}}`
finds `liste.twig`. The name is user data and was left alone deliberately — only the engine
behind it changed.

**The administrative log becomes the Journal.** `LogDesActionsAdministratives{Ymd}` was a wiki
page per day, one full page revision per logged event, in whatever language the wiki spoke that
day. It is a table now, read at **`/admin/logs`**: filterable by who, what, when, and whether it
was an act or an error, and phrased in the language you are reading it in. Your existing log pages
are **imported before they are deleted** — every line, with its date and its author, and the
French sentence kept verbatim — and the tags they held come back to the namespace.

Two things to know about it. **It keeps a year of acts and a fortnight of errors**
(`journal_audit_purge_time` and `journal_diagnostic_purge_time`): if you want more of your old
trail than a year, raise the first setting _before_ you migrate, because the next housekeeping pass
applies it. And **every event also goes to stderr as a JSON line**, which is where to look when the
database is the thing that is broken — `journalctl`, `docker logs`, or whatever collects your
process's output.

**Errors stop being a blank page.** There was no exception handler at all: on a production wiki an
uncaught exception went wherever your host happened to point PHP. There is one now, and what broke
is in `/admin/logs` and on stderr. No stack trace is stored anywhere — frames are written
`Class::method(string, array<7>)`, types only, never values — so an aggregated log cannot leak a
password somebody passed to a function.

**A wiki can tell you it is unwell.** `/admin/health` runs a set of checks fresh every time you
open it — PHP version, the extensions `composer.json` says are needed, room on the disk, whether
the bucket answers, whether an update _you are allowed to apply_ is waiting. Nothing is recorded
and nothing needs acknowledging: fix something and it stops being listed. A red badge appears in
the top bar only when something is genuinely broken and you can do something about it.

---

## Still by hand

### 1. Action names in files on disk

Twenty action names and forty-five parameter names became English.

**In page bodies this is migrated for you** — `RenameActionsAndParametersInBodies` rewrites every
revision of every row, resolving each call's parameters against the action name as it finds it,
and leaves parameter values and template filenames alone. It names the rewritten pages in
`yeswicli migrate`'s output. Nothing to do.

**In files, it is not.** A squelette, theme template or custom template that calls an action by
its French name — as wiki syntax or through Twig's `action('...')` helper — is yours to fix:
silently editing your theme from a database migration is not something an upgrade should do. The
migration **names** every such file, and keeps naming them: it is a Health check, so `/admin/health`
still lists them after the upgrade and stops the moment you have fixed them. Use
`docs/action-name-renames.json` as the mapping.

The renames, for reference when fixing those files:

| old                                    | new                                   |
| -------------------------------------- | ------------------------------------- |
| `{{bazarliste}}`                       | `{{entrylist}}`                       |
| `{{bazarcarto}}`                       | `{{entrymap}}`                        |
| `{{bazartable}}`                       | `{{entrytable}}`                      |
| `{{bazarexport}}` / `{{bazarimport}}`  | `{{entryexport}}` / `{{entryimport}}` |
| `{{bazarfollow}}`                      | `{{entryfollow}}`                     |
| `{{bazaruserpage}}`                    | `{{entryuserpage}}`                   |
| `{{bazarlistecategorie}}`              | removed, see below                    |
| `{{calendrier}}`                       | `{{calendar}}`                        |
| `{{abonnement}}` / `{{desabonnement}}` | `{{subscribe}}` / `{{unsubscribe}}`   |
| `{{nuagetag}}`                         | `{{tagcloud}}`                        |
| `{{valeur}}`                           | `{{value}}`                           |
| `{{gererdroits}}`                     | a link to `admin/content`             |
| `{{gererthemes}}`                     | `{{adminthemes}}`                     |
| `{{ariane}}`                           | `{{breadcrumb}}`                      |
| `{{doubleclic}}`                       | `{{doubleclick}}`                     |
| `{{barreredaction}}`                   | `{{editbar}}`                         |
| `{{titrepage}}`                        | `{{pagetitle}}`                       |
| `{{moteurrecherche}}`                  | `{{searchform}}`                      |

**Four of those names are deprecated spellings now, not actions.** `{{entrymap}}`,
`{{entrytable}}`, `{{entryuserpage}}` and `{{calendar}}` are one action, `{{entrylist}}`, with a
template pinned. They keep working and pages containing them need no edit, but three things follow
from there being one action rather than five:

- **They answer to `entrylist`'s permission.** A permission set on the old name is not consulted
  any more, and the upgrade removes it rather than leaving it to look effective. If one of them was
  restricting who may list entries, set that permission on `entrylist`. The removal is printed by
  `yeswicli migrate` with the value it had.
- **The actions builder writes `{{entrylist template="…"}}`**, never a deprecated name. Opening a
  page that contains one still opens the right settings.
- **`{{entrytable}}` now draws a table.** Written without a template it used to render the wiki's
  default list template, which is the accordion, because the action of that name passed no template
  of its own. It is pinned to `tableau` now, which is what the name always claimed.

`{{bazar}}` **keeps its name.** It is the BazaR admin console rather than an entry, `bazar` is
the product's own word for that screen, and it is the most widely written action call in the
ecosystem.

Parameter **values** and template filenames are user data and unchanged, so
`{{searchform template="moteurrecherche_button.twig"}}` is correct and deliberate: the action
moved, the filename did not.

**No handler was renamed**, so no URL changed. `/MyPage/revisions`, `/MyPage/raw`,
`/MyPage/iframe` and the other 21 all still work — inbound links and bookmarks are safe. This
was the risk the rename work was most worried about, and it turned out not to exist: every
handler name was already English.

**Two parameters are not migrated anywhere, because they are URL query parameters**:
`?tri=` on the `listpages` handler (now `?sort=`) and `?utilisateur=` on `rss` (now `?user=`). A
migration cannot rewrite a link somebody has already shared or bookmarked. If you have published
such links, republish them with the new spelling.

### 2. `custom/` and `tools/` are set aside, to port one at a time

Extensions now live in `extensions/` (shared, in the source tree) and `custom/extensions/`
(per-instance). **`tools/` is not scanned at all.** And a Doryphore `custom/` usually holds PHP
written against classes that are gone (`custom/fields/*.php` extending
`YesWiki\Bazar\Field\BazarField`, for one), which stops the wiki from booting at all.

So the first boot of a Doryphore wiki moves both out of the way, before anything is loaded. A
wiki counts as Doryphore when its configuration names an older `yeswiki_version`, or when
`tools/autoupdate/` or `wakka.php` is still on disk: Doryphore's update screen writes
`ectoplasme` into the configuration before Ectoplasme has ever run, so the version alone misses
it.

```
private/doryphore/custom/      the whole of custom/
private/doryphore/tools/       the whole of tools/
private/doryphore/root/        Doryphore's own program files: includes/, setup/, wakka.php...
private/doryphore/README.md    what moved, and which tools were extensions rather than core
```

The same boot renames `wakka.config.php` to `yeswiki.config.php`, empties the compiled caches,
resets the opcode cache and answers with a redirect, so the next request runs on the new files
and nothing compiled while Doryphore's were still cached.

The look of the wiki holds no code, so it is copied straight back into `custom/`:
`css-presets/`, `themes/*/presets/` (CSS only), `fonts/`, `images/` and `styles/` (CSS only).
The migrations then rewrite those presets for Ectoplasme, and the wiki keeps its colours and
fonts. The originals stay in `private/doryphore/custom/`.

A wiki upgraded before this rule had its presets and fonts moved aside with everything else, so
it came up with core's colours and Inter. A later migration copies `css-presets/`,
`themes/*/presets/`, `fonts/` and `images/` back from `private/doryphore/custom/` (only what
`custom/` lacks, through the storage layer, so a bucket works too), rewrites the presets, and
says whether the `favorite_preset` in your configuration is found again.

`migrate` prints the list. `private/` is never served, so none of that PHP can be reached from the
web. The wiki comes up stock, and you bring back what is still needed, one piece at a time, once it
works on Ectoplasme:

```bash
mv private/doryphore/tools/myextension custom/extensions/myextension   # after porting it
```

**Keep `private/doryphore/` while it exists**, even empty: it is what tells YesWiki the move was
done, so a `custom/` you build afterwards is never moved again.

One rename you will hit immediately if your extension declares a **custom field type**: the
attribute that registers a field's keywords is namespaced now. `#[\Field([...])]` no longer
resolves, and a field class with no attribute the factory can read is **not registered under any
name at all** — `FieldFactory::create()` returns `false` for that type, so the field vanishes from
every form that used it.

```diff
  namespace YesWiki\MyExtension\Field;

+ use YesWiki\Content\Attribute\Field;
  use YesWiki\Content\Field\BazarField;

- #[\Field(['myfield'])]
+ #[Field(['myfield'])]
  class MyField extends BazarField
```

The same applies to `#[\PreparesTemplate([...])]` on a `PrepareData…` class, which becomes
`use YesWiki\Content\Attribute\PreparesTemplate;`. Both attributes live with the service that
reads them instead of in the global namespace, so an extension can no longer break core by
declaring a class of the same name. `extensions/helloworld/fields/AlertField.php` is the worked
example.

> **Not automatable, and it fails silently.** A migration cannot edit third-party PHP, and nothing
> throws when the attribute is unreadable — the field is skipped during the scan, not rejected at
> use. So the symptom is a field type that has stopped existing rather than an error naming it.
> Check your form still renders that field after upgrading.

**What a ported extension declares, and what it no longer does** (ADR-0029):

- **No `desc.xml`.** Every folder under `extensions/` or `custom/extensions/` is an extension, named by the
  folder. A leftover `desc.xml` is ignored.
- **A `composer.json` describes it**: `name` (`yeswiki/extension-<folder>`), an English `description`, labels and
  descriptions per language under `extra.yeswiki.label` / `extra.yeswiki.description`, what it needs of PHP under
  `require` (`php`, `ext-*`), and the extensions it needs under `extra.yeswiki.requires-extensions`. Write **no
  `version`**: the repository injects it from the tag. Extensions `5.x.y` are for Ectoplasme, `4.x.y` for Doryphore,
  and the `ectoplasme` branch is what the `ectoplasme-dev` Release line serves.
- **It runs only once switched on.** Each wiki lists the extensions it runs in `active_extensions` in its
  configuration; one not listed is inert, even when its folder is there. `/admin/updates` switches an installed
  extension on or off, and installing one there switches it on. From a shell:

  ```bash
  ./yeswicli extension:list
  ./yeswicli extension:enable myextension
  ./yeswicli extension:disable myextension
  ```

  A wiki upgraded before `active_extensions` existed keeps the extensions its `desc.xml` files switched on; the
  `helloworld` sample is not one of them.

- **Actions and handlers are services.** Every class in an extension's `actions/`, `handlers/`,
  `services/` and `controllers/` is registered, autowired and autoconfigured, so the `services:`
  section of its `config.yaml` can go. The `parameters:` move to a `config.php` at the extension's root
  that returns them as an array; `config.yaml` is no longer read. Implement
  `RegisteredAction` / `RegisteredHandler` with a `performableName()`, and implement
  `EventSubscriberInterface` for a subscriber instead of tagging it `yeswiki.event_subscriber`. A palette entry is a `ProvidesComponents` implementation, not a `documentation.yaml`.
  `extensions/helloworld/` is the worked example.

### 3. Custom `.tpl.html` templates must be ported to Twig

The `tpl.html` engine is gone. Stored _names_ alias to `.twig` (above), which means your
`custom/templates/mylist.tpl.html` file is never loaded — the alias looks for `mylist.twig`.

Port each one and save it with a `.twig` extension. **No migration can do this**: it is a
translation between two template languages, not a rename.

### 4. Custom Twig templates that use core identifiers

Twig variable, macro and macro-parameter names inside `templates/` and `themes/` were renamed to
English. A custom template of yours that extends a core template, includes one, or calls a core
macro will refer to identifiers that no longer exist.

There is no rename map for this one — the work was verified by a sweep rather than recorded as a
table — so the practical approach is to diff your override against the core template it is based
on. **A migration cannot help here either**: the sandbox cannot cover overrides, and a template
override is arbitrary code against an interface that changed.

### 5. Custom themes: the squelette is a Twig template with two blocks

A squelette used to be a file split in half at a plain-text `{WIKINI_PAGE}` marker: the top was
rendered, then the page body, then the bottom. It is an ordinary Twig template now, with two
named blocks, and the order is inverted. The `body` block renders first, so that every stylesheet
and script an action or a field registered while rendering is known, and only then does the
`head` block render with the full set in hand. That is what removes the flash of unstyled
content: a bazar list's stylesheet used to arrive after the list had been painted.

**A squelette written for Doryphore will not work**, and no migration can fix it. A theme is a
file of yours, and rewriting one from a database migration is not something an upgrade should do.
Copy `themes/yeswiki/squelettes/1col.twig` out of this release and move your markup into it, or
port your own file against the contract below.

The contract:

- `{% block head %}` and `{% block body %}`. There is no `{WIKINI_PAGE}` marker and no string
  splitting anywhere.
- `{{ page_content|raw }}`, inside the body block, is where the rendered page goes.
- `{{ declared_assets()|raw }}` goes **last inside the head block**. Everything registered during
  the body render is emitted there, in one place, in registration order. An action written after
  it in the head block registers too late to be picked up. That follows from rendering the head
  last and is not worth designing around.
- `{{ page_state()|raw }}` goes first in the body block. It carries the inline `wiki` properties
  (page tag, locale, base URL, CSRF token, JS translations) and the flash message. Leave it out
  and per-page JavaScript reads the previous page's values, which is worst on the admin screens
  that build an API URL from `wiki.pageTag`.
- A theme that wants a stylesheet of its own calls `include_css('...')` rather than passing it to
  an action.

A layout is still free to call any action anywhere, which is why this is two blocks rather than a
fixed set of slots.

**Actions that no longer exist.** `{{linkstyle}}` and `{{linkjavascript}}`, their French aliases
`{{liensstyle}}` and `{{liensjavascripts}}`, and `{{header}}` and `{{footer}}` with the
`header_action` and `footer_action` config keys. Each one registered assets and then flushed
them, and with a single emission point in the head there is nothing left to flush. A squelette
that calls one gets an unknown action, and so does a **page body** that calls one, which is the
case worth searching for: the failure is visible rather than silent, but it is in your content
rather than in your theme. `{{liensstyle othercss="..."}}` has no direct replacement; the theme
calls `include_css()` instead.

`{{parambody}}` still exists for body attributes but emits nothing of its own any more. Its old
job was an `onload` attribute that showed the flash message, and a boosted navigation neither
replaces that attribute nor re-fires it.

**What boosted navigation asks of a theme.** Internal links load through htmx now, and the
bundled squelette carries four things because of it:

- `hx-boost="true"` on `<body>`, with the progress indicator and the layout fingerprint
  alongside it, all inside `{% if htmx_navigation %}` so the `htmx_navigation` config key
  (default `true`) can switch the whole thing off for a theme that cannot cope.
- An element for the indicator to drive (`.yw-progress.htmx-indicator`). Without one a slow
  navigation looks like a dead click, because the browser shows no progress for an XHR.
- `#yw-main` with `tabindex="-1"`, and an `<h1>` in the content where the page has a title.
  Focus moves there after each navigation. Without it a keyboard user's tab order restarts at
  the top of the document on every click.
- A `role="status" aria-live="polite"` region, which announces the new page's title.

Leave the last three out and navigation still works. It just stops being usable without a mouse.

**Going back is a full page load, and none of your pages are kept in the browser.** htmx caches
page snapshots in `sessionStorage` by default; that is switched off here. A page carrying
`{{admincontent}}` renders 2.37 MB against a quota of roughly 5 MB per origin, so the first
navigation away from one failed. With the cache off, the back button does an ordinary load. The
side effect is worth having on its own: no page content, private or otherwise, is written to
browser storage.

**Theme JavaScript: key an initialiser on the element, not on `body`.** A boosted navigation
swaps the _contents_ of `<body>`, and the `<body>` element itself survives. So
`ywInitEach('body', ...)` runs once per session, and every page after the first is left
uninitialised: a widget that never mounts, with nothing in the console. Key it on the thing being
set up (`.aceditor-container`, `.tag-label`) and it runs once per navigation instead. The same
trap catches a `DOMContentLoaded` listener written inline in a template, since a boosted
navigation is not a new document. Use `ywInit()` / `ywInitEach()` for both.

### 6. FontAwesome icon classes in your own markup

FontAwesome is no longer shipped. Icons come from a generated Tabler sprite. Core templates map
historical names through `iconFromLegacy()`, so shipped markup is fine, but
`<i class="fa fa-user"></i>` written in _your_ template or page renders nothing.

Use the `icon()` Twig helper, or `iconFromLegacy()` if you want the legacy name translated.

### 7. CSS and JavaScript targeting `bazar-list*`

Everything named `bazar-list…` is named `entry-list…` now — the list is a list of **entries**,
and `bazar` was the old name for the thing that holds them:

| was                                      | is                                       | what it is                            |
| ---------------------------------------- | ---------------------------------------- | ------------------------------------- |
| `.bazar-list`                            | `.entry-list`                            | the class on a list of entries        |
| `.bazar-list-dynamic-container`          | `.entry-list-dynamic-container`          | the mount point of a dynamic list     |
| `.bazar-list-dynamic-template-container` | `.entry-list-dynamic-template-container` | the mount point of its entry template |
| `.bazar-lists`                           | `.entry-lists`                           | a wrapper some markup uses            |
| `id="bazar-list-<n>"`                    | `id="entry-list-<n>"`                    | one list on the page, by number       |
| `bazar-list-dynamic-ready` (event)       | `entry-list-dynamic-ready`               | fired when a dynamic list has mounted |

Core's stylesheets, templates and scripts moved together, so nothing shipped is affected. What
a migration cannot reach is **yours**: a selector in `custom/styles/custom.css`, a template of
your own, or a `<style>` block written inside a page's own text — that last one is common,
since styling a list by dropping `<style>.bazar-list …</style>` above it is a documented trick.

Search your CSS, templates, page content and any custom JavaScript for `bazar-list` and rename
it. The event matters if you wrote code that waits for a dynamic list: nothing in core listens
for it, so it exists precisely for scripts of yours, and a listener on the old name will simply
never fire again.

`.entry-list` also has a bottom margin of its own now (`--yw-space-lg-y`); it had none, so
whatever followed a list ran straight into it. If you had added one yourself, you will now have
both.

### 8. Images are converted and capped

**New pictures are uploaded as WebP.** The browser converts an image and fits it inside
1920x1920 before sending it, so what the wiki stores is a few hundred kilobytes rather than a
phone's twelve megapixels. That is the same bound images are _served_ at, so a stored picture
needs no resized copy made of it -- raise `image-upload-max-width`/`-height` if your wiki is
also where the full-resolution originals are meant to live. GIFs, SVGs and anything already smaller than the cap are left alone.

**Pictures uploaded before the upgrade get the same treatment once.** `UploadedPicturesBecomeWebp`
rewrites every JPEG and PNG as WebP at `image-upload-quality`, small ones included, and fits any
wider or taller than `image-upload-max-width`/`-height` inside those bounds; GIFs keep their
animation and SVGs their vectors.
An attached file keeps its tag, so every page naming it still finds it; a Bazar field's picture
left in `files/` is renamed to `.webp` and the new name written into every revision that said the
old one. The original is deleted, which is the point: take the backup first. A picture that cannot
be converted is kept as it is and named in the migration's output, and `image-upload-format: ''`
skips the whole pass.

**A syndicated feed's images are downloaded and served from here.** `{{syndication}}` used to
put the publisher's own image URL into every card, so a page showing three feeds sent each
reader off to three other sites. The picture is now fetched once, shrunk to the same cap,
converted to WebP like an upload is, and kept in `cache/remote/`, which the wiki serves as a
static file. Delete that directory whenever
you like; it refills on demand. Anything that cannot be fetched falls back to the remote
address, exactly as before.

**Pictures are served at the size the page uses.** `{{attach}}` and a `{{section}}` background
now ask the download route for a copy no larger than 1920 on its longest side (or exactly the
size the `size=`/`width=` parameters name). The copy is made on first use and cached beside the
original, behind the same permission check; the original is untouched and is what a download
gives. A picture smaller than the cap is served as it is, not enlarged to it.

Both are configurable — `image-upload-*` and `image-render-*`, listed in the admin
documentation. `image-upload-format: ''` turns the conversion off entirely.

### 9. Removed features

Check whether any page or template of yours depends on these, because nothing replaces them:

- **`{{entrylistcategory}}`**, and `{{bazarlistecategorie}}` before the rename. Removed, and
  rewritten for you. A migration turns each call into
  `{{entrylist id="…" groups="…" template="liste_accordeon"}}`, which is what it drew: a form's
  entries grouped under the values of one of its list fields, each group a collapsible section.

  **It had not worked since the previous release.** It took `idtypeannonce` for the form and `id`
  for the field to group on; the conversion to a class read `id` for both, so one of the two was
  always wrong and the action printed `Undefined array key` where the list should have been. The
  rewrite reads what the call means rather than what the class did with it, so these pages should
  show more than they did, not less. Two parameters have no equivalent and the migration names the
  pages that used them as it runs: `list` named the page holding the list's values,
  which a facet reads from the field itself, and `template` named the template each group was drawn
  with, which is the accordion now.

- **`{{rss}}`, `{{trail}}` and `{{listpagestag}}`** — removed. A migration takes their calls out
  of every page revision and names the pages it touched. The keyword feed is still at
  `?api/tags/rss`, and the tag cloud links each keyword to the search.

- **contrib's `{{limitentries}}`** is now a setting of the form, "Limit the number of entries" on
  its edit screen, and holds wherever the entry form is shown. A migration copies each call's
  limit and messages onto its form (the smallest limit wins when several calls name the same form)
  and replaces the call with that form's entry form. `%{limit}` and `%{nb}` in the messages become
  `{limit}` and `{nb}`.

- **GoGoCarto** integration — removed.
- **Referrers** — the `referrers` table and everything reading it. There is no referrer report.
- **Backlinks / `links`** — the link graph table is gone.
- **Displaying another wiki's entries at page-view time.** `{{entrylist id="https://other.wiki|4"}}`
  fetched a remote wiki over HTTP every time the page was rendered, through a cache of its own. It
  is gone, along with the nine `external*` field types and the `baz_external_service` config block.
  A field whose linked form was a URL is likewise no longer resolved remotely.

  **The replacement is the Importer**, which already exists: it copies the remote entries into this
  wiki, so they become searchable, obey this wiki's permissions, can be edited, and stay available
  when the other site is not. Set a source up on the importers admin screen and point the list at
  the resulting local form. Credentials are optional — leave them blank to read a public remote
  form, which is what the old syntax did.

  A stored call naming another wiki now shows a sentence explaining this in place of the list; the
  rest of the page renders normally. **A migration lists every affected page in the administrative
  log**, so check there after upgrading — it cannot be automated, because choosing the replacement
  means deciding which local form to use, whether the copy may diverge, and whether files are
  downloaded or linked.

- **Nine page-handler URLs are gone.** A handler is a way of looking at a page, and these were not
  — they were output formats, state changes, a form and a cron job wearing a page's URL. Each has a
  replacement, but **the old paths answer 404, with no redirect**:

  | gone                                | use instead                                           |
  | ----------------------------------- | ----------------------------------------------------- |
  | `?PageName/rss`                     | `?api/entries/rss` (same query parameters)            |
  | `?PageName/tagrss`                  | `?api/tags/rss&tags=…`                                |
  | `?PageName/xml`                     | `?api/pages/PageName/xml`                             |
  | `?PageName/addcomment`              | `POST ?api/comments` (already where the form posted)  |
  | `?PageName/claim`                   | `POST ?api/pages/PageName/claim`, `…/comments-access` |
  | `?PageName/mail`                    | `?api/contact/form&pageTag=…`                         |
  | `?PageName/sendmail&key=…&period=…` | `./yeswicli contact:send-digest -p day`               |
  | `?PageName/filemanager`             | the `{{filemanager}}` action                          |
  | `?PageName/qrcodetroc`              | the `{{qrcodetroc}}` action                           |
  | `?PageName/listpages&tags=X`        | `?search&tags=X`                                      |

  **If you subscribe to a feed, or link to one from another site, it stops working.** A feed reader
  gives its owner no signal beyond the feed going quiet, so re-publish the new address. Links inside
  the wiki were all repointed for you.

  Two of these are worth singling out:

  - **`sendmail` was a cron job authenticated by `?key=<contact_passphrase>` in the URL**, which
    wrote your site-wide contact passphrase into web-server logs, proxy logs and browser history.
    Replace the cron line with `cd /path/to/wiki && ./yeswicli contact:send-digest -p day`. **A wiki
    with no cron needs no line at all**: the digests now go out from the wiki's background
    queue, as one scheduled task per period (`digest-day`, `digest-week`, `digest-month`); a run
    that could not reach everybody fails, naming who was missed, and is not retried, since the
    others already had theirs. If you keep a real cron _and_ have mailing-list groups, set
    `contact_disable_periodic_digest` to true so both do not send.
  - **Keyword navigation moved into search.** A tag link at the bottom of a page now opens
    `?search&tags=<keyword>`, and `tags=` takes a comma-separated list that Content must carry
    _all_ of. This is a new capability, not just a relocation: keywords used to be folded into the
    index's free-text column, so a keyword could only be matched as loosely as any other word.
    **The keyword index fills as the background queue reindexes** — a tag link finds nothing until then,
    which `./yeswicli messenger:consume --drain` forces.
  - **`{{qrcodetroc}}` renders inside the page** rather than filling the window as the handler did.
    Give its page a minimal squelette for the old look — that is a `layout_*` setting now.

- **The `fulltextsearch` extension** comes back in 5.x as an optional search engine under core's
  search, not as a search of its own (ADR-0032). Search is a denormalised index table in the wiki's
  own database (ADR-0015) and stays so; an active extension may answer instead, through Loupe or
  Typesense, and only while its own index is complete. Its `{{fulltextsearchsearch}}` and
  `{{fulltextsearchadmin}}` actions are gone and no migration rewrites the pages that call them: edit
  them to call `{{search}}` instead of the first and drop the second. The extension's configuration
  and its old index are not carried over: update the extension, then rebuild its index
  (`./yeswicli fulltextsearch:rebuild`); until that is done core answers.
- **The login modal** — the navbar links to `/user` instead. A bare `{{login}}` now renders the
  **account button**, not the sign-in form; ask for `login-form.twig` by name if you want the
  fields. There is deliberately no template called `default`.
- **The `YESWIKI_VERSION` and `YESWIKI_RELEASE` constants.** Core's version now lives only in the
  published `composer.json`, where the release build writes it from the tag, and the Release line
  sits under `extra.yeswiki.release-line`. PHP code that read the constants asks the
  `ProgramVersion` service instead: `releaseLine()` answers `ectoplasme`, `version()` answers
  `5.2.0`, or `dev` in a git checkout. The configuration keys `yeswiki_version` and
  `yeswiki_release` stay, and record the version this wiki's data was installed at or last
  migrated to.
- **The `maintenance.before` and `maintenance.after` events**, published since alpha1. Nothing
  fires them any more: an extension that listened to them does nothing after the upgrade. Declare
  your own recurring task instead, in `schedulers/`: a class implementing `ProvidesSchedule`, whose
  `recurringMessages()` returns Symfony's `RecurringMessage`s (`RecurringMessage::every()` for a
  period, `RecurringMessage::cron()` for a time of day in the wiki's timezone), each of a message
  implementing `ScheduledTask`, with its handler (`#[AsMessageHandler]`) in `messages/`. The task is
  then listed, retried and alerted on at `/admin/jobs`. The `helloworld` extension shows one
  (`schedulers/HelloworldSchedule.php`).

---

## Storage

**Nothing changes for an existing wiki.** Files stay on the disk they are on, addressed by the
same paths, and no configuration key is needed to keep them there — `YESWIKI_STORAGE` defaults to
`local`.

What is new is that a wiki _can_ now keep its Public and Protected files in an S3-compatible
bucket, which is what makes an instance with no writable data volume possible. It is opt-in,
per instance, in `private/.env`, and configuring it moves nothing until you run
`./yeswicli storage:sync` — see _Stocker les fichiers dans un bucket S3_ in `docs/fr/admin.md`
for the keys, the bucket policy and the CORS requirement.

Two things stay local whatever you configure, and asking otherwise is refused at boot with the
offending path named: the SQLite database and the search index, and everything PHP `include`s
(the compiled container, compiled templates, `custom/extensions/`).

**`archive[privatePath]` is gone.** A wiki's backups are in `private/backups`, which is where
every wiki already put them, and there is no setting to move them. A migration removes the key
and says what it did as it runs; if yours pointed somewhere else, the archives
already there are left alone — move them into `private/backups` if you want them listed. On an
S3 instance the backups go to the bucket with everything else Protected.

**`archive[call_archive_async]` is gone.** Backups and restores started from the backups page
(or before an update) go through the wiki's background queue and show on `/admin/jobs`. In modes
`request` (the default) and `api` they run in the admin's own request, once the page
has been sent and without PHP's time limit where the host allows it; in `worker`
the queue's consumer runs them. A migration removes the key. Where the page cannot leave before
the work ends (mod_php, CGI), the backup still runs in a PHP process of its own; where none can be
started (`proc_open` forbidden, no PHP CLI found), the admin's request runs it after all, so such a
host can make one in the default mode. `core:archive` and `core:restore` stay, for use by hand.

---

## Sign-in providers replace the login extensions

Doryphore's `loginsso` (OAuth2 and OpenID Connect), `loginldap` and `logincas` are retired. Signing
in is now done by **providers**, configured in one setting, `sso_providers`, kept in the wiki's
database, and managed from **Administration › Sign-in** (`?admin/sign-in`). Local accounts
are a provider like the others. Several providers can be on at once, SAML is new, and a refused
sign-in says why, to the person and to you. The admin guide is `docs/en/sign-in-providers.md`
(`docs/fr/connexion-sso.md` in French), and the decision is ADR-0031.

The three folders are listed as Doryphore core in `private/doryphore/README.md`: there is nothing
to port, so do not bring them back from `private/doryphore/tools/`.

**Before upgrading a wiki that uses `loginsso`, `loginldap` or `logincas`**, make the first check
of _Reducing the risk_, in _Security trade-off: matching existing accounts_ below: from the first
sign-in after the upgrade, the converted providers can take an existing account, an
administrator's included.

### Before upgrading a wiki that uses `loginsso`: register the new callback URL

The old callback, `?api/auth_sso/callback`, is gone. Each provider now sends people back to its
own address, and nobody can sign in through a converted provider until that address is registered at
the OAuth2 / OpenID Connect server. To avoid an outage, add it **before** the upgrade, next to the
old one: most servers (Keycloak, LemonLDAP::NG, Authentik, Entra...) accept several redirect URIs
per client.

1. For each entry of `sso_config.providers` in `wakka.config.php`, work out the identifier the
   upgrade will give it: its `button_style.button_label`, transliterated to ASCII, lowercased, with
   every run of other characters replaced by a dash. `Acme SSO` gives `acme-sso`,
   `Connexion à l'ENT` gives `connexion-a-l-ent`. No label gives `oidc`. When the identifier is
   already taken, by `local`, by `ldap` or `cas` if `loginldap` or `logincas` were configured, or by
   an earlier entry, `-2`, then `-3`, and so on, is appended.
2. At the server, in the client the wiki uses, add the redirect URI
   `https://wiki.example.org/?user/sign-in/<identifier>/callback&sso_callback=<identifier>`: the
   wiki's address (its `base_url`, ending with `?`) followed by `user/sign-in/<identifier>/callback`,
   with no `=`, then `&sso_callback=` and the identifier again (it takes people back to the wiki
   through servers that drop a query key without a value, such as authentik).
   Keep the old `https://wiki.example.org/?api/auth_sso/callback=` for now: Doryphore still uses it
   until the upgrade.
3. Upgrade. The migration prints the identifier of each converted provider
   (`the login extensions became sign-in providers in sso_providers: acme-sso (oidc, from loginsso, on)`);
   it is also shown on **Administration › Sign-in**, and the provider's edit form shows its
   **Callback URL**. If it differs from what you guessed, fix the redirect URI at the server, then
   **Test** the provider.
4. Once someone has signed in through it, remove the old `?api/auth_sso/callback` redirect URI from
   the server.

If the upgrade already ran, register the URL shown in the provider's edit form: sign-in through that
provider works again as soon as the server accepts it.

### What the migration converts

`LoginExtensionsBecomeProviders` reads the old keys, saves `sso_providers` in the wiki's database
(where every setting an administration screen edits is kept), removes the old keys from
`yeswiki.config.php` and prints what it did. Every configured block becomes a provider:

| Doryphore                                                                                          | Provider                                                                                                    |
| -------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| each entry of `sso_config.providers`                                                               | an `oidc` provider, its identifier made from the button label                                               |
| `auth_options` (`clientId`, `clientSecret`, `urlAuthorize`, `urlAccessToken`, `urlResourceOwnerDetails`, `scopes`, `scopeSeparator`) | `connection.*`, as explicit endpoints; no scopes means `openid` alone, as `loginsso` asked |
| `addFinalEqual` and the old callback `?api/auth_sso/callback`                                      | dropped: the provider sends people to `?user/sign-in/<identifier>/callback&sso_callback=<identifier>`, which must be registered at the server (see above) |
| `id_sso_field`, `email_sso_field`, `groups_sso_field`                                              | the user ID, email and groups attributes (`id` and `email` when they were not set)                          |
| `groups_sso_mapping`                                                                               | the group mapping                                                                                           |
| `create_user_from` set, or not                                                                     | accounts created, named from that template (`account_name_template`, see _Account names_); or not created  |
| (`loginsso` attached accounts by email)                                                            | match by email on                                                                                           |
| `button_style.button_label`                                                                        | the provider's name; `button_class` and `button_icon` are dropped                                           |
| `ldap_host`, `ldap_port`                                                                           | an `ldap` provider, `connection.uri`: `ldap://host:port`, port 389 by default, or the host as written when it starts with `ldaps://` |
| `ldap_base`, or `ldap_group` and `ldap_organisation`                                               | the bind DN template `uid={login},...`                                                                      |
| (LDAP attributes)                                                                                  | `uid`, `mail`; no groups; new accounts named `#[uid]`, as sent                                             |
| `cas_host`, `cas_port`, `cas_context`                                                              | a `cas` provider, `connection.server_url` `https://host:port/context`, protocol 2.0                         |
| `cas_server_ca_cert_path`                                                                          | `connection.ca_cert` (an empty path now means the system's authorities, see below)                          |
| (CAS attributes)                                                                                   | `name` as the user ID, `mail` as the email; new accounts named `#[name]`, as sent                           |
| LDAP and CAS accounts                                                                              | accounts created, match by name and match by email on                                                       |

**Which provider is switched on.** Doryphore ran the login action of the last extension in
alphabetical order, so `loginsso` won over `loginldap`, which won over `logincas`. The migration
applies the same rule among the extensions that were still installed (in `tools/` or
`private/doryphore/tools/`): that one's provider is switched on, and the others are created
switched off. If none was still installed, every converted provider is off and local accounts stay
on. If `sso_providers` already existed, its entries are left as they are and the converted
providers are added switched off.

**Local accounts are switched off** when an extension was in charge, for all three types. For LDAP
and CAS this is a change: on Doryphore they showed the wiki's own form whenever their server was
down or refused someone. Now, **if the directory or the CAS server is down, nobody can sign in**,
administrators included, until someone switches `local` back on with `./yeswicli sign-in:enable local`
and signs in with a local account (the admin guide's _Getting back in_ shows how, with
`./yeswicli user:create`). Editing `yeswiki.config.php` does not do it: the providers are read from
the database. Make sure someone with a shell on the server knows this before the upgrade.

**Accounts.**

- **`loginsso_id`** is kept through the move of accounts into pages, and becomes the account's
  link when there was exactly one `loginsso` provider and it is the one switched on. With several
  providers, `loginsso` never recorded which one an account came from, so the stored ID is removed
  and match by email ties each account to its provider at its next sign-in; the same happens when
  the converted provider is off.
  When `loginsso` was installed, it copied every existing account's email into `loginsso_id`. An ID
  equal to the account's email is that copy and names nobody at the server, so it is removed and
  the account keeps its password: match by email links it at its next sign-in through the
  provider. It stays the account's link only when `id_sso_field` and `email_sso_field` were the
  same field, since the server then identified people by their email.
- **LDAP and CAS found accounts by wiki name.** The upgrade ticks **Connect to the existing
  account named after the user ID** on these two providers. While it is ticked, a first sign-in
  links the account not yet linked whose name is the person's user ID, as Doryphore did; an
  account linked to a provider is never taken by its name. A Doryphore user renamed by the upgrade
  because a page had the same name (`JeanDupont2`) is found by email, which is why match by email
  is on for these providers too. Neither has an end date: see
  _Security trade-off: matching existing accounts_ below.
- **md5 passwords are cleared** on every account, every revision included, on a wiki where
  `loginldap` was in charge on Doryphore, because they may be the directory's own passwords, stored
  unsalted. This applies even if an `sso_providers` section already existed. Those people sign in
  through LDAP, which links their account; if local accounts are on, they can also choose a new
  password with **Lost password**.
- Every provider now lets an account already linked, or found by its name, sign in when the
  server sends no email: it keeps the email it has. Creating an account or matching by email
  still needs one.

**Account names.** Accounts that already exist keep their name. A sign-in that creates an account
names it from the provider's **account name template** (`account_name_template`), where each
`#[attribute]` is replaced by what the server sent under that name; without a template, or when
none of its attributes was sent, from the start of the email, then from the user ID. What the
template gives is then either:

- made into a WikiName, as `loginsso` did, when `account_name_pascalcase` is on (the default):
  punctuation splits words, accents go, each word takes a capital, the spaces go, and a name with
  fewer than two capitals gets its last letter capitalised;
- kept as the server sent it, as `loginldap` and `logincas` did, when it is off: case and accents
  stay, spaces become dashes, and the characters a page name cannot hold go.

Either way the name is numbered when a page or an account already has it (`MarieDupont2`,
`jdupont-2`), where `loginldap` and `logincas` signed the person in to that account instead.

| Extension   | How Doryphore named a new account                                                                                   | The converted provider                                                  | Example                                                                      |
| ----------- | ------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `loginsso`  | `create_user_from` as a template, made into a WikiName and numbered; no template, no account                        | the same template, `account_name_pascalcase` on; no template, `create_accounts` off | `#[given_name] #[family_name]`: `MarieDupontLefevre`, `MarieDupontLefevre2` |
| `loginldap` | the directory's `uid` as it was, else a WikiName made from `cn`; never numbered                                      | the template `#[uid]`, `account_name_pascalcase` off                    | `jdupont`: `jdupont`, `jdupont-2`                                            |
| `logincas`  | the CAS attribute `name` as it was, empty when the server did not send it; never numbered                            | the template `#[name]`, `account_name_pascalcase` off                   | `jdupont`: `jdupont`, `jdupont-2`                                            |

Both settings are on the provider's edit screen, under **Accounts**: **Name of the accounts
created** and **Make the name a WikiName (automatic capitals)**. Changing them renames nobody.

The providers and the accounts are converted together, in one database transaction: if either
fails, nothing is changed and the migration runs again next time. The old keys are then removed
from `yeswiki.config.php`, since `sso_config` holds the client secrets. If the file cannot be
written (a replica's read-only file, for instance), the conversion still holds and the migration
names the keys to delete from it by hand.

**Pages.** `{{linktouserprofil}}` and `{{userentries}}`, which `loginsso` seeded into
`PageMenuUser` and `UserEntries`, become Markdown links to the account screens `/user` and
`/user/entries`, wherever they appear, in one new revision of each page (`LoginssoActionsBecomeLinks`).
A `{{userentries username="..."}}` that listed someone else's entries now shows the reader their
own: the migration names those pages, check them.

### Security trade-off: matching existing accounts

So that Doryphore's accounts are still found, the converted providers match existing accounts. On
the provider's edit screen, under **Accounts**, the upgrade ticks
**Connect to the existing account named after the user ID** on the providers converted from
`loginldap` and `logincas`, and **Connect to the existing account that has the same email** on
those and on the ones converted from `loginsso`. Neither has an end date. The upgrade's output
names the LDAP and CAS providers and points here; the edit screen shows a warning while either
box is ticked, and the provider's **Test** says whether it found the account by its name or by its
email. The order in which a sign-in looks for an account is in the admin guide's
_What happens when someone signs in_.

**The risk.** Whoever gets, as their user ID at the directory or the CAS server (for CAS, the
`name` attribute the server releases; see _CAS: the user ID is `name`_ below), the name of an
existing account not yet linked to a provider takes that account at their first sign-in. Whoever
gets, at the server of any converted provider (OpenID Connect ones included), the email of an
existing account that belongs to no other provider takes it as well, **even an account already
linked to this provider**: its user ID is replaced by theirs. Only a server that says the email is
not verified (`email_verified` false) stops this, and LDAP and CAS never say so. Either way the
account is taken with its groups: an administrator's account makes them an administrator. Once
linked, an account is no longer taken by its name, but it can still be taken by its email.

**Why it is accepted.** `loginldap` and `logincas` kept no ID from the server: they found a
person's account by its name in the wiki, compared with the user ID. Without matching by name, the
converted providers would find a Doryphore account only when its email is the one the server
sends, and would give everyone else a second account (`jdupont-2`), or refuse them when the server
sends no email. The upgrade puts the continuity of the existing accounts before a secure default:
the risk is shown, on the screen, in the upgrade's output and here, not removed.

**Why `loginsso` keeps matching by email.** Its accounts keep their IDs, but a `loginsso_id`
becomes the account's link only when there was a single `loginsso` provider, it is switched on,
and the ID is not the copy of the email `loginsso` made when it was installed (see
**`loginsso_id`** above). Every other account is found by its email alone: the accounts of a wiki
with several providers, those of a converted provider that is off, those older than `loginsso`
(almost always the first administrator's), and local accounts, which `loginsso` already matched by
email. Since the upgrade switches local accounts off when `loginsso` was in charge, unticking the
email box would lock these people out, administrators included (`email_conflict`), until someone
runs `./yeswicli sign-in:enable local`. Mitigation 4 below applies; to untick the box before
everyone has signed in, switch local accounts back on first.

**When the risk starts.** When an extension was in charge on Doryphore and there was no
`sso_providers` section yet, the upgrade switches its provider on, with its matching, and switches
local accounts off: an account can be taken at the first sign-in after the upgrade. Hence the
first check below, made **before** upgrading. When the upgrade leaves the converted providers off
(no extension in charge, or `sso_providers` already there), the risk starts when you switch one
on.

**Reducing the risk.**

1. **Before upgrading, on Doryphore**, list the accounts in the `admins` group and their emails:
   the users table (`{{userstable}}`, on the `GererUtilisateurs` page by default) shows each
   account's groups and email (`./yeswicli user:list` does not exist on Doryphore). Have whoever
   manages the directory, the CAS server or the OpenID Connect server confirm that no entry other
   than the administrator's own has one of these names as its user ID (LDAP; for CAS, the `name`
   attribute the server releases, see _CAS: the user ID is `name`_ below), whatever its case or
   accents (see _Case and accents_ below), or one of these emails.
2. **Right after upgrading**, each administrator signs in through the provider first: their
   account is then linked to their user ID, loses its wiki password, and can no longer be taken
   by its name. Its email can still take it (see 4).
3. On **Administration › Users** (`?admin/users`), check in the **Provider** column that each
   administrator's account is linked to the right provider, or shows **Wiki account** (local). A
   local administrator's account stays open to both matchings until the boxes are unticked (see
   4): have its owner sign in through the provider so that it is linked (as in 2), or take it out
   of `admins`.
4. Once everyone has signed in, untick both boxes: the accounts already linked keep working. Keep
   the email box ticked until then only if the server assigns the emails it sends, or checks that
   each person owns theirs, and no two people share one; otherwise untick it **right away**.
5. Untick both **right away** if people can choose their own user ID (for CAS, the `name`
   attribute the server releases; see _CAS: the user ID is `name`_ below) or email at the server
   (open sign-up, an open CAS).

**What to avoid.** Uninstalling `loginldap` or `logincas` before upgrading, so that the upgrade
leaves their providers off and local accounts on, only postpones the risk until you switch a
provider on. And md5 passwords are only cleared when `loginldap` was in charge (see **md5
passwords are cleared** above): on an LDAP wiki, the directory's passwords, stored unsalted, would
stay in the database.

**Case and accents.** A name is compared the way the database compares text: on MySQL, case and
accents are ignored, so the user ID `wikiadmin` finds the account `WikiAdmin`, and `jerome` finds
`Jérôme`. An email is always compared without case.

### What to check after the upgrade

- **CAS: the user ID is `name`.** The converted CAS provider takes the user ID from the `name`
  attribute, as `logincas` read it. A CAS server that does not release `name` refuses the migrated
  users with `missing_attribute`: use **Test** to see what the server sends, then change the
  provider's **User ID** attribute (to `user`, the login the server validates, for example).
- **CAS: an empty certificate path no longer disables checks.** An empty
  `cas_server_ca_cert_path` turned certificate verification off on Doryphore. It now means the
  system's authorities, so a CAS server whose certificate comes from a private authority fails, as
  `provider_unreachable` with the TLS error, until the provider's **Certificate authority file**
  (`connection.ca_cert`) names that authority's PEM file. Checks cannot be turned off.
- **CAS: restricted servers must allow the new service URL.** The service the CAS server is told
  about is now the provider's callback, `https://your.wiki/?user/sign-in/cas/callback&sso_callback=cas`
  (the edit screen shows it). A CAS server that only accepts registered services must allow it.
- **CAS: an outage is slower to show.** When the CAS server does not answer, a sign-in waits up to
  10 seconds for it, twice, before the person sees the refusal.
- **LDAP: the connection is not encrypted.** The converted address is `ldap://`, without StartTLS,
  as Doryphore used it: passwords cross the network in clear. Switch to an `ldaps://` address, or
  tick **Encrypt with StartTLS**; the edit screen warns until you do. LDAP also needs the PHP
  `ldap` extension, which the **Health** page checks.
- **LDAP: the certificate is always checked.** With `ldaps://` or StartTLS, the directory's
  certificate is checked against the system's authorities, whatever `TLS_REQCERT` in `ldap.conf` or
  `LDAPTLS_REQCERT` say: a directory whose certificate is self-signed or from a private authority
  fails as `provider_unreachable` until the server trusts that authority (`TLS_CACERT` in
  `ldap.conf`, or the system's store).
- **LDAP: spaces in the DN.** A `ldap_base` written with spaces after its commas becomes a bind DN
  template without them, the way the directory stores DNs.
- **Groups for LDAP and CAS.** The extensions mapped no groups: add a group mapping if you want
  one.
- **Use Test on each provider**: it runs a real sign-in and shows what the provider returns,
  without signing anyone in.

### What was dropped

- `login_username_initials`, `bazar_user_entry_id` and `fields_transformed`, with nothing to
  replace them.
- `loginsso`'s `bazar_mapping` and `logincas`'s `cas_bazar_mapping`: sign-ins no longer create a
  bazar entry. The entries they created stay as ordinary content. Map provider attributes onto
  fields of the user form instead (extra attributes, on the provider's edit screen).
- `logincas`'s `/api/participant/*`, which listed the accounts' emails to anonymous visitors.
- The buttons' `button_class` and `button_icon`.

---

## Passwords

**Passwords stored as md5 no longer sign anyone in.** md5 was listed as a legacy hasher, so an
md5 hash used to authenticate once and get rehashed on the way through — which meant every md5 in
a wiki's history stayed a live credential indefinitely, for as long as its owner did not sign in.

**Nothing is deleted.** The stored hash stays exactly where it is; it is what marks the account as
needing a reset, and what keeps it findable by the lost-password flow. Affected users:

- are told so at sign-in — "your password was stored in a format this version no longer accepts" —
  rather than being told their password is wrong,
- are signed out if they had a live session or a remember-me cookie, since neither path re-checks
  a password and both would otherwise let an md5 account skip the reset for weeks,
- get back in through **Lost password**, which sets a modern hash. Nothing else about the account
  changes.

If you have disabled password reset by email (`contact_disable_email_for_password`), the message
tells them to ask an administrator instead — so make sure an administrator is reachable, and note
that an admin whose _own_ password is md5 must reset it the same way.

**No migration can do this for you**, and none pretends to: rehashing needs the plain password,
which by construction nobody has. Expect reset requests in the days after you upgrade, in
proportion to how long the wiki has been running.

---

## If something goes wrong

- **`migrate` printed `AU_ERROR`** — the named migration is still pending and nothing partial was
  committed for it. Fix the cause and re-run; migrations are idempotent.
- **`Command "migrate" is not defined`** — the console registers the full command set only when
  `base_url` is set in your config. This almost always means the config file was not found or not
  written, not that the command is missing.
- **A page renders an error where an action used to be** — an un-renamed action name. See
  [section 1](#1-action-names-and-parameters-in-your-page-bodies--the-big-one).
- **An extension's features vanished** — it was set aside in `private/doryphore/tools/`, and
  `private/doryphore/README.md` says so. See
  [section 2](#2-custom-and-tools-are-set-aside-to-port-one-at-a-time).
- **Search returns nothing** — `./yeswicli search:reindex --all`, then
  `./yeswicli messenger:consume --drain`.
- **You need to go back** — restore the backup. There are no down migrations.
