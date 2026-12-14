<?php

namespace YesWiki\Search\Entity;

/** What answers `/search`, `{{search}}` and `/api/search`: the SQL index by default, an extension's engine when it is ready. */
interface SearchEngine
{
    /** A short stable identifier, e.g. 'sql'. */
    public function name(): string;

    /** Whether the engine can answer now (its index exists and is usable). */
    public function isReady(): bool;

    public function search(SearchRequest $request): SearchResults;

    /**
     * Counts per content type over the phrase alone, biggest first.
     *
     * @return array<string, int>
     */
    public function facets(string $phrase): array;

    /**
     * Counts per form among entries, biggest first.
     *
     * @return array<string, int>
     */
    public function formFacets(string $phrase): array;
}
