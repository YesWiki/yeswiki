# A search engine can be swapped when it filters access itself

ADR-0015 put search in the wiki's own database and rejected the `fulltextsearch` extension for one
reason: its engine (SEAL, over Loupe or Typesense) cannot filter in the query, so it fetched a page
of results, dropped what the reader may not see, and looped until it gave up at 1000. Counts and
pagination were approximate on any wiki with restricted content. The same record said a swappable
engine would have to be built to the weaker of the two contracts. Two things the core index leaves
out were still wanted: the text of PDF attachments, and typo tolerance of the quality Loupe and
Typesense give. The developer chose to keep both engines for themselves, rather than enrich the SQL
index.

We decided that **search answers through one `SearchEngine` contract in core, whose default is the
SQL index, and that an extension may provide another engine only because the contract requires it
to filter access rights itself, inside its own query.** The extension is back in 5.x as an optional
engine, not as a parallel search: `/search`, `{{search}}` and `/api/search` keep the core's
interface and the extension only changes where the answers come from.

**The contract.** `YesWiki\Search\Entity\SearchEngine` answers `search()`, `facets()` and
`formFacets()`, tells whether it `isReady()`, and has the same caps as the core (`COUNT_CAP`,
`MAX_LIMIT`). `SqlSearchEngine` adapts the existing index without changing its behaviour.
`SearchEngineSelector::current()` returns the first engine an extension provides that is ready,
else the SQL one, and keeps its choice for the request. `IndexesContent` listeners hear the index
write (`indexed()` after the transaction, in the queue's consumer, where an exception makes the
message fail and be replayed; `deleted()` and `renamed()` in the user's request, where an exception
is caught, logged and never propagated).

**Filtering belongs to the engine.** The engine must put the access predicate in its query, so
counts and pagination stay exact. Field ACLs: the extension keeps its own registry of the
expressions it wrote into its documents (in the TripleStore, shared between replicas), evaluates
each with `AclService::check()` once per request and filters on `acl_hash IN (…)`. It cannot read
them from the core index, because file fields contribute no text there and a restricted PDF would
be unfindable even by those entitled to it. Page ACLs: core does not gain a new public method that
re-implements read rights. The extension's `AclFilter` evaluates the core's own SQL read predicate,
`AclService::aclColumnPredicate()`, over the distinct ACL expressions of its registry, so the match
is exact by construction on all three DBMS and the core does not change.

**The core index stays mandatory and always maintained.** It serves keywords, statistics, the
fallback, and is the source of the distinct ACL expressions; the extension adds nothing to it.

**Fail closed.** The engine answers only when it is known to be current: no write is late, no full
fill is due or running, the backend answers. Otherwise it steps aside and SQL answers. A write the
engine missed marks its tag late in the TripleStore, and the engine stays unready until it is
repaired. Without the rule, an engine back from an outage would serve rights relaxed since, or
Contents deleted since. A deactivation is not tracked: nothing records when an extension is
switched on, so after a reactivation the index is rebuilt by hand (`fulltextsearch:rebuild`).
Any exception during a request redoes all of that request's calls on the SQL engine, so two
engines never mix on one page.

**Loupe is refused on replicas.** Its index is a local file (Runtime tier), so replicas would
diverge, rights included. Only Typesense (>= 30.0) is offered there, as core itself refuses SQLite
on replicas.

**What the engine indexes.** The same text as the core's `SearchableTextExtractor`, plus PDF text,
with one amendment decided after the preliminary check: the engine also indexes the labels of list
options next to their keys, in the field's ACL bucket. Its query is therefore only the words
normalised by `FormOptionTranslator::normalize()`, all required (strict AND, like the core), with
no alternatives. The core's index does not change. The extension supplies its own SEAL searchers for
Typesense and Loupe: SEAL 0.12.19's Typesense searcher returns only the first group of a `distinct`
and sends a GET that caps an IN filter near 65 values, and its Loupe searcher ORs the words and
returns a zero total past the last page. Loupe requires `ext-intl` (`loupe/matcher` 0.4 tokenises
with ICU) and `pdo_sqlite`; without them it does not take over and a health check says why.

## Considered options

- **A. Enrich the SQL index.** PDF text through `searchableText()` of file fields, spelling variants
  added to term groups as `FormOptionTranslator` does for list keys. It keeps ADR-0015 as written,
  works on all three DBMS without `pdo_sqlite` or `intl`, and keeps one index. Typo tolerance would
  be coarser than Loupe's and Typesense would be dropped. Rejected: the developer wants those
  engines for what they are.
- **B. A swappable engine contract in core (chosen).** SQL is the default implementation, the
  extension provides a SEAL one. It reuses SEAL and keeps Loupe's quality. It costs this amendment, a
  contract wide enough to carry facets and exact counts, and a second index to keep current. It is
  feasible because SEAL 0.12 supports IN, OR and AND filters, an exact total, count facets and
  `distinct` on both Loupe (`withDistinct`) and Typesense (`group_by`), checked in the 0.12.19
  adapters.
- **C. The engine finds candidates, SQL filters (`tag IN (…)`).** Pagination and counts break as
  soon as candidates are many.
- **Expanding the query into an OR of ANDs through several merged searches** (for list-label
  alternatives). Rejected: counts and pagination would be approximate.

## Consequences

- ADR-0015's rejection of a pluggable backend stands for engines that cannot filter. What changes is
  that the contract now forbids them, so the argument that rejected the doryphore extension is the
  one the contract enforces.
- Two indexes are kept current when an engine is active; a lagging engine costs nothing but its
  features, because it steps aside.
- `{{fulltextsearchsearch}}` and `{{fulltextsearchadmin}}` are gone and no migration rewrites the
  pages that call them: such a page shows an unknown action until it is edited to call `{{search}}`
  instead of the first and drop the second.
- The extension's exclusion list is gone: rights do that work, and an exclusion would not apply once
  the extension is off.
- No new table: late tags and the rights registry live in the TripleStore.
- A list or form change requeues the entries concerned; the title of an entry cited by an entry
  list is only refreshed by the next full fill (accepted, documented).
