<?php

namespace YesWiki\Search\Service;

use YesWiki\Search\Entity\SearchEngine;
use YesWiki\Search\Entity\SearchHit;
use YesWiki\Search\Entity\SearchRequest;
use YesWiki\Search\Entity\SearchResults;

/** The default SearchEngine: the SQL index, read through SearchIndexQuery. */
class SqlSearchEngine implements SearchEngine
{
    public function __construct(
        private readonly SearchIndexQuery $query,
        private readonly SearchIndexSchema $schema,
    ) {
    }

    public function name(): string
    {
        return 'sql';
    }

    public function isReady(): bool
    {
        return $this->schema->exists();
    }

    public function search(SearchRequest $request): SearchResults
    {
        $tags = array_values(array_filter(array_map('trim', $request->tags)));
        $found = $request->phrase === '' && $tags === []
            ? $this->query->all($request->contentType, $request->limit, $request->offset, [], $request->sort, $request->formId)
            : $this->query->search($request->phrase, $request->contentType, $request->limit, $request->offset, $request->tags, $request->sort, $request->formId);

        return new SearchResults(
            array_map(
                static fn (array $row): SearchHit => new SearchHit(
                    (string)$row['tag'],
                    (string)$row['title'],
                    (string)$row['content_type'],
                    (string)$row['form_id'],
                    (string)$row['updated_at'],
                ),
                $found['results']
            ),
            $found['total'],
            $found['capped']
        );
    }

    public function facets(string $phrase): array
    {
        return $this->query->facets($phrase);
    }

    public function formFacets(string $phrase): array
    {
        return $this->query->formFacets($phrase);
    }
}
