# A share link is a second source of access beside ACLs

Showing one private page to somebody without an account meant opening it to everybody, or creating
an account for that person. An ACL names accounts and groups, so it cannot say "whoever holds this
address".

We decided that **a share link gives read access to one page or entry, beside its ACLs and never
inside them.** The owner and the admins create, extend and revoke links. `AclService::hasAccess()`
accepts a valid link when it is asked whether the current visitor may read, after the lists have
said no.

**Links are not in Metadata.** Metadata is versioned (ADR-0002), so restoring an old revision would
bring a revoked link back. Each link is a triple on the Content's tag. The trash already puts a
page's triples away and restores them, so a trashed page's links stop and come back with it.

**The address is computed, not stored.** It holds the link's id and a signature made with the
wiki's signing key. The rights screen can show it again, and a copy of the database opens nothing
without the key. Changing that key ends every link.

**A link opens one Content.** It opens the page's current version, its fields everybody may read
and the files uploaded from it that have the same read list as the page. Included pages, listed
entries, comments and the history stay closed. The SQL read filters ignore links, so a shared page
does not enter the visitor's searches and lists.

**The visitor carries the link in a cookie.** The address sets it and redirects to the page's plain
address. Without the cookie the page's images would be refused, and without the redirect the
address would leave in the `Referer` of outgoing links. Every request checks the cookie against the
triple, so revoking takes effect at once. No shared cache may keep a response a link opened.

**A write link edits the content and nothing else.** `hasAccess('write')` ignores links, because it
also guards restoring a revision, menus, lists and translations. The editor, the edit buttons and
the upload route ask `mayEditContent()`. Saving asks `maySaveContent()`, which accepts a link only
after the editor has checked the bot guard and the visitor's name and called
`ShareLinks::signEdit()`. A save that does not come from an editor, such as one through the API,
therefore gets nothing from a link. Metadata sent with such a save is dropped.

**The name a visitor types is a claim.** It may be somebody's account name, so it never goes in the
`user` column. A triple on the tag, the share credit, holds the revision's id, the name and the
link. Screens show the name as unverified. Purging a revision deletes its credit.

## Consequences

- Code that asks `hasAccess('read')` for the current visitor accepts links without doing anything.
  A screen that shows more than the current version must also ask `readsOnlyThroughALink()`.
- A check made for a named user never sees a link.
- A new editor has to call `signEdit()` itself before it can save through a link.
- A file whose read list differs from its page's stays closed, even when the page is shared.
