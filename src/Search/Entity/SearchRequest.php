<?php

namespace YesWiki\Search\Entity;

/** One question put to a SearchEngine. */
final class SearchRequest
{
    /**
     * An empty phrase, formId or sort and a null contentType mean the whole wiki, any form, relevance and any type.
     *
     * @param list<string> $tags
     */
    public function __construct(
        public readonly string $phrase = '',
        public readonly ?string $contentType = null,
        public readonly string $formId = '',
        public readonly array $tags = [],
        public readonly string $sort = '',
        public readonly int $limit = 20,
        public readonly int $offset = 0,
    ) {
    }
}
