<?php

namespace YesWiki\Search\Entity;

/** A page of hits, the number of matches behind it and whether that number stopped at a cap. */
final class SearchResults
{
    /**
     * @param list<SearchHit> $hits
     */
    public function __construct(
        public readonly array $hits,
        public readonly int $total,
        public readonly bool $capped,
    ) {
    }

    public static function none(): self
    {
        return new self([], 0, false);
    }
}
