<?php

namespace YesWiki\Render\SiteExport;

/** What feeds and keyword pages say of an exported page. */
final class PageDescription
{
    public function __construct(
        public readonly string $address,
        public readonly string $title,
        public readonly string $summary,
        public readonly string $changed,
    ) {
    }
}
